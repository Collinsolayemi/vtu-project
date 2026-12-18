<?php
require_once __DIR__ . '/config/data-purchase.php';
adildata_data_headers();
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/transactionToken.php';

try {
    $input = adildata_data_input();
    $verified = verifyUserToken($conn, adildata_data_token($input));
    if (!$verified['success']) {
        echo json_encode($verified);
        exit;
    }
    echo json_encode(adildata_purchase_data($conn, $verified['user'], $input, true));
} catch (Throwable $error) {
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
}
