<?php
require_once __DIR__ . '/config/data-purchase.php';
adildata_data_headers();
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/transactionToken.php';
require_once __DIR__ . '/config/monnify.php';
try {
    $input = adildata_data_input();
    $verified = verifyUserToken($conn, adildata_data_token($input));
    if (!$verified['success']) { echo json_encode($verified); exit; }
    $result = adildata_monnify_create_account($conn, $verified['user']);
    echo json_encode(adildata_monnify_account_response(adildata_monnify_user($conn, $verified['user']['email']), $result['message']));
} catch (Throwable $error) {
    echo json_encode(['success' => false, 'provider' => 'Monnify', 'message' => $error->getMessage()]);
}
