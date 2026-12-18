<?php

namespace EduTech\Controller;

use DateTime;
use \PDO;
use EduTech\C_Base;
use EduTech\SessionHelper\Session;
use SimpleValidator\Validator;
use EduTech\Controller\WalletController;
use EduTech\DB\Conn;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;

class VerificationController extends C_base
{
    private function recordReferralLookup(string $reference,string $email,string $name,$amount): void {
        $service=stripos($name,'BVN')!==false?'bvn':(stripos($name,'NIN')!==false?'nin':'verification');
        try { \adildata_web_referrals()->recordVerificationPurchase($reference,$email,$name,$amount,$service); }
        catch (\Throwable $error) { error_log('Referral commission could not be recorded for verification receipt '.$reference); }
    }

    private $ref_id;
    private $WalletController, $UserAuth;

    public function __construct()
    {
        $this->WalletController = new WalletController;
        $this->UserAuth = new \EduTech\Controller\UserController;
    }

    public function verifyBvn(array $input)
    {
        if (isset($input['bvn']) && !empty($input['bvn'])) {
            $bvn = $input['bvn'];
            $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

            $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
            $price = BVN_VERIFICATION_PRICE;
            $timestamp = time();

            if ($balance < $price) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
                ]);
                return;
            }

            // Ojah API configuration
            $api_url = DOJA_BASE_URL . '/v1/kyc/bvn/full?bvn=' . urlencode($bvn);
            $api_key = DOJA_API_KEY;
            $appid = DOJA_APP_ID;

            // Initialize cURL
            $ch = curl_init($api_url);

            // Set cURL options
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            // curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'Authorization: ' . $api_key,
                'AppId: ' . $appid
            ]);

            // // Send BVN data
            // $payload = json_encode(['bvn' => $bvn]);
            // curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);

            // Execute the request
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            // Close cURL session
            curl_close($ch);

            // file_put_contents('data.txt', print_r(json_decode($response, true), true) . PHP_EOL, FILE_APPEND);

            if ($response === false) {
                echo json_encode([
                    'success' => false,
                    'message' => 'An error occurred during the API request: ' . $error,
                ]);
                exit;
            }

            $data = json_decode($response, true);

            // Log for debugging
            error_log("=== BVN Lookup Request ===");
            error_log("BVN: " . $bvn);
            error_log("HTTP Code: " . $http_code);
            error_log("Raw Response: " . substr($response, 0, 500));

            if ($http_code === 200 && isset($data['entity'])) {
                $entity = $data['entity'];

                // Extract relevant details
                $first_name = $entity['first_name'];
                $last_name = $entity['last_name'];
                $middle_name = $entity['middle_name'];
                $gender = $entity['gender'];
                $date_of_birth = $entity['date_of_birth'];
                $phone_number = $entity['phone_number1'];
                $image = $entity['image'];

                // Define table values
                $type = 'Basic BVN Slip';

                $search_query = $bvn; // The `search_query` is the BVN input for this case

                $referralPaymentReference = "bvn_verification_payment_{$timestamp}_" . bin2hex(random_bytes(8));
                $referralPaymentSucceeded = $this->WalletController->Make_Tansaction_From_My_Wallet($referralPaymentReference, $price, $userEmail);

                // Store in `verifications` table
                $this->data = parent::$db->run_insert(
                    'INSERT INTO verifications(type, amount, status, search_query, first_name, last_name, middle_name, gender, date_of_birth, phone_number, photo, email, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                    [
                        $type,
                        $price,
                        'success',
                        $search_query,
                        $first_name,
                        $last_name,
                        $middle_name,
                        $gender,
                        $date_of_birth,
                        $phone_number,
                        $image,
                        $userEmail
                    ]
                );

                $insertedId = Conn::instance()->lastInsertId(); // Get the last inserted ID

                if ($this->data) {
                    if ($referralPaymentSucceeded) $this->recordReferralLookup($referralPaymentReference, $userEmail, isset($display_type) ? $display_type : $type, $price);
                    echo json_encode([
                        'success' => true,
                        'message' => 'Basic BVN validation saved successfully.',
                        'data' => [
                            'id' => $insertedId,
                            'type' => $type,
                            'amount' => $price,
                            'search_query' => $search_query,
                            'first_name' => $first_name,
                            'last_name' => $last_name,
                            'middle_name' => $middle_name,
                            'gender' => $gender,
                            'date_of_birth' => $date_of_birth,
                            'phone_number' => $phone_number,
                            'photo' => $image,
                            'email' => $userEmail,
                            'created_at' => date('Y-m-d H:i:s')
                        ]
                    ]);
                } else {
                    echo json_encode([
                        'success' => false,
                        'message' => 'Failed to save BVN validation.',
                    ]);
                }
            } else if (isset($data['error'])) {
                error_log("BVN Dojah error: " . json_encode($data['error']));
                echo json_encode([
                    'success' => false,
                    'message' => is_array($data['error']) ? implode('. ', $data['error']) : $data['error'],
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => 'BVN validation failed. Please try again. HTTP: ' . $http_code,
                ]);
            }
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'BVN is required.',
            ]);
        }
    }

    public function verifyAdvanceBvn(array $input)
    {
        if (isset($input['bvn']) && !empty($input['bvn'])) {
            $bvn = $input['bvn'];
            $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

            $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
            $price = BVN_ADVANCE_VERIFICATION_PRICE;
            $timestamp = time();

            if ($balance < $price) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
                ]);
                return;
            }

            // Ojah API configuration
            $api_url = DOJA_BASE_URL . '/v1/kyc/bvn/advance?bvn=' . urlencode($bvn);
            $api_key = DOJA_API_KEY;
            $appid = DOJA_APP_ID;

            // Initialize cURL
            $ch = curl_init($api_url);

            // Set cURL options
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            // curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'Authorization: ' . $api_key,
                'AppId: ' . $appid
            ]);

            // Execute the request
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            // Close cURL session
            curl_close($ch);

            if ($response === false) {
                echo json_encode([
                    'success' => false,
                    'message' => 'An error occurred during the API request: ' . $error,
                ]);
                exit;
            }

            $data = json_decode($response, true);

            // Log for debugging
            error_log("=== Advance BVN Lookup Request ===");
            error_log("BVN: " . $bvn);
            error_log("HTTP Code: " . $http_code);
            error_log("Raw Response: " . substr($response, 0, 500));

            if ($http_code === 200 && isset($data['entity'])) {
                $entity = $data['entity'];

                // Extract relevant details
                $first_name = $entity['first_name'];
                $last_name = $entity['last_name'];
                $middle_name = $entity['middle_name'];
                $gender = $entity['gender'];
                $date_of_birth = $entity['date_of_birth'];
                $phone_number = $entity['phone_number1'];
                $image = $entity['image'];
                $owner_email = $entity['email'];
                $enrollment_bank = $entity['enrollment_bank'];
                $enrollment_branch = $entity['enrollment_branch'];
                $registration_date = $entity['registration_date'];
                $residential_address = $entity['residential_address'];
                $nin = $entity['nin'];

                // Define table values
                $type = 'Advanced BVN Slip';

                $search_query = $bvn;

                $referralPaymentReference = "bvn_verification_payment_{$timestamp}_" . bin2hex(random_bytes(8));
                $referralPaymentSucceeded = $this->WalletController->Make_Tansaction_From_My_Wallet($referralPaymentReference, $price, $userEmail);

                // Store in `verifications` table
                $this->data = parent::$db->run_insert(
                    'INSERT INTO verifications(type, amount, status, search_query, first_name, last_name, middle_name, gender, date_of_birth, phone_number, photo, owner_email, enrollment_bank, enrollment_branch, registration_date, residential_address, nin, email, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                    [
                        $type,
                        $price,
                        'success',
                        $search_query,
                        $first_name,
                        $last_name,
                        $middle_name,
                        $gender,
                        $date_of_birth,
                        $phone_number,
                        $image,
                        $owner_email,
                        $enrollment_bank,
                        $enrollment_branch,
                        $registration_date,
                        $residential_address,
                        $nin,
                        $userEmail
                    ]
                );

                $insertedId = Conn::instance()->lastInsertId(); // Get the last inserted ID

                if ($this->data) {
                    if ($referralPaymentSucceeded) $this->recordReferralLookup($referralPaymentReference, $userEmail, isset($display_type) ? $display_type : $type, $price);
                    echo json_encode([
                        'success' => true,
                        'message' => 'Basic BVN validation saved successfully.',
                        'data' => [
                            'id' => $insertedId,
                            'type' => $type,
                            'amount' => $price,
                            'search_query' => $search_query,
                            'first_name' => $first_name,
                            'last_name' => $last_name,
                            'middle_name' => $middle_name,
                            'gender' => $gender,
                            'date_of_birth' => $date_of_birth,
                            'phone_number' => $phone_number,
                            'photo' => $image,
                            'owner_email' => $owner_email,
                            'enrollment_bank' => $enrollment_bank,
                            'enrollment_branch' => $enrollment_branch,
                           'registration_date' => $registration_date,
                           'residential_address' => $residential_address,
                            'nin' => $nin,
                        ]
                    ]);
                } else {
                    echo json_encode([
                        'success' => false,
                        'message' => 'Failed to save BVN validation.',
                    ]);
                }
            } else if (isset($data['error'])) {
                error_log("Advance BVN Dojah error: " . json_encode($data['error']));
                echo json_encode([
                    'success' => false,
                    'message' => is_array($data['error']) ? implode('. ', $data['error']) : $data['error'],
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => 'Advanced BVN validation failed. Please try again. HTTP: ' . $http_code,
                ]);
            }
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'BVN is required.',
            ]);
        }
    }

    public function submitNINDetail(array $input)
    {
        if (!empty($input['nin']) && !empty($input['type'])) {
            $nin = $input['nin'];
            $type = $input['type'];
            $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

            $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
            $price = 0;
            if ($type == 'Basic NIN Slip') {
                $price = NIN_SEARCH_BASIC_PRICE;
            }

            $timestamp = time();

            if ($balance < $price) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
                ]);
                return;
            }

            // Dojah API configuration
             $api_url = DOJA_BASE_URL . '/v1/kyc/nin?nin=' . urlencode($nin);
             $api_key = DOJA_API_KEY;
             $appid = DOJA_APP_ID;
 
             // Initialize cURL
             $ch = curl_init($api_url);
             curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
             curl_setopt($ch, CURLOPT_HTTPHEADER, [
                 'Content-Type: application/json',
                 'Authorization: ' . $api_key,
                 'AppId: ' . $appid
             ]);

            // Execute the request
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            // Log for debugging
            error_log("=== Basic NIN Lookup Request ===");
            error_log("NIN: " . $nin);
            error_log("HTTP Code: " . $http_code);
            error_log("Raw Response: " . $response);

            // Close cURL session
            curl_close($ch);

            if ($response === false) {
                echo json_encode([
                    'success' => false,
                    'message' => 'An error occurred during the API request: ' . $error,
                ]);
                exit;
            }

            $data = json_decode($response, true);

            if ($http_code === 200 && isset($data['entity'])) {
                $entity = $data['entity'];

                // Extract relevant details (Dojah format)
                $first_name = $entity['firstname'] ?? $entity['first_name'] ?? '';
                $last_name  = $entity['surname'] ?? $entity['last_name'] ?? '';
                $middle_name = $entity['middlename'] ?? $entity['middle_name'] ?? '';
                $gender = $entity['gender'] ?? '';
                $photo = $entity['photo'] ?? $entity['image'] ?? '';
                $date_of_birth = $entity['dateOfBirth'] ?? $entity['date_of_birth'] ?? $entity['birthdate'] ?? '';
                $email = $entity['email'] ?? null;
                $phone_number = $entity['mobile'] ?? $entity['phone_number1'] ?? $entity['telephoneno'] ?? '';

                $referralPaymentReference = "nin_slip_search_payment_{$timestamp}_" . bin2hex(random_bytes(8));
                $referralPaymentSucceeded = $this->WalletController->Make_Tansaction_From_My_Wallet($referralPaymentReference, $price, $userEmail);

                // Store in `verifications` table
                $this->data = parent::$db->run_insert(
                    'INSERT INTO nin_details(nin, first_name, middle_name, last_name, gender, photo, date_of_birth, email, phone_number, user_email, type, price, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                    [
                        $nin,
                        $first_name,
                        $middle_name,
                        $last_name,
                        $gender,
                        $photo,
                        $date_of_birth,
                        $email,
                        $phone_number,
                        $userEmail,
                        $type,
                        $price
                    ]
                );

                $insertedId = Conn::instance()->lastInsertId(); // Get the last inserted ID

                if ($this->data) {
                    if ($referralPaymentSucceeded) $this->recordReferralLookup($referralPaymentReference, $userEmail, isset($display_type) ? $display_type : $type, $price);
                    echo json_encode([
                        'success' => true,
                        'message' => 'NIN Slip has been generated successfully.',
                        'data' => [
                            'id' => $insertedId,
                            'nin' => $nin,
                            'first_name' => $first_name,
                           'middle_name' => $middle_name,
                            'last_name' => $last_name,
                            'gender' => $gender,
                            'photo' => $photo,
                            'date_of_birth' => $date_of_birth,
                            'email' => $email,
                            'phone_number' => $phone_number,
                            'type' => $type,
                            'price' => $price,
                            'created_at' => date('Y-m-d H:i:s')
                        ],
                    ]);
                    return;
                } else {
                    echo json_encode([
                        'success' => false,
                        'message' => 'Failed to save search records.',
                    ]);
                    return;
                }
            } else if (isset($data['error'])) {
                echo json_encode([
                    'success' => false,
                    'message' => is_array($data['error']) ? implode('. ', $data['error']) : $data['error'],
                ]);
                return;
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => 'NIN Search failed. Please try again.',
                ]);
                return;
            }
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'NIN and type are required.',
            ]);
            return;
        }
    }

    public function submitNINRegularDetail(array $input)
    {
        $user=$this->UserAuth->GetUserId($_SESSION['Login_User']);
        if (!$user || (int)$user->status!==1) throw new \RuntimeException('Please sign in again.',401);
        echo json_encode(\adildata_web_nin()->lookup((array)$user,$input,'regular'));
    }

    public function submitNINImprovedDetail(array $input)
    {
        $user=$this->UserAuth->GetUserId($_SESSION['Login_User']);
        if (!$user || (int)$user->status!==1) throw new \RuntimeException('Please sign in again.',401);
        echo json_encode(\adildata_web_nin()->lookup((array)$user,$input,'improved'));
    }

    public function submitVirtualNINDetail(array $input)
    {
        if (!empty($input['nin']) && !empty($input['type'])) {
            $nin = $input['nin'];
            $type = $input['type'];
            $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

            $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
            $price = 0;
            if ($type == 'Virtual NIN Slip') {
                $price = VIRTUAL_NIN_SEARCH_PRICE;
            }

            $timestamp = time();

            if ($balance < $price) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
                ]);
                return;
            }

            // Dojah API configuration - for VNIN it uses its own endpoint
            // BUT if the input is 11 digits, it's a Regular NIN, so we use that endpoint instead
            $isRegularNIN = (strlen($nin) === 11 && is_numeric($nin));
            
            if ($isRegularNIN) {
                $api_url = DOJA_BASE_URL . '/v1/kyc/nin?nin=' . urlencode($nin);
            } else {
                $api_url = DOJA_BASE_URL . '/v1/kyc/vnin?vnin=' . urlencode($nin);
            }
            
            $api_key = DOJA_API_KEY;
            $appid = DOJA_APP_ID;

            // Initialize cURL
            $ch = curl_init($api_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'Authorization: ' . $api_key,
                'AppId: ' . $appid
            ]);

            // Execute the request
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            // Log for debugging
            error_log("=== VNIN/Smart NIN Lookup Request ===");
            error_log("Input: " . $nin . " (Regular: " . ($isRegularNIN ? 'YES' : 'NO') . ")");
            error_log("URL: " . $api_url);
            error_log("HTTP Code: " . $http_code);
            error_log("Raw Response: " . $response);

            // Close cURL session
            curl_close($ch);

            if ($response === false) {
                echo json_encode([
                    'success' => false,
                    'message' => 'An error occurred during the API request: ' . $error,
                ]);
                exit;
            }

            $data = json_decode($response, true);

            if ($http_code === 200 && isset($data['entity'])) {
                $entity = $data['entity'];

                // Extract relevant details
                $first_name = $entity['firstname'] ?? $entity['first_name'] ?? '';
                $last_name  = $entity['surname'] ?? $entity['last_name'] ?? '';
                $middle_name = $entity['middlename'] ?? $entity['middle_name'] ?? '';
                $gender = $entity['gender'] ?? '';
                $photo = $entity['photo'] ?? $entity['image'] ?? '';
                $date_of_birth = $entity['dateOfBirth'] ?? $entity['date_of_birth'] ?? $entity['birthdate'] ?? '';
                $email = $entity['email'] ?? null;
                // DOJA VNIN payload might differ slightly 
                $txid = $entity['user_id'] ?? $entity['txid'] ?? uniqid('TRX');
                $ts = $entity['ts'] ?? date('Y-m-d H:i:s');
                $agent_id = $entity['agentID'] ?? '';

                $referralPaymentReference = "nin_slip_search_payment_{$timestamp}_" . bin2hex(random_bytes(8));
                $referralPaymentSucceeded = $this->WalletController->Make_Tansaction_From_My_Wallet($referralPaymentReference, $price, $userEmail);

                $data = [
                    'nin' => $nin,
                    'first_name' => $first_name,
                    'last_name' => $last_name,
                    'middle_name' => $middle_name,
                    'gender' => $gender,
                    // 'photo' => $photo,
                    'date_of_birth' => $date_of_birth,
                    'email' => $email,
                    'txid' => $txid,
                    'ts' => $ts,
                    'agent_id' => $agent_id
                ];

                        // Generate barcode
                $qrcode = $this->generateBarcode($data);

                // Store in `verifications` table
                $this->data = parent::$db->run_insert(
                    'INSERT INTO nin_details(nin, first_name, middle_name, last_name, gender, photo, date_of_birth, email, txid, ts, agent_id , qrcode, user_email, type, price, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                    [
                        $nin,
                        $first_name,
                        $middle_name,
                        $last_name,
                        $gender,
                        $photo,
                        $date_of_birth,
                        $email,
                        $txid,
                        $ts,
                        $agent_id,
                        $qrcode,
                        $userEmail,
                        $type,
                        $price
                    ]
                );

                $insertedId = Conn::instance()->lastInsertId(); // Get the last inserted ID

                if ($this->data) {
                    if ($referralPaymentSucceeded) $this->recordReferralLookup($referralPaymentReference, $userEmail, isset($display_type) ? $display_type : $type, $price);
                    echo json_encode([
                        'success' => true,
                        'message' => 'NIN Slip has been generated successfully.',
                        'data' => $data + ['photo' => $photo, 'qrcode' => $qrcode, 'id' => $insertedId]
                    ]);
                } else {
                    echo json_encode([
                        'success' => false,
                        'message' => 'Failed to save search records.',
                    ]);
                }
            } else {
                error_log("VNIN API Error: HTTP " . $http_code . " - Response: " . $response);
                echo json_encode([
                    'success' => false,
                    'message' => $data['message'] ?? "Dojah API returned HTTP {$http_code}. Response: " . substr($response, 0, 100)
                ]);
            }
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Action parameters (nin, type) are missing.',
            ]);
        }
    }

    protected function generateBarcode($data)
    {
        return \Adildata\QrImage::png(json_encode($data,JSON_THROW_ON_ERROR));
    }

    public function Get_All_Verifications_By_Type(?string $type = null, ?string $userEmail = null, ?string $id = null)
    {
        $query = "SELECT * FROM verifications";
        $params = [];

        if ($type) {
            $query .= " WHERE type = :type";
            $params['type'] = $type;
        }

        if ($userEmail) {
            $query .= !$type ? " WHERE email = :email" : " AND email = :email";
            $params['email'] = $userEmail;
            if ($id) {
                $query.= " AND id = :id";
                $params['id'] = $id;
            }
        }

        $query .= " ORDER BY id DESC";

        $this->data = parent::$db->run_select($query, $params);

        return $this->data ?: [];
    }


    public function submitNIN($data)
    {
        // Company Details
        $nin = htmlspecialchars(trim($data['nin']));
        $email = htmlspecialchars(trim($data['email']));
        $whatsapp_no = htmlspecialchars(trim($data['whatsapp_no']));
        $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

        if (empty($nin) || empty($email) || empty($whatsapp_no)) {
            echo json_encode([
                'success' => false,
                'message' => 'All fields are required.'
            ]);
            return;
        }

        $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
        $price = NIN_VALIDATION_PRICE;
        $timestamp = time();

        if ($balance < $price) {
            echo json_encode([
                'success' => false,
                'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
            ]);
            return;
        }

        if ($this->WalletController->Make_Tansaction_From_My_Wallet("nin_validation_payment_{$timestamp}", $price, $userEmail)) {
            // Store in `nin_verifications` table
            $this->data = parent::$db->run_insert(
                'INSERT INTO nin_validation(nin, email, whatsapp_no, price, user_email, created_at) VALUES (?,?,?,?,?, NOW())',
                [
                    $nin,
                    $email,
                    $whatsapp_no,
                    $price,
                    $userEmail
                ]
            );

            echo json_encode([
                'success' => true,
                'message' => 'NIN validation request submitted successfully.',
            ]);
            return;
        }

        echo json_encode([
            'success' => false,
            'message' => 'Failed to submit NIN validation request.',
        ]);
        return;
    }

    public function submitNINPersonalization($data)
    {
        // Company Details
        $tracking_id = htmlspecialchars(trim($data['tracking_id']));
        $email = htmlspecialchars(trim($data['email']));
        $whatsapp_no = htmlspecialchars(trim($data['whatsapp_no']));
        $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

        if (empty($tracking_id) || empty($email) || empty($whatsapp_no)) {
            echo json_encode([
                'success' => false,
                'message' => 'All fields are required.'
            ]);
            return;
        }

        $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
        $price = NIN_PERSONALIZATION_PRICE;
        $timestamp = time();

        if ($balance < $price) {
            echo json_encode([
                'success' => false,
                'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
            ]);
            return;
        }

        if ($this->WalletController->Make_Tansaction_From_My_Wallet("nin_personalization_payment_{$timestamp}", $price, $userEmail)) {
            // Store in `nin_verifications` table
            $this->data = parent::$db->run_insert(
                'INSERT INTO nin_personalizations(tracking_id, email, whatsapp_no, price, user_email, created_at) VALUES (?,?,?,?,?, NOW())',
                [
                    $tracking_id,
                    $email,
                    $whatsapp_no,
                    $price,
                    $userEmail
                ]
            );

            echo json_encode([
                'success' => true,
                'message' => 'NIN personalization request submitted successfully.',
            ]);
            return;
        }

        echo json_encode([
            'success' => false,
            'message' => 'Failed to submit NIN personalization request.',
        ]);
        return;
    }

    public function submitIPEClearing($data)
    {
        // Company Details
        $tracking_id = htmlspecialchars(trim($data['tracking_id']));
        $email = htmlspecialchars(trim($data['email']));
        $whatsapp_no = htmlspecialchars(trim($data['whatsapp_no']));
        $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

        if (empty($tracking_id) || empty($email) || empty($whatsapp_no)) {
            echo json_encode([
                'success' => false,
                'message' => 'All fields are required.'
            ]);
            return;
        }

        $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
        $price = IPE_CLEARING_PRICE;
        $timestamp = time();

        if ($balance < $price) {
            echo json_encode([
                'success' => false,
                'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
            ]);
            return;
        }

        if ($this->WalletController->Make_Tansaction_From_My_Wallet("nin_validation_payment_{$timestamp}", $price, $userEmail)) {
            // Store in `nin_verifications` table
            $this->data = parent::$db->run_insert(
                'INSERT INTO nin_validation(nin, email, whatsapp_no, type, created_at) VALUES (?,?,?,?, NOW())',
                [
                    $tracking_id,
                    $email,
                    $whatsapp_no,
                    'ipe_clearing'
                ]
            );

            echo json_encode([
                'success' => true,
                'message' => 'IPE Clearing request submitted successfully.',
            ]);
            return;
        }

        echo json_encode([
            'success' => false,
            'message' => 'Failed to submit IPE Clearing request.',
        ]);
        return;
    }


    public function submitNINModification($data)
    {
        $type = htmlspecialchars(trim($data['type']));
        $nin = htmlspecialchars(trim($data['nin']));
        $first_name = htmlspecialchars(trim($data['first_name']));
        $middle_name = htmlspecialchars(trim($data['middle_name']));
        $last_name = htmlspecialchars(trim($data['last_name']));
        $dob = htmlspecialchars(trim($data['dob']));
        $city = htmlspecialchars(trim($data['city']));
        $state = htmlspecialchars(trim($data['state']));
        $lga = htmlspecialchars(trim($data['lga']));
        $address = htmlspecialchars(trim($data['address']));
        $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;

        if (empty($type) || empty($nin) || empty($city) || empty($state) || empty($lga) || empty($address)) {
            echo json_encode([
                'success' => false,
                'message' => 'All fields are required.'
            ]);
            return;
        }

        $price = 0;
        if ($type == 'name' && (empty($first_name) || empty($last_name))) {
            $price = NIN_NAME_MODIFICATION_PRICE;
            echo json_encode([
                'success' => false,
                'message' => 'First and Last name fields are required.'
            ]);
            return;
        }

        if ($type == 'dob') {
            $price = NIN_DOB_MODIFICATION_PRICE;
            $dobValidated = $this->validateDOB($dob);
            if (!$dobValidated['success']) {
                echo json_encode($dobValidated);
                return;
            }
        }

        $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
        $timestamp = time();

        if ($balance < $price) {
            echo json_encode([
                'success' => false,
                'message' => 'Insufficient Wallet Balance, please TopUp your wallet and try again.'
            ]);
            return;
        }

        if ($this->WalletController->Make_Tansaction_From_My_Wallet("nin_modification_payment_{$timestamp}", $price, $userEmail)) {
            // Store in `nin_verifications` table
            $this->data = parent::$db->run_insert(
                'INSERT INTO nin_modification(type, nin, first_name, last_name, middle_name, dob, city, state, lga, address, price, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?, NOW())',
                [
                    $type,
                    $nin,
                    $first_name,
                    $last_name,
                    $middle_name,
                    $dob,
                    $city,
                    $state,
                    $lga,
                    $address,
                    $price
                ]
            );

            echo json_encode([
                'success' => true,
                'message' => 'NIN modification request submitted successfully.',
            ]);
            return;
        }

        echo json_encode([
            'success' => false,
            'message' => 'Failed to submit NIN modification request.',
        ]);
        return;
    }

    private function validateDOB(string $dob)
    {
        if (!empty($dob)) {
            $dobDateTime = new DateTime($dob);
            $currentDate = new DateTime();
            $age = $currentDate->diff($dobDateTime)->y;

            if ($age >= 18) {
                return [
                    'success' => true,
                    'message' => "The person is older than or exactly 18 years."
                ];
            } else {
                return [
                    'success' => false,
                    'message' => "The person is younger than 18 years."
                ];
            }
        } else {
            return [
                'success' => false,
                'message' => "Date of birth is required."
            ];
        }
    }

    public function submitNINPremiumDetail(array $input)
    {
        $user=$this->UserAuth->GetUserId($_SESSION['Login_User']);
        if (!$user || (int)$user->status!==1) throw new \RuntimeException('Please sign in again.',401);
        echo json_encode(\adildata_web_nin()->lookup((array)$user,$input,'premium'));
    }

    public function submitPhoneNumberSearch($request)
    {
        try {
            // Get user inputs
            $phone = filter_var($request['phone'], FILTER_SANITIZE_STRING);
            $type = filter_var($request['type'], FILTER_SANITIZE_STRING);

            if (empty($phone) || strlen($phone) < 10) {
                echo json_encode(['success' => false, 'message' => 'Phone number is required and must be valid.']);
                return;
            }

            $userEmail = $this->UserAuth->GetUserId($_SESSION['Login_User'])->email;
            $price = 150; // Standard verification price based on UI
            $timestamp = time();

            // Check if user has sufficient funds
            $balance = intval($this->WalletController->Get_Single_User_Wallet_Balance($userEmail)->balance);
            if ($balance < $price) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Insufficient funds to perform this action. Kindly top up wallet.',
                ]);
                return;
            }

            // Dojah API phone number lookup endpoint 
            // format phone number to international NG format (234) if it starts with 0
            $formatted_phone = preg_replace('/^0/', '234', $phone);
            
            if ($type === 'basic') {
                $api_url = DOJA_BASE_URL . '/v1/kyc/phone_number/basic?phone_number=' . urlencode($formatted_phone);
            } else {
                $api_url = DOJA_BASE_URL . '/v1/kyc/phone_number?phone_number=' . urlencode($formatted_phone);
            }
            $api_key = DOJA_API_KEY;
            $appid = DOJA_APP_ID;

            // Initialize cURL
            $ch = curl_init($api_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'Authorization: ' . $api_key,
                'AppId: ' . $appid
            ]);

            // Execute the request
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            // Log for debugging
            error_log("=== Phone Number Search Request ===");
            error_log("Phone: " . $formatted_phone);
            error_log("HTTP Code: " . $http_code);
            error_log("Raw Response: " . $response);

            // Close cURL session
            curl_close($ch);

            if ($response === false) {
                echo json_encode([
                    'success' => false,
                    'message' => 'An error occurred during the API request: ' . $error,
                ]);
                exit;
            }

            $data = json_decode($response, true);

            if ($http_code === 200 && isset($data['entity'])) {
                $entity = $data['entity'];

                // Phone search usually reveals NIN via entity.nin if available
                // If the phone endpoint does not return full detailed photo, we fall back to NIN lookup
                $nin = $entity['nin'] ?? '';
                if (!empty($nin)) {
                    // Do a secondary lookup using the found NIN to get full photo and details
                    $api_url_nin = DOJA_BASE_URL . '/v1/kyc/nin?nin=' . urlencode($nin);
                    $ch_nin = curl_init($api_url_nin);
                    curl_setopt($ch_nin, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch_nin, CURLOPT_HTTPHEADER, [
                        'Content-Type: application/json',
                        'Authorization: ' . $api_key,
                        'AppId: ' . $appid
                    ]);
                    $response_nin = curl_exec($ch_nin);
                    $http_code_nin = curl_getinfo($ch_nin, CURLINFO_HTTP_CODE);
                    curl_close($ch_nin);
                    
                    if ($http_code_nin === 200) {
                        $data_nin = json_decode($response_nin, true);
                        if (isset($data_nin['entity'])) {
                            // Merge the rich entity
                            $entity = array_merge($entity, $data_nin['entity']);
                        }
                    }
                } else if (empty($nin) && isset($entity['id_number'])) {
                     $nin = $entity['id_number']; // Uganda / other regions format fallback
                }

                if (empty($nin)) {
                    $nin = 'N/A';
                }

                // Extract relevant details
                $first_name = $entity['firstname'] ?? $entity['first_name'] ?? '';
                $last_name  = $entity['surname'] ?? $entity['last_name'] ?? '';
                $middle_name = $entity['middlename'] ?? $entity['middle_name'] ?? '';
                $gender = $entity['gender'] ?? '';
                $photo = $entity['photo'] ?? $entity['image'] ?? '';
                $date_of_birth = $entity['dateOfBirth'] ?? $entity['date_of_birth'] ?? $entity['birthdate'] ?? '';
                $email = $entity['email'] ?? null;
                $phone_number = $entity['mobile'] ?? $entity['phone_number1'] ?? $entity['msisdn'] ?? $phone; // default to passed phone
                
                // Specific type for storage
                $display_type = "Phone Search (" . ucfirst($type) . ")";

                $referralPaymentReference = "nin_slip_search_payment_{$timestamp}_" . bin2hex(random_bytes(8));
                $referralPaymentSucceeded = $this->WalletController->Make_Tansaction_From_My_Wallet($referralPaymentReference, $price, $userEmail);

                // Generate QR code for the data
                $qr_data = [
                    'nin' => $nin,
                    'first_name' => $first_name,
                    'last_name' => $last_name,
                    'phone_number' => $phone_number,
                    'type' => $display_type
                ];
                $qrcode = $this->generateBarcode($qr_data);

                // Store in `nin_details` table
                $this->data = parent::$db->run_insert(
                    'INSERT INTO nin_details(nin, first_name, middle_name, last_name, gender, photo, date_of_birth, email, phone_number, qrcode, user_email, type, price, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                    [
                        $nin,
                        $first_name,
                        $middle_name,
                        $last_name,
                        $gender,
                        $photo,
                        $date_of_birth,
                        $email,
                        $phone_number,
                        $qrcode['qr_code'] ?? null,
                        $userEmail,
                        $display_type,
                        $price
                    ]
                );

                $insertedId = Conn::instance()->lastInsertId(); // Get the last inserted ID

                if ($this->data) {
                    if ($referralPaymentSucceeded) $this->recordReferralLookup($referralPaymentReference, $userEmail, isset($display_type) ? $display_type : $type, $price);
                    echo json_encode([
                        'success' => true,
                        'message' => 'NIN Slip has been generated successfully via Phone Link.',
                        'data' => [
                            'id' => $insertedId,
                            'nin' => $nin,
                            'first_name' => $first_name,
                            'middle_name' => $middle_name,
                            'last_name' => $last_name,
                            'gender' => $gender,
                            'photo' => $photo,
                            'date_of_birth' => $date_of_birth,
                            'email' => $email,
                            'phone_number' => $phone_number,
                            'type' => $type,
                            'price' => $price,
                            'created_at' => date('Y-m-d H:i:s')
                        ],
                    ]);
                    return;
                } else {
                    echo json_encode([
                        'success' => false,
                        'message' => 'Failed to save search records.',
                    ]);
                    return;
                }
            } else if (isset($data['error'])) {
                echo json_encode([
                    'success' => false,
                    'message' => is_array($data['error']) ? implode('. ', $data['error']) : $data['error'],
                ]);
                return;
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => 'Phone Search failed. Please try again.',
                ]);
                return;
            }
        } catch (\PDOException $e) {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
            return;
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            return;
        }
    }
}
