<?php

use Adildata\VtpassClient;

require_once __DIR__ . '/config/data-purchase.php';
require_once __DIR__ . '/config/vtu-providers.php';
adildata_data_headers();
require_once __DIR__ . '/conn.php';

try {
    $input = adildata_data_input();
    $meter = adildata_data_field($input, ['meter', 'billersCode', 'meter_number']);
    $service = strtolower(adildata_data_field($input, ['serviceID', 'service_id', 'disco_name']));
    $type = strtolower(adildata_data_field($input, ['type', 'variation_code', 'mtype']));
    if (!preg_match('/^[0-9]{5,30}$/D', $meter) || !in_array($service, VtpassClient::ELECTRICITY_SERVICES, true)
        || !in_array($type, ['prepaid', 'postpaid'], true)) {
        throw new RuntimeException('Enter a valid meter, electricity serviceID and type.', 400);
    }

    // Meter verification is always done on VTpass.
    $provider = null;
    if ($provider && !adildata_vtu_is_vtpass($provider)) {
        $discoId = adildata_vtu_disco_id($service);
        $url = adildata_vtu_endpoint((string) $provider['api_url'], 'validatemeter')
            . '?' . http_build_query([
                'meternumber' => $meter,
                'disconame' => $discoId,
                'mtype' => ucfirst($type),
            ]);
        $res = adildata_vtu_http($url, (string) $provider['api_key']);
        $reply = $res['response'];
        $name = $reply['name'] ?? $reply['Customer_Name'] ?? $reply['customer_name'] ?? '';
        if (empty($res['error']) && $res['http_code'] >= 200 && $res['http_code'] < 300
            && is_string($name) && trim($name) !== '' && empty($reply['invalid'])) {
            echo json_encode([
                'code' => '000',
                'content' => [
                    'Customer_Name' => trim($name),
                    'Address' => $reply['address'] ?? $reply['Address'] ?? '',
                    'Meter_Number' => $meter,
                    'Meter_Type' => strtoupper($type),
                ],
                'api_used' => $provider['api_name'],
                'raw' => $reply,
            ]);
            return;
        }
    }

    $vtpass = adildata_vtpass_client(adildata_vtpass_settings($conn));
    $reply = $vtpass->verify(['billersCode' => $meter, 'serviceID' => $service, 'type' => $type]);
    $reply['code'] = VtpassClient::code($reply) ?: '999';
    echo json_encode($reply);
} catch (Throwable $error) {
    $public = $error instanceof RuntimeException && in_array($error->getCode(), [400, 502, 503], true);
    echo json_encode([
        'code' => '999',
        'message' => $public ? $error->getMessage() : 'Meter verification is temporarily unavailable.',
    ]);
}
