<?php
require_once __DIR__ . '/config/data-purchase.php';
require_once __DIR__ . '/config/vtu-providers.php';
adildata_data_headers();
require_once __DIR__ . '/conn.php';

try {
    $input = adildata_data_input();
    $rawNetwork = adildata_data_field($input, ['network', 'serviceID']);
    $service = adildata_data_service($rawNetwork);
    $source = strtolower(adildata_data_field($input, ['source', 'provider']));

    $vtpass = adildata_vtpass_settings($conn);
    $vtpassActive = ((int) ($vtpass['is_active'] ?? 0)) === 1;

    if ($source !== 'vtpass' && !$vtpassActive) {
        $localPlans = adildata_vtu_local_data_plans($conn, $rawNetwork);
        if (!empty($localPlans)) {
            echo json_encode(['success' => true, 'source' => 'local_plans', 'plans' => $localPlans]);
            exit;
        }
    }

    try {
        $plans = adildata_vtpass_plans($conn, $service);
        echo json_encode(['success' => true, 'source' => 'vtpass', 'plans' => $plans]);
    } catch (Throwable $vtpassError) {
        $localPlans = adildata_vtu_local_data_plans($conn, $rawNetwork);
        if (!empty($localPlans)) {
            echo json_encode(['success' => true, 'source' => 'local_plans', 'plans' => $localPlans]);
            exit;
        }
        throw $vtpassError;
    }
} catch (Throwable $error) {
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
}
