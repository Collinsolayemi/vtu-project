<?php

require_once __DIR__ . '/config/data-purchase.php';
adildata_data_headers();
require_once __DIR__ . '/conn.php';

try {
    $service = strtolower(adildata_data_field(adildata_data_input(), ['serviceID', 'service_id']));
    if (!in_array($service, \Adildata\VtpassClient::TV_SERVICES, true)) {
        throw new RuntimeException('Select a supported TV serviceID.', 400);
    }
    $provider = adildata_vtpass_client(adildata_vtpass_settings($conn));
    echo json_encode($provider->catalog($service));
} catch (Throwable $error) {
    $public = $error instanceof RuntimeException && in_array($error->getCode(), [400, 502, 503], true);
    echo json_encode(['response_description' => '999',
        'message' => $public ? $error->getMessage() : 'TV plans are temporarily unavailable.']);
}
