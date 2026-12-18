<?php
require_once __DIR__ . '/config/data-purchase.php';
require_once __DIR__ . '/config/vtu-providers.php';
adildata_data_headers();

include_once 'conn.php';
require_once 'transactionToken.php';

try {
    $data = adildata_data_input();
    $token = adildata_data_token($data);
    $amount = (float) ($data['amount'] ?? 0);
    $number = adildata_data_field($data, ['number', 'phone', 'mobile_number']);
    $rawNetwork = adildata_data_field($data, ['network', 'serviceID']);
    $pin = adildata_data_field($data, ['pin']);

    if (!$token || $amount <= 0 || !$number || !$rawNetwork || !$pin) {
        echo json_encode(["success" => false, "message" => "All fields required"]);
        exit;
    }

    $number = preg_replace('/[\s()-]+/', '', $number);
    if (preg_match('/^(?:\+?234)(\d{10})$/', $number, $m)) {
        $number = '0' . $m[1];
    }
    if (!preg_match('/^0\d{10}$/', $number)) {
        echo json_encode(["success" => false, "message" => "Enter a valid Nigerian phone number"]);
        exit;
    }

    $verify = verifyUserToken($conn, $token);
    if (!$verify['success']) {
        echo json_encode($verify);
        exit;
    }

    $user = $verify['user'];
    adildata_referral_prepare();
    $userId = $user['email'];
    $email = $user['email'];

    if ($pin !== "fingerprint" && !hash_equals((string) ($user['pin'] ?? ''), md5($pin))) {
        echo json_encode(["success" => false, "message" => "Invalid PIN"]);
        exit;
    }

    // Pick active provider: VTpass if active, otherwise Bardetech / Datastation / Husmodata
    $provider = adildata_vtu_active_provider($conn, true);
    if (!$provider) {
        echo json_encode(["success" => false, "message" => "No active airtime provider configured"]);
        exit;
    }

    $conn->begin_transaction();
    try {
        $stmt = adildata_data_sql($conn, 'UPDATE wallet_tbl SET balance=balance-? WHERE user_id=? AND balance>=? LIMIT 1', 'dsd', [$amount, $userId, $amount]);
        $debited = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$debited) {
            $conn->rollback();
            echo json_encode(["success" => false, "message" => "Insufficient balance"]);
            exit;
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    $requestId = adildata_data_request_id();
    $isVtpass = adildata_vtu_is_vtpass($provider);

    if ($isVtpass) {
        $networkMap = ['mtn' => 'mtn', 'airtel' => 'airtel', 'glo' => 'glo', '9mobile' => 'etisalat', 'etisalat' => 'etisalat'];
        $serviceID = $networkMap[strtolower(preg_replace('/-airtime$/', '', $rawNetwork))] ?? strtolower($rawNetwork);
        $client = adildata_vtpass_client($provider);
        $client->requireMerchantKeys();
        $result = $client->post('pay', [
            'request_id' => $requestId,
            'serviceID' => $serviceID,
            'amount' => $amount,
            'phone' => $number,
        ]);
        $res = $result['response'];
        $status = empty($result['error']) && $result['http_code'] >= 200 && $result['http_code'] < 300 && $res && \Adildata\VtpassClient::code($res) === '000';
    } else {
        $networkId = adildata_vtu_network_id($rawNetwork);
        $topupUrl = adildata_vtu_endpoint((string) $provider['api_url'], 'topup');
        $result = adildata_vtu_http($topupUrl, (string) $provider['api_key'], [
            'network' => $networkId,
            'amount' => $amount,
            'mobile_number' => $number,
            'Ported_number' => true,
            'airtime_type' => 'VTU',
        ]);
        $res = $result['response'];
        $status = empty($result['error']) && adildata_vtu_is_success($res, (int) $result['http_code']);
    }

    if (!$status) {
        $refund = adildata_data_sql($conn, 'UPDATE wallet_tbl SET balance=balance+? WHERE user_id=? LIMIT 1', 'ds', [$amount, $userId]);
        $refund->close();
    }

    $transactionId = (string) ($res['content']['transactions']['transactionId'] ?? $res['id'] ?? $res['ident'] ?? '');
    $resJson = json_encode($res ?? ['error' => $result['error'] ?? 'Invalid response', 'http_code' => $result['http_code'] ?? 0]);
    $txStatus = $status ? 1 : 0;
    $ins = adildata_data_sql(
        $conn,
        "INSERT INTO transactions_tbl (unique_element,amount,real_amount,email,phone,transaction_id,request_id,product_name,response_description,status,transaction_date,is_bill,our_commission) VALUES (?,?,?,?,?,?,?,?,?,?,NOW(),1,0)",
        'sddssssssi',
        [$number, $amount, $amount, $email, $number, $transactionId, $requestId, 'Airtime Recharge', $resJson, $txStatus]
    );
    $txRowId = $ins->insert_id;
    $ins->close();
    if ($status && $txRowId > 0) {
        adildata_referral_complete((int) $txRowId);
    }

    $finalBalance = adildata_data_balance($conn, $email);
    echo json_encode([
        "success" => $status,
        "message" => $status ? "Airtime purchased successfully" : adildata_data_message($res, "Transaction failed, wallet refunded"),
        "balance" => $finalBalance,
        "request_id" => $requestId,
        "api_used" => $provider['api_name'],
        "transaction_id" => $transactionId,
        "api_response" => $res,
    ]);
} catch (Throwable $error) {
    echo json_encode([
        "success" => false,
        "message" => $error->getMessage() ?: "Airtime service temporarily unavailable",
    ]);
}
