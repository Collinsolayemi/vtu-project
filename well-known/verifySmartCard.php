<?php

use Adildata\VtpassClient;

require_once __DIR__ . '/config/data-purchase.php';
require_once __DIR__ . '/config/vtu-providers.php';
adildata_data_headers();
require_once __DIR__ . '/conn.php';

try {
    $input = adildata_data_input();
    $number = adildata_data_field($input, ['smartcard', 'billersCode', 'smart_card_number']);
    $service = strtolower(adildata_data_field($input, ['serviceID', 'service_id', 'cablename']));
    if (!preg_match('/^[0-9]{6,16}$/D', $number) || !in_array($service, ['dstv', 'gotv', 'startimes'], true)) {
        throw new RuntimeException('Enter a valid smartcard and serviceID.', 400);
    }

    // Cable TV verification is always done on VTpass.
    $provider = null;
    if ($provider && !adildata_vtu_is_vtpass($provider)) {
        $url = adildata_vtu_endpoint((string) $provider['api_url'], 'validateiuc')
            . '?' . http_build_query(['smart_card_number' => $number, 'cablename' => strtoupper($service)]);
        $res = adildata_vtu_http($url, (string) $provider['api_key']);
        $reply = $res['response'];
        $name = $reply['name'] ?? $reply['Customer_Name'] ?? $reply['customer_name'] ?? '';
        if (empty($res['error']) && $res['http_code'] >= 200 && $res['http_code'] < 300
            && is_string($name) && trim($name) !== '' && empty($reply['invalid'])) {
            echo json_encode([
                'success' => true,
                'message' => 'Verification successful',
                'data' => ['customer_name' => trim($name), 'status' => '000', 'raw' => $reply],
            ]);
            return;
        }
    }

    $vtpass = adildata_vtpass_client(adildata_vtpass_settings($conn));
    $reply = $vtpass->verify(['billersCode' => $number, 'serviceID' => $service]);
    $name = $reply['content']['Customer_Name'] ?? '';
    if (VtpassClient::code($reply) !== '000' || !is_string($name) || trim($name) === '' || !empty($reply['content']['error'])) {
        echo json_encode(['success' => false, 'message' => 'Invalid smartcard or unable to verify', 'api_response' => $reply]);
        return;
    }
    echo json_encode([
        'success' => true,
        'message' => 'Verification successful',
        'data' => ['customer_name' => $name, 'status' => '000', 'raw' => $reply],
    ]);
} catch (Throwable $error) {
    $public = $error instanceof RuntimeException && in_array($error->getCode(), [400, 502, 503], true);
    echo json_encode([
        'success' => false,
        'message' => $public ? $error->getMessage() : 'Smartcard verification is temporarily unavailable.',
    ]);
}
