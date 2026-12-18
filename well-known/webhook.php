<?php
require_once __DIR__ . '/config/monnify.php';
header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'message' => 'POST required']);
    exit;
}
$raw = file_get_contents('php://input');
$signature = trim($_SERVER['HTTP_MONNIFY_SIGNATURE'] ?? '');
if (!preg_match('/^[a-f0-9]{128}$/i', $signature)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Invalid Monnify signature']);
    exit;
}
try {
    require_once __DIR__ . '/conn.php';
    $configuration = adildata_monnify_config($conn);
    if (!hash_equals(hash_hmac('sha512', $raw, $configuration['secret']), strtolower($signature))) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Invalid Monnify signature']);
        exit;
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) throw new RuntimeException('Invalid Monnify payload.', 400);
    $result = adildata_monnify_deposit($conn, $configuration, $payload);
    $response = json_encode($result);
    header('Content-Length: ' . strlen($response));
    echo $response;
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    else { if (ob_get_level() > 0) ob_flush(); flush(); }
    // Push delivery happens after the credited deposit has been acknowledged.
    if (isset($result['email'], $result['amount'], $result['new_balance'])) {
        try {
            require_once __DIR__ . '/fcm_helper.php';
            if (function_exists('sendUserPushNotification')) sendUserPushNotification($conn, $result['email'], 'Wallet Credited', '₦' . number_format($result['amount'], 2) . ' has been added to your wallet.', ['type' => 'wallet_credit', 'amount' => (string) $result['amount'], 'balance' => (string) $result['new_balance'], 'reference' => $result['reference']]);
        } catch (Throwable $error) { error_log('Monnify deposit recorded; push delivery unavailable.'); }
    }
} catch (Throwable $error) {
    $code = (int) $error->getCode();
    http_response_code($code >= 400 && $code <= 599 ? $code : 500);
    echo json_encode(['status' => 'error', 'message' => $error->getMessage()]);
}
