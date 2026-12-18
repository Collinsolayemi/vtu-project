<?php

namespace EduTech\Controller;

use \PDO;
use EduTech\C_Base;
use EduTech\SessionHelper\Session;
use SimpleValidator\Validator;
use EduTech\Controller\WalletController;

class TopupController extends C_base
{
    private $ref_id;

    private function logVtuDebug(string $service, string $url, $payload, int $httpCode, string $rawResponse, string $curlErr = ''): void
    {
        $logFile = dirname(__DIR__, 2) . '/vtu_api_debug.log';
        $line = sprintf(
            "[%s] [%s] URL=%s HTTP=%d ERR=%s PAYLOAD=%s RESPONSE=%s\n",
            date('Y-m-d H:i:s'),
            $service,
            $url,
            $httpCode,
            $curlErr !== '' ? $curlErr : 'none',
            is_string($payload) ? $payload : json_encode($payload),
            $rawResponse
        );
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
        if (function_exists('adildata_server_log')) { adildata_server_log('VTU_' . strtoupper($service), 'Provider response', ['url' => $url, 'http' => $httpCode, 'err' => $curlErr, 'response' => $rawResponse]); }
    }

    public function buyAirtime($arrayForm)
    {
        global $Auth;
        $network_slug = $arrayForm['network_slug'];
        $mobile_number = $arrayForm['mobile_num'];
        $amount = $arrayForm['amount'];
        $trans_id = $arrayForm['trans_id'];

        $apiSetting = $this->GetAPISetting();
        if (!$apiSetting) {
            return false;
        }

        // Check if we are using VTPass or a dynamic provider (Husmodata/Datastation)
        if (strpos(strtolower($apiSetting->api_url), 'vtpass') !== false) {
            $curl = curl_init();
            $params = [
                "request_id" => $trans_id,
                "billersCode" => $mobile_number,
                "serviceID" => $network_slug,
                "amount" => $amount,
                "phone" => $mobile_number,
            ];

            curl_setopt_array($curl, [
                CURLOPT_URL => VTPASS_LINK . "api/pay",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => CURL_SSL_VERIFY,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => json_encode($params),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'api-key: ' . VTPASS_API_KEY,
                'secret-key: ' . VTPASS_SECRET_KEY,
                ],
            ]);

            $response = curl_exec($curl);
            curl_close($curl);
            $res1 = json_decode($response, true);

            if (isset($res1["code"]) && isset($res1["content"]["transactions"])) {
                $res = $res1["content"]["transactions"];
                $array = [
                    "id" => $res["transactionId"],
                    "status" => ($res["status"] == "delivered" || $res["status"] == "pending") ? "Successful" : "Failed",
                    "api_response" => $res1["response_description"],
                    "plan_name" => $res["product_name"],
                    "mobile_number" => $mobile_number
                ];
                return (object)$array;
            }
            return false;
        } else {
            // Dynamic Provider (Husmodata / Datastation Style)
            // Usually the airtime URL is the base URL with /data/ replaced by /topup/ or just a base topup URL.
            // If the URL in DB is .../api/data/, we change it to .../api/topup/
            $url = str_replace('/data/', '/topup/', $apiSetting->api_url);
            
            // Map network slug to ID for dynamic providers
            $network_map = [
                'mtn' => 1,
                'glo' => 2,
                'etisalat' => 3,
                'airtel' => 4
            ];
            $network_id = $network_map[$network_slug] ?? 1;

            $payload = [
                "network" => $network_id,
                "amount" => $amount,
                "mobile_number" => $mobile_number,
                "Ported_number" => true,
                "airtime_type" => "VTU"
            ];

            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => [
                    "Authorization: Token " . $apiSetting->api_key,
                    "Content-Type: application/json",
                    "Accept: application/json"
                ]
            ]);

            $response = curl_exec($curl);
            $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($curl);
            curl_close($curl);
            $this->logVtuDebug('airtime', $url, $payload, $httpCode, (string) $response, $curlErr);
            if ($curlErr !== '') {
                return false;
            }

            $res = json_decode($response);
            if ($res) {
                // Add common fields expected by the UI
                if (!isset($res->plan_name)) $res->plan_name = strtoupper($network_slug) . " Airtime";
                if (!isset($res->mobile_number)) $res->mobile_number = $mobile_number;
                
                // Ensure status is set for topup.php compatibility
                if (!isset($res->status)) {
                    if (isset($res->Status) && strtolower($res->Status) == 'successful') {
                        $res->status = 'Successful';
                    } elseif (isset($res->id)) {
                        $res->status = 'Successful';
                    } else {
                        $res->status = 'Failed';
                    }
                }
                
                if (!isset($res->api_response)) { $errTxt = $res->error ?? $res->message ?? $res->detail ?? null; if (is_array($errTxt)) { $errTxt = implode(", ", $errTxt); } $isOk = isset($res->status) && strtolower((string)$res->status) === "successful"; $res->api_response = $isOk ? "Transaction successful" : ((empty($errTxt) || stripos((string)$errTxt, "balance") !== false || stripos((string)$errTxt, "wallet") !== false) ? "Transaction could not be completed. Please try again later." : $errTxt); }
                return $res;
            }
            return false;
        }
    }

    public function buyTvSubscription(
        $arrayForm, $Auth
    ){
    $id = strtolower(trim((string) ($arrayForm["serviceID"] ?? "")));
    $plan = $arrayForm["variation_code"];
    $number = $arrayForm["phone"];
    $amount = $arrayForm["amount"];
    $trans_id = $arrayForm["request_id"];
    if ($id != "showmax"){
        $biller = $arrayForm["billersCode"];
    }else{
        $biller = $number;
    }
    $qty = $arrayForm["quantity"];

    $apiSetting = $this->GetAPISetting();
    if ($apiSetting && strpos(strtolower((string) $apiSetting->api_url), "vtpass") === false
        && in_array($id, ["gotv", "dstv", "startimes"], true)) {
        $cableMap = ["gotv" => 1, "dstv" => 2, "startimes" => 3];
        $cableUrl = preg_match("~/api/data/?$~i", (string) $apiSetting->api_url)
            ? preg_replace("~/api/data/?$~i", "/api/cablesub/", (string) $apiSetting->api_url)
            : rtrim((string) $apiSetting->api_url, "/") . "/api/cablesub/";
        $payload = [
            "cablename" => $cableMap[$id],
            "cableplan" => ctype_digit((string) $plan) ? (int) $plan : $plan,
            "smart_card_number" => $biller,
        ];
        $ch = curl_init($cableUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                "Content-Type: application/json",
                "Accept: application/json",
                "Authorization: Token " . trim((string) $apiSetting->api_key),
            ],
            CURLOPT_TIMEOUT => 30,
        ]);
        $res = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errStr = curl_error($ch);
        $err = curl_errno($ch);
        curl_close($ch);
        $this->logVtuDebug('cable_tv', $cableUrl, $payload, $httpCode, (string) $res, $errStr);
        if ($err) { return false; }
        $decoded = json_decode((string) $res);
        if (!$decoded) { return false; }
        $ok = isset($decoded->Status) && in_array(strtolower((string) $decoded->Status), ["successful", "success"], true);
        return (object) [
            "code" => $ok ? "000" : "999",
            "response_description" => $ok ? "TRANSACTION SUCCESSFUL" : ($decoded->message ?? $decoded->error ?? "TRANSACTION FAILED"),
            "content" => (object) [
                "transactions" => (object) [
                    "status" => $ok ? "delivered" : "failed",
                    "product_name" => strtoupper($id) . " Subscription",
                    "transactionId" => (string) ($decoded->id ?? $decoded->ident ?? $trans_id),
                ],
            ],
            "raw" => $decoded,
        ];
    }

    $url = VTPASS_LINK."api/pay";

    if (strtolower($id) == "showmax"){
        $params = [
            "request_id" => $trans_id,
            "billersCode" => $biller,
            "serviceID" => $id,
            "variation_code" => $plan,
            "amount" => $amount,
            "phone" =>  $number,
            "quantity" => $qty,
        ];
    }else{
        $params = [
            "request_id" => $trans_id,
            "billersCode" => $biller,
            "serviceID" => $id,
            "variation_code" => $plan,
            "amount" => $amount,
            "subscription_type" => "change",
            "phone" => $number,
            "quantity" => $qty,
        ];
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, CURL_SSL_VERIFY);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        'api-key: ' . VTPASS_API_KEY,
                'secret-key: ' . VTPASS_SECRET_KEY,
    ]);

    $res = curl_exec($ch);

    if (curl_errno($ch)) {
        return false;
    }

    $json = json_decode($res);

    return $json;
   }

    public function GetTvSubscriptionVariations($serviceID)
    {
        try {
            require_once dirname(__DIR__, 2) . '/inc/vtpass.inc.php';
            return array_values(\adildata_web_vtpass_priced_catalog(strtolower(trim((string) $serviceID))));
        } catch (\RuntimeException $error) {
            return [];
        }
    }

    public function GetDataNowMerchantProducts($serviceID, $type = '')
    {
        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://api.datanow.ng/api/merchant',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJpc3MiOiJodHRwczpcL1wvYXBpLmRhdGFub3cubmdcL2FwaVwvbWVyY2hhbnRcL3NpZ25pbiIsImlhdCI6MTY3NTAxNTUyMywiZXhwIjoxODkxMDE1NTIzLCJuYmYiOjE2NzUwMTU1MjMsImp0aSI6ImpnNnRRdnFpVHZHTUFISEkiLCJzdWIiOjE2MCwicHJ2IjoiOWRhNWQ1MzI2YTE4NGFmN2I0ZTRjZDZmNzJhZTU5NDFmMDUzZDIzNCJ9.BIRftpS-vphbRrcGQmlP2P_ogu2kL8ULF1TmuIPs0Vg',
            ],
        ]);
        $response = curl_exec($curl);
        curl_close($curl);
        if ($serviceID == 'data_plans') {
            $resData = json_decode($response);
            return $resData->data->data_plans;
        } elseif ($serviceID == 'electric_plans') {
            $resData = json_decode($response);
            return $resData->data->electric_plans;
        } elseif ($serviceID == 'cable_plans') {
            $resData = json_decode($response);
            return $resData->data->cable_plans;
        }
    }

    public function GetDataNowSingleMerchantProducts($serviceID, $product_id)
    {
        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://api.datanow.ng/api/merchant',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJpc3MiOiJodHRwczpcL1wvYXBpLmRhdGFub3cubmdcL2FwaVwvbWVyY2hhbnRcL3NpZ25pbiIsImlhdCI6MTY3NTAxNTUyMywiZXhwIjoxODkxMDE1NTIzLCJuYmYiOjE2NzUwMTU1MjMsImp0aSI6ImpnNnRRdnFpVHZHTUFISEkiLCJzdWIiOjE2MCwicHJ2IjoiOWRhNWQ1MzI2YTE4NGFmN2I0ZTRjZDZmNzJhZTU5NDFmMDUzZDIzNCJ9.BIRftpS-vphbRrcGQmlP2P_ogu2kL8ULF1TmuIPs0Vg',
            ],
        ]);
        $response = curl_exec($curl);
        curl_close($curl);
        if ($serviceID == 'data_plans') {
            $resData = json_decode($response);
            return $resData->data->data_plans;
        } elseif ($serviceID == 'electric_plans') {
            $resData = json_decode($response);
            return $resData->data->electric_plans[$product_id + 1];
        }
    }
    public function Update_SME_Data($id, $d_price, $o_price, $bundle, $duration)
    {
        if (
            $this->data = parent::$db->run_insert(
                'UPDATE sme_data_tbl SET direct_price = ?, our_price =?, data_bundle  = ?, data_duration =?  WHERE id = ? ',
                [$d_price, $o_price, $bundle, $duration, $id]
            )
        ) {
            return true;
        }
    }

    public function Get_All_Discount()
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT * FROM discount_tbl ORDER BY id DESC'
            )
        ) {
            return $this->data;
        }
    }
    public function Get_All_SME_Data()
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT * FROM sme_data_tbl ORDER BY id DESC'
            )
        ) {
            return $this->data;
        }
    }
    public function Update_Discount_Percent(
        $id,
        $gene_discount,
        $refer_discount,
        $agent_discount
    ) {
        if (
            $this->data = parent::$db->run_insert(
                'UPDATE discount_tbl SET percentage_off = ?, referal_share =?, agent = ?  WHERE id = ? ',
                [$gene_discount, $refer_discount, $agent_discount, $id]
            )
        ) {
            return true;
        }
    }
    public function Get_Available_Bill_Payment_Services($serviceID)
    {
        try {
            require_once dirname(__DIR__, 2) . '/inc/vtpass.inc.php';
            return json_encode(\adildata_web_vtpass()->services((string) $serviceID), JSON_THROW_ON_ERROR);
        } catch (\RuntimeException $error) {
            return null;
        }
    }

    public function VerifyTvSubscriptionSmartCard($card_ID, $serviceID, $type = '')
    {
        $number = trim((string) $card_ID);
        $service = strtolower(trim((string) $serviceID));
        if (!preg_match('/^[0-9]{5,30}$/D', $number)) {
            return false;
        }
        try {
            $apiSetting = $this->GetAPISetting();
            if ($apiSetting && strpos(strtolower((string) $apiSetting->api_url), 'vtpass') === false) {
                require_once dirname(__DIR__, 2) . '/inc/vtpass.inc.php';
                $isElec = in_array($service, \Adildata\VtpassClient::ELECTRICITY_SERVICES, true);
                if ($isElec) {
                    $type = strtolower(trim((string) $type));
                    if (!in_array($type, ['prepaid', 'postpaid'], true)) { return false; }
                    $discoMap = ['ikeja-electric'=>1,'eko-electric'=>2,'abuja-electric'=>3,'kano-electric'=>4,'enugu-electric'=>5,'portharcourt-electric'=>6,'ibadan-electric'=>7,'kaduna-electric'=>8,'jos-electric'=>9,'benin-electric'=>10,'yola-electric'=>11,'aba-electric'=>12];
                    $valUrl = (preg_match('~/api/data/?$~i', (string) $apiSetting->api_url)
                        ? preg_replace('~/api/data/?$~i', '/api/validatemeter/', (string) $apiSetting->api_url)
                        : rtrim((string) $apiSetting->api_url, '/') . '/api/validatemeter/')
                        . '?' . http_build_query(['meternumber' => $number, 'disconame' => $discoMap[$service] ?? 1, 'mtype' => ucfirst($type)]);
                } elseif (in_array($service, ['dstv', 'gotv', 'startimes'], true)) {
                    $valUrl = (preg_match('~/api/data/?$~i', (string) $apiSetting->api_url)
                        ? preg_replace('~/api/data/?$~i', '/api/validateiuc/', (string) $apiSetting->api_url)
                        : rtrim((string) $apiSetting->api_url, '/') . '/api/validateiuc/')
                        . '?' . http_build_query(['smart_card_number' => $number, 'cablename' => strtoupper($service)]);
                } else {
                    $valUrl = '';
                }
                if ($valUrl !== '') {
                    $ch = curl_init($valUrl);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_TIMEOUT => 15,
                        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Token ' . trim((string) $apiSetting->api_key)],
                    ]);
                    $raw = curl_exec($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    $decoded = is_string($raw) ? json_decode($raw, true) : null;
                    $name = $decoded['name'] ?? $decoded['Customer_Name'] ?? $decoded['customer_name'] ?? '';
                    if ($code >= 200 && $code < 300 && is_array($decoded) && is_string($name) && trim($name) !== '' && empty($decoded['invalid'])) {
                        return json_decode(json_encode([
                            'code' => '000',
                            'content' => ['Customer_Name' => trim($name), 'Address' => $decoded['address'] ?? $decoded['Address'] ?? ''],
                        ], JSON_THROW_ON_ERROR));
                    }
                }
            }
            require_once dirname(__DIR__, 2) . '/inc/vtpass.inc.php';
            $payload = ['billersCode' => $number, 'serviceID' => $service];
            if (in_array($service, \Adildata\VtpassClient::ELECTRICITY_SERVICES, true)) {
                $type = strtolower(trim((string) $type));
                if (!in_array($type, ['prepaid', 'postpaid'], true)) {
                    return false;
                }
                $payload['type'] = $type;
            } elseif (!in_array($service, ['dstv', 'gotv', 'startimes'], true)) {
                return false;
            }
            $result = \adildata_web_vtpass()->verify($payload);
            if (\Adildata\VtpassClient::code($result) !== '000' || !is_array($result['content'] ?? null)
                || !empty($result['content']['error'])) {
                return false;
            }
            return json_decode(json_encode($result, JSON_THROW_ON_ERROR));
        } catch (\RuntimeException $error) {
            return false;
        }
    }

    public function Store_My_Trans(
        $trans,
        $amount,
        $real_amount,
        $email,
        $unique_element,
        $phone,
        $product_name,
        $is_bill = '0',
        $referral_service = 'other'
    ) {
        if (
            $this->data = parent::$db->run_insert(
                'INSERT INTO transactions_tbl(request_id,amount,real_amount,email,unique_element,phone,product_name,is_bill,referral_service) VALUES(?,?,?,?,?,?,?,?,?)',
                [
                    $trans,
                    $amount,
                    $real_amount,
                    $email,
                    $unique_element,
                    $phone,
                    $product_name,
                    $is_bill,
                    in_array($referral_service,['data','verification','nin','bvn'],true)?$referral_service:'other',
                ]
            )
        ) {
            return true;
        }
    }

    public function Store_Buy_Token_OR_Pin($pin, $email, $trans_id)
    {
        if (
            $this->data = parent::$db->run_insert(
                'INSERT INTO save_pin_and_token_buy(pin,email,trans_id) VALUES(?,?,?)',
                [$pin, $email, $trans_id]
            )
        ) {
            return true;
        }
    }

    public function Get_Trans_Info($trans_id)
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT * FROM transactions_tbl WHERE request_id = ? LIMIT 1',
                [$trans_id]
            )
        ) {
            return $this->data[0];
        }
    }

    public function Get_Trans_Category($is_bill, $email, $role)
    {
        if (
            $this->data = parent::$db->run_select(
                "SELECT * FROM transactions_tbl WHERE is_bill = ? AND (email = ? OR super_admin IN($role))",
                [$is_bill, $email]
            )
        ) {
            return $this->data;
        }
    }

    public function Confirm_My_Trans(
        $reason,
        $trans_id,
        $transaction_id = '',
        $status = '0',
        $provider_response = null
    ) {
        if (
            $this->data = parent::$db->run_insert(
                'UPDATE transactions_tbl SET response_description = ?, transaction_id =?, status =?  WHERE request_id = ?',
                [$provider_response ?? $reason, $transaction_id, $status, $trans_id]
            )
        ) {
            if ((int)$status===1) {
                try {
                    $s=parent::$db->prepare('SELECT id FROM transactions_tbl WHERE request_id=? AND status=1 AND is_bill=1 LIMIT 1');
                    $s->execute([$trans_id]); $id=$s->fetchColumn();
                    if ($id) \adildata_web_referrals()->processPurchase((int)$id);
                } catch (\Throwable $error) { error_log('Referral commission remains pending after purchase confirmation.'); }
            }
            return true;
        }
    }

    public function GetCheapDataPlan($network_id)
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT t1.*, t2.data_type, t2.title FROM sme_data_tbl as t1 
                JOIN sme_data_type_tbl as t2 ON t1.data_type_id = t2.id
                 WHERE t1.network_id  = ?',
                [$network_id]
            )
        ) {
            return json_encode($this->data);
        }
    }

    public function GetDataPlan($network_id)
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT t1.*, t2.data_type, t2.title, t3.api_name as provider FROM plans as t1 
                JOIN plan_types as t2 ON t1.plan_type_id = t2.id
                JOIN api_settings as t3 ON t1.api_id = t3.id 
                 WHERE t1.network_id  = ? AND t3.is_active = ?',
                [$network_id, 1]
            )
        ) {
            return json_encode($this->data);
        }
    }

    public function GetDataPlanType1($network_id, $str = null)
    {
        try {
            require_once dirname(__DIR__, 2) . '/inc/vtpass.inc.php';
            $service = strtolower(trim((string) $network_id));
            $rows = \adildata_web_vtpass()->catalog($service)['content']['variations'];
            $plans = [];
            foreach ($rows as $row) {
                if (!isset($row['name'], $row['variation_amount'], $row['variation_code'])
                    || ($str && stripos($row['name'], $str) === false)) {
                    continue;
                }
                $plans[] = ['name' => $row['name'], 'amount' => $row['variation_amount'], 'id' => $row['variation_code']];
            }
            return $plans;
        } catch (\RuntimeException $error) {
            return [];
        }
    }

    public function GetDataPlanType($network_id)
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT DISTINCT t2.id, t2.title, t2.data_type, t1.network_id 
                 FROM plans as t1
                 JOIN plan_types as t2 ON t1.plan_type_id = t2.id
                 JOIN api_settings as t3 ON t1.api_id = t3.id
                 WHERE t1.network_id = ? AND t3.is_active = 1
                 ORDER BY t2.title',
                [$network_id]
            )
        ) {
            return json_encode($this->data);
        }
    }

    public function GetExamTypes()
    {
        $supported =  ["waec-registration" => ["id" => "waec-registration", "name" => "WAEC Reg.", "variation" => "api/service-variations?serviceID=waec-registration", "id_verify" => null, "pay" => "api/pay"], "waec" => ["id" => "waec", "name" => "WAEC Result Checker", "variation" => "api/service-variations?serviceID=waec",  "id_verify" => null, "pay" => "api/pay"], "jamb" => ["id" => "jamb", "name" => "JAMB PIN", "variation" => "api/service-variations?serviceID=jamb",  "id_verify" => "api/merchant-verify", "pay" => "api/pay"]];
        return $supported;
    }

    public function GetSingleExamType($exam_type)
    {
        $supported =  ["waec-registration" => ["id" => "waec-registration", "name" => "WAEC Reg.", "variation" => "api/service-variations?serviceID=waec-registration", "id_verify" => null, "pay" => "api/pay"], "waec" => ["id" => "waec", "name" => "WAEC Result Checker", "variation" => "api/service-variations?serviceID=waec",  "id_verify" => null, "pay" => "api/pay"], "jamb" => ["id" => "jamb", "name" => "JAMB PIN", "variation" => "api/service-variations?serviceID=jamb",  "id_verify" => "api/merchant-verify", "pay" => "api/pay"]];
        return (isset($supported[$exam_type])?$supported[$exam_type]:[]);
    }

    public function getExamTypeVariation($id)
    {
        return $this->GetSingleExamType($id) ? $this->GetTvSubscriptionVariations($id) : [];
    }

    public function verifyJambId($id, $id_num, $type)
    {
        try {
            if ($id !== 'jamb' || !preg_match('/^[0-9]{10}$/D', (string) $id_num)) {
                throw new \RuntimeException('Enter a valid JAMB profile ID.');
            }
            require_once dirname(__DIR__, 2) . '/inc/vtpass.inc.php';
            $result = \adildata_web_vtpass()->verify(['billersCode' => (string) $id_num, 'serviceID' => $id, 'type' => (string) $type]);
            $name = $result['content']['Customer_Name'] ?? '';
            if (\Adildata\VtpassClient::code($result) !== '000' || !is_string($name) || trim($name) === '') {
                throw new \RuntimeException('VTPass could not verify this JAMB profile ID.');
            }
            echo json_encode(['status' => 'success', 'data' => ['name' => $name]]);
        } catch (\RuntimeException $error) {
            echo json_encode(['status' => 'failed', 'msg' => $error->getMessage(), 'data' => []]);
        }
    }

    public function buyExamPin($post){
    global $Auth;
    $id = $post["exam_type"];
    $plan = $post["exam_plan"];
    $number = $post["profile_id"];
    $amount = $post["amount"];
    $trans_id = $post["trans_id"];
    $qty = $post["qty"];

    $exam = $this->GetSingleExamType($id);

    if (!$exam){
        return false;
    }

    $url = VTPASS_LINK.$exam["pay"];

    if ($id == "jamb"){
        $params = [
          "request_id" => $trans_id,
          "billersCode" => $number,
          "serviceID" => $id,
          "variation_code" => $plan,
          "phone" =>  $Auth->phone,
       ];
    }else{
       $params = [
          "request_id" => $trans_id,
          "serviceID" => $id,
          "variation_code" => $plan,
          "phone" => $Auth->phone,
          "quantity" => $qty,
      ];
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, CURL_SSL_VERIFY);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        'api-key: ' . VTPASS_API_KEY,
                'secret-key: ' . VTPASS_SECRET_KEY,
    ]);

    $res = curl_exec($ch);

    if (curl_errno($ch)) {
        return false;
    }

    $json = json_decode($res, true);

    if (!$json["code"] || $json["code"] != "000" || isset($json["content"]["error"])){
        return false;
    }

    $data = $json["content"];
    if (strtolower($data["transactions"]["status"]) == "delivered"){
        $array = [];
        if ($id == "jamb"){
            $pin = trim(explode(":", $json["Pin"])[1]);
            array_push($array, [$pin, ""]);
        }else if ($id == "waec-registration"){
            foreach ($json["tokens"] as $key => $tk){
                array_push($array, [$tk, ""]);
            }
        }else if ($id == "waec"){
            foreach ($json["cards"] as $key => $card){
                array_push($array, [$card["Pin"], $card["Serial"]]);
            }
        }
        return json_decode(json_encode(["success" => "true", "status" => "Successful", "reference_no" => $data["transactions"]["transactionId"],"msg" => "payment made successfully", "data" => $array]));
    }else{
        return false;
    }
    }

    public function GetCheapDataPlanDirectPrice($plan_id)
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT direct_price FROM sme_data_tbl WHERE plan_id  = ? LIMIT 1',
                [$plan_id]
            )
        ) {
            return $this->data[0];
        }
    }

    public function GetPinAndTokenTrans($email, $role)
    {
        if (
            $this->data = parent::$db->run_select(
                "SELECT * FROM save_pin_and_token_buy WHERE super_admin IN($role) OR email  = ?",
                [$email]
            )
        ) {
            return $this->data;
        }
    }

    public function GetSinglePinAndTokenTrans($trans_id)
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT save_pin_and_token_buy.*, transactions_tbl.amount,transactions_tbl.phone FROM save_pin_and_token_buy LEFT JOIN transactions_tbl ON transactions_tbl.transaction_id = save_pin_and_token_buy.trans_id  WHERE save_pin_and_token_buy.trans_id = ?',
                [$trans_id]
            )
        ) {
            return $this->data;
        }
    }

    public function GetAPISetting($status = 1)
    {
        if (
            $this->data = parent::$db->run_select(
                'SELECT * FROM api_settings  WHERE is_active = ?',
                [$status]
            )
        ) {
            return $this->data[0];
        }
    }
    
    
    
    
   public function BuyCheaperDataBundle($arrayForm = null)
   {
       // Use provided array or fallback to $_POST
       $data = $arrayForm ?? $_POST;
       
       $network_id    = (int) ($data['network_name'] ?? 0);
       if ($network_id === 0 && !empty($data['network_slug'])) {
           $slugKey = preg_replace('/-data$/', '', strtolower(trim((string) $data['network_slug'])));
           $slugMap = ['mtn' => 1, 'glo' => 2, 'etisalat' => 3, '9mobile' => 3, 'airtel' => 4];
           $network_id = $slugMap[$slugKey] ?? 0;
       }
       $mobile_number = (string) ($data['mobile_num'] ?? '');
       $plan_id       = (string) ($data['variation_code'] ?? ''); // Variation code can be "id{BRK}price" or just "id"
       $amount        = ($data['amount'] ?? 0);
       $trans_id      = ($data['trans_id'] ?? '');
       $network_slug  = ($data['network_slug'] ?? '');

       // Get the active API provider from api_settings
       $apiSetting = $this->GetAPISetting();
       if (!$apiSetting) {
           return (object)["status" => "Failed", "api_response" => "No active API provider found"];
       }

       // Branch by provider type
       if (strpos(strtolower($apiSetting->api_url), 'vtpass') !== false) {
           // VTPass Style
           // Clean variation code
           $variation_parts = explode("{BRK}", $plan_id);
           $clean_variation_code = $variation_parts[0];

           $params = [
               "request_id" => $trans_id,
               "billersCode" => $mobile_number,
               "serviceID" => $network_slug,
               "variation_code" => $clean_variation_code,
               "amount" => $amount,
               "phone" => $mobile_number,
           ];

           $curl = curl_init();
           curl_setopt_array($curl, [
               CURLOPT_URL => VTPASS_LINK . "api/pay",
               CURLOPT_RETURNTRANSFER => true,
               CURLOPT_ENCODING => '',
               CURLOPT_MAXREDIRS => 10,
               CURLOPT_TIMEOUT => 30,
               CURLOPT_SSL_VERIFYPEER => CURL_SSL_VERIFY,
               CURLOPT_FOLLOWLOCATION => true,
               CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
               CURLOPT_CUSTOMREQUEST => 'POST',
               CURLOPT_POSTFIELDS => json_encode($params),
               CURLOPT_HTTPHEADER => [
                   'Content-Type: application/json',
                   'Accept: application/json',
                   'api-key: ' . VTPASS_API_KEY,
                'secret-key: ' . VTPASS_SECRET_KEY,
               ],
           ]);

           $response = curl_exec($curl);
           curl_close($curl);
           $res1 = json_decode($response, true);

           if (isset($res1["code"]) && isset($res1["content"]["transactions"])) {
               $res = $res1["content"]["transactions"];
               $array = [
                   "id" => $res["transactionId"],
                   "status" => ($res["status"] == "delivered" || $res["status"] == "pending") ? "Successful" : "Failed",
                   "referral_response" => json_encode(['status'=>$res['status']??'unknown','code'=>$res1['code']]),
                   "api_response" => $res1["response_description"],
                   "plan_name" => $res["product_name"],
                   "mobile_number" => $mobile_number
               ];
               return (object)$array;
           }
           return (object)["status" => "Failed", "api_response" => "VTPass transaction failed"];
           
        } else {
           // Husmodata / Datastation Style
           // Trim URL and API key to remove hidden whitespace/newlines from DB
           $url = trim($apiSetting->api_url);
           $api_key = trim($apiSetting->api_key);

           // Variation code might be "id{BRK}price"
           $variation_parts = explode("{BRK}", $plan_id);
           $clean_plan_id = $variation_parts[0];

           $payload = [
               "network" => $network_id,
               "mobile_number" => $mobile_number,
               "plan" => (int)$clean_plan_id,
               "Ported_number" => true
           ];

           $json_payload = json_encode($payload);

           // Log request for debugging
           error_log("=== Data Purchase API Request ===");
           error_log("Provider: " . ($apiSetting->api_name ?? 'Unknown'));
           error_log("URL: [" . $url . "]");
           error_log("API Key length: " . strlen($api_key));
           error_log("Payload: " . $json_payload);

           $curl = curl_init();
           curl_setopt($curl, CURLOPT_URL, $url);
           curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
           curl_setopt($curl, CURLOPT_POST, true);
           curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
           curl_setopt($curl, CURLOPT_POSTFIELDS, $json_payload);
           curl_setopt($curl, CURLOPT_HTTPHEADER, [
               "Authorization: Token " . $api_key,
               "Content-Type: application/json",
               "Accept: application/json"
           ]);

           $response = curl_exec($curl);
           $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
           $curl_err = curl_error($curl);
           $this->logVtuDebug('data', $url, $payload, (int) $http_code, (string) $response, $curl_err);
           if ($curl_err !== '') {
               error_log("CURL Error: " . $curl_err);
               curl_close($curl);
               return (object)["Status" => "Failed", "status" => "Failed", "api_response" => "CURL Error: " . $curl_err];
           }
           curl_close($curl);

           // Log raw response for debugging
           error_log("HTTP Code: " . $http_code);
           error_log("Raw Response: " . $response);

           $Response_result = json_decode($response);

           if (!$Response_result) {
               error_log("Failed to decode API response");
               return (object)["Status" => "Failed", "status" => "Failed", "api_response" => "Invalid API response (HTTP $http_code)"];
           }

           error_log("Decoded Response: " . print_r($Response_result, true));

           // Normalize response: detect success from various response formats
           // Husmodata typically returns: Status, id, plan_name, mobile_number, etc.
           // Datastation may use slightly different field names
           $raw_status = $Response_result->Status ?? $Response_result->status ?? '';
           $is_api_success = (strtolower($raw_status) === 'successful' || strtolower($raw_status) === 'success');

           // Also check for error indicators
           // Husmodata returns errors as array: {"error":["message here"]}
           $error_msg = '';
           if (isset($Response_result->error) && !empty($Response_result->error)) {
               $is_api_success = false;
               if (is_array($Response_result->error)) {
                   $error_msg = implode('. ', $Response_result->error);
               } else {
                   $error_msg = $Response_result->error;
               }
           }

           // Build normalized response object
           $normalized = [
               "Status" => $is_api_success ? "Successful" : "Failed",
               "status" => $is_api_success ? "Successful" : "Failed",
               "referral_response" => json_encode(['status'=>$is_api_success?$raw_status:'failed']),
               "mobile_number" => $Response_result->mobile_number ?? $mobile_number,
               "api_response" => $is_api_success ? ($Response_result->api_response ?? "Transaction successful") : ((stripos((string)$error_msg, "balance") !== false || stripos((string)$error_msg, "wallet") !== false || empty($error_msg)) ? "Transaction could not be completed. Please try again later." : $error_msg),
               "plan_name" => $Response_result->plan_name ?? $Response_result->plan_network ?? '',
           ];

           // Preserve the id if present (success indicator)
           if (isset($Response_result->id) && $is_api_success) {
               $normalized["id"] = $Response_result->id;
           }

           // Copy over any extra fields from the raw response
           if (isset($Response_result->balance_before)) $normalized["balance_before"] = $Response_result->balance_before;
           if (isset($Response_result->balance_after)) $normalized["balance_after"] = $Response_result->balance_after;
           if (isset($Response_result->plan_amount)) $normalized["plan_amount"] = $Response_result->plan_amount;

           error_log("Normalized Status: " . $normalized["Status"]);

           return (object)$normalized;
       }
   }
    // public function BuyCheaperDataBundle($arrayForm)
    // {
       
    //     $network_id = $_POST['network_name'];
    //     $mobile_number = $_POST['mobile_num'];
    //     $plan_id = $_POST['variation_code'];
    //     echo "Network Id :" .$network_id;
    //     echo "Plan Id: ".$plan_id ;
    //     $apiSetting = $this->GetAPISetting();

    //     $curl = curl_init();

    //     curl_setopt_array($curl, [
    //         CURLOPT_URL => $apiSetting->api_url,
    //         CURLOPT_RETURNTRANSFER => true,
    //         CURLOPT_ENCODING => '',
    //         CURLOPT_MAXREDIRS => 10,
    //         CURLOPT_TIMEOUT => 0,
    //         CURLOPT_SSL_VERIFYPEER => CURL_SSL_VERIFY,
    //         CURLOPT_FOLLOWLOCATION => true,
    //         CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
    //         CURLOPT_CUSTOMREQUEST => 'POST',
    //         CURLOPT_POSTFIELDS =>
    //         '{"network": "' .
    //             $network_id .
    //             '",
    //         "mobile_number": "' .
    //             $mobile_number .
    //             '",
    //         "plan": "' .
    //             $plan_id .
    //             '",
    //         "Ported_number":true}',
    //         CURLOPT_HTTPHEADER => [
    //             'Authorization: Token ' . $apiSetting->api_key,
    //             'Content-Type: application/json',
    //         ],
    //     ]);

    //     $response = curl_exec($curl);

    //     curl_close($curl);
        
    //     $Response_result = json_decode($response);

    //     if ($Response_result) {
    //         return $Response_result;
    //     } else {
    //         return false;
    //     }
    // }

    // public function BuyCheaperDataBundle1($arrayForm)
    // {
    //     global $Auth;
    //     $network_slug = $arrayForm["network_slug"];
    //     $variation_code = $arrayForm["variation_code"];
    //     $amount = $arrayForm["amount"];
    //     $mobile_no = $arrayForm["mobile_num"];
    //     $trans_id = $arrayForm["trans_id"];

    //     $params = [
    //         "request_id" => $trans_id,
    //         "billersCode" => $mobile_no,
    //         "serviceID" => $network_slug,
    //         "variation_code" => $variation_code,
    //         "amount" => $amount,
    //         "phone" => $mobile_no,
    //     ];

    //     //$apiSetting = $this->GetAPISetting();

    //     $curl = curl_init();

    //     curl_setopt_array($curl, [
    //         CURLOPT_URL => VTPASS_LINK."api/pay",
    //         CURLOPT_RETURNTRANSFER => true,
    //         CURLOPT_ENCODING => '',
    //         CURLOPT_MAXREDIRS => 10,
    //         CURLOPT_TIMEOUT => 0,
    //         CURLOPT_SSL_VERIFYPEER => CURL_SSL_VERIFY,
    //         CURLOPT_FOLLOWLOCATION => true,
    //         CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
    //         CURLOPT_CUSTOMREQUEST => 'POST',
    //         CURLOPT_POSTFIELDS => json_encode($params),
    //         CURLOPT_HTTPHEADER =>[
    //             'Content-Type: application/json',
    //             'Accept: application/json',
    //             'api-key: ' . VTPASS_API_KEY,
    //             'secret-key: ' . VTPASS_SECRET_KEY,
    //         ],
    //     ]);

    //     $response = curl_exec($curl);

    //     curl_close($curl);
    //     $res1 = json_decode($response, true);

    //     if (isset($res1["code"]) && isset($res1["content"]["transactions"])){
    //         $res = $res1["content"]["transactions"];
    //         $array = ["id" => $res["transactionId"], "status" => $res["status"] == "delivered" ||  $res["status"] == "pending"?"Successful":"Failed", "api_response" => $res1["response_description"], "plan_name" => $res["product_name"], "mobile_number" => $mobile_no];
    //         $obj = (object) $array;
    //         return $obj;
    //     }else {
    //         return false;
    //     }
    // }
    public function BuyCheaperDataBundle1($arrayForm)
    {
        global $Auth;
        $network_slug = $arrayForm["network_slug"];
        $variation_code = $arrayForm["variation_code"];
        $amount = $arrayForm["amount"];
        $mobile_no = $arrayForm["mobile_num"];
        $trans_id = $arrayForm["trans_id"];
    
        // Extract variation code properly (remove amount part if exists)
        $variation_parts = explode("{BRK}", $variation_code);
        $clean_variation_code = $variation_parts[0];
    
        $params = [
            "request_id" => $trans_id,
            "billersCode" => $mobile_no,
            "serviceID" => $network_slug,
            "variation_code" => $clean_variation_code,
            "amount" => $amount,
            "phone" => $mobile_no,
        ];
    
        $curl = curl_init();
    
        curl_setopt_array($curl, [
            CURLOPT_URL => VTPASS_LINK."api/pay",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30, // Reduced from 0 to 30 seconds
            CURLOPT_SSL_VERIFYPEER => CURL_SSL_VERIFY,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($params),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'api-key: ' . VTPASS_API_KEY,
                'secret-key: ' . VTPASS_SECRET_KEY,
            ],
        ]);
    
        $response = curl_exec($curl);
        $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($curl);
        curl_close($curl);
    
        // Log the API response for debugging
        error_log("VTPass API Response: " . $response);
        error_log("VTPass HTTP Code: " . $http_code);
    
        if ($response === false) {
            error_log("CURL Error: " . $curl_error);
            return false;
        }
    
        $res1 = json_decode($response, true);
    
        if (isset($res1["code"]) && $res1["code"] == "000" && isset($res1["content"]["transactions"])) {
            $res = $res1["content"]["transactions"];
            $array = [
                "id" => $res["transactionId"], 
                "status" => ($res["status"] == "delivered" || $res["status"] == "pending") ? "Successful" : "Failed", 
                "referral_response" => json_encode(['status'=>$res['status']??'unknown','code'=>$res1['code']]),
                "api_response" => $res1["response_description"], 
                "plan_name" => $res["product_name"], 
                "mobile_number" => $mobile_no
            ];
            return (object) $array;
        } else {
            // Return detailed error information
            $error_msg = $res1["response_description"] ?? $res1["error"] ?? "Unknown API error";
            error_log("VTPass API Error: " . $error_msg);
            return false;
        }
    }

    public function BuyCheaperDataBundle_Requery(
        $mobile_number,
        $plan_id,
        $network_id,
        $trans_id
    ) {
        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://www.datahouse.com.ng/api/data/',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS =>
            '{"network": "' .
                $network_id .
                '",
"mobile_number": "' .
                $mobile_number .
                '",
"plan": "' .
                $plan_id .
                '",
"Ported_number":true}',
            CURLOPT_HTTPHEADER => [
                'Authorization: Token 630e90c465df180bb0b542dc9b40a2143c65c832',
                'Content-Type: application/json',
            ],
        ]);

        $response = curl_exec($curl);

        curl_close($curl);
        $Response_result = json_decode($response);

        if (isset($Response_result->Status)) {
            if ($Response_result->Status === 'successful') {
                $status = 1;

                if (
                    $this->Confirm_My_Trans(
                        $Response_result->Status,
                        $trans_id,
                        $trans_id,
                        $status
                    )
                ) {
                    return $Response_result;
                }
            } else {
                return false;
            }
        } else {
            return false;
        }
    }

    public function BuyResultCheckerPin($exam_type, $qty)
    {
        switch ($exam_type) {
            case 'neco':
                $result_type = 'neco_v2';
                break;
            case 'waec':
                $result_type = 'waec_v2';
                break;
            case 'nabteb':
                $result_type = 'nabteb_v2';
                break;
            case 'nbais':
                $result_type = 'nbais_v2';
                break;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL =>
            'https://easyaccess.com.ng/api/' . $result_type . '.php',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => [
                'no_of_pins' => intval($qty),
            ],
            CURLOPT_HTTPHEADER => [
                'AuthorizationToken: 607bd98987afb996040bcffa261ff', //replace this with your authorization_token
                // 'AuthorizationToken: 48d95439cb3473b2c0d5de460abbf863', 
                'cache-control: no-cache',
            ],
        ]);
        $response = curl_exec($curl);
        curl_close($curl);
        return json_decode($response);
    }
}
