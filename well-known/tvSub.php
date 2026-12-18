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
    $smartcard = adildata_data_field($data, ['smartcard', 'smart_card_number', 'billersCode']);
    $serviceID = strtolower(adildata_data_field($data, ['serviceID', 'service_id', 'cablename']));
    $variation = adildata_data_field($data, ['variation', 'variation_code', 'cableplan']);
    $pin = adildata_data_field($data, ['pin']);
    $phone = adildata_data_field($data, ['phone']);

    if (!$token || $amount <= 0 || !$smartcard || !$serviceID || !$variation || !$pin) {
        echo json_encode(["success" => false, "message" => "All fields required"]);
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
    $userPhone = $user['phone'] ?? '';

    if ($pin !== "fingerprint" && !hash_equals((string) ($user['pin'] ?? ''), md5($pin))) {
        echo json_encode(["success" => false, "message" => "Invalid PIN"]);
        exit;
    }

    // Cable TV / bills are always fulfilled by VTpass.
    $provider = adildata_vtu_vtpass_provider($conn);
    if (!$provider) {
        echo json_encode(["success" => false, "message" => "No active TV subscription provider"]);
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

    $requestId = "TV_" . adildata_data_request_id();
    $isVtpass = adildata_vtu_is_vtpass($provider);

    if ($isVtpass) {
        $client = adildata_vtpass_client($provider);
        $client->requireMerchantKeys();
        $result = $client->post('pay', [
            "request_id" => $requestId,
            "serviceID" => $serviceID,
            "billersCode" => $smartcard,
            "variation_code" => $variation,
            "amount" => $amount,
            "phone" => $phone ?: $userPhone,
        ]);
        $res = $result['response'];
        $status = empty($result['error']) && $result['http_code'] >= 200 && $result['http_code'] < 300 && $res && \Adildata\VtpassClient::code($res) === "000";
    } else {
        $cableId = adildata_vtu_cable_id($serviceID);
        $cableUrl = adildata_vtu_endpoint((string) $provider['api_url'], 'cablesub');
        $result = adildata_vtu_http($cableUrl, (string) $provider['api_key'], [
            "cablename" => $cableId,
            "cableplan" => ctype_digit($variation) ? (int) $variation : $variation,
            "smart_card_number" => $smartcard,
        ]);
        $res = $result['response'];
        $status = empty($result['error']) && adildata_vtu_is_success($res, (int) $result['http_code']);
    }

    if (!$status) {
        $refund = adildata_data_sql($conn, 'UPDATE wallet_tbl SET balance=balance+? WHERE user_id=? LIMIT 1', 'ds', [$amount, $userId]);
        $refund->close();
    }

    $transactionId = (string) ($res['content']['transactions']['transactionId'] ?? $res['id'] ?? $res['ident'] ?? '');
    $productName = (string) ($res['content']['transactions']['product_name'] ?? $res['package'] ?? (strtoupper($serviceID) . ' Subscription'));
    $resJson = json_encode($res ?? ['error' => $result['error'] ?? 'Invalid response', 'http_code' => $result['http_code'] ?? 0]);
    $txStatus = $status ? 1 : 0;

    $ins = adildata_data_sql(
        $conn,
        "INSERT INTO transactions_tbl (unique_element, amount, real_amount, email, phone, transaction_id, request_id, product_name, response_description, status, transaction_date, is_bill, our_commission) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 1, 0)",
        'sddssssssi',
        [$smartcard, $amount, $amount, $email, $smartcard, $transactionId, $requestId, $productName, $resJson, $txStatus]
    );
    $txRowId = $ins->insert_id;
    $ins->close();
    if ($status && $txRowId > 0) {
        adildata_referral_complete((int) $txRowId);
    }

    $finalBalance = adildata_data_balance($conn, $email);
    echo json_encode([
        "success" => $status,
        "message" => $status ? "TV subscription successful" : adildata_data_message($res, "Transaction failed, refunded"),
        "balance" => $finalBalance,
        "request_id" => $requestId,
        "api_used" => $provider['api_name'],
        "transaction_id" => $transactionId,
        "api_response" => $res,
    ]);
} catch (Throwable $error) {
    echo json_encode([
        "success" => false,
        "message" => $error->getMessage() ?: "TV subscription service temporarily unavailable",
    ]);
}
