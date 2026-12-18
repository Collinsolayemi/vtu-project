<?php
require_once __DIR__ . '/config/data-purchase.php';
require_once __DIR__ . '/config/vtu-providers.php';
adildata_data_headers();
require_once __DIR__ . '/conn.php';

/*
 * Data bundles  => VTpass (plan_id is the VTpass variation_code)
 * SME / CG / ... => Bardetech only (plan_id is the local plans.id, numeric)
 * Optional ?source=vtpass | bardetech (or local) to return only one group.
 * Buying any of these plans through buyData.php routes to the right provider automatically.
 */
try {
    $input = adildata_data_input();
    $rawNetwork = adildata_data_field($input, ['network', 'serviceID']);
    $service = adildata_data_service($rawNetwork);
    $source = strtolower(adildata_data_field($input, ['source', 'provider']));
    $wantVtpass = !in_array($source, ['bardetech', 'local', 'local_plans'], true);
    $wantLocal = $source !== 'vtpass';

    $plans = [];
    $errors = [];

    if ($wantVtpass) {
        try {
            foreach (adildata_vtpass_plans($conn, $service) as $plan) {
                $plan['provider'] = 'vtpass';
                $plan['category'] = 'normal';
                $plans[] = $plan;
            }
        } catch (Throwable $vtpassError) {
            $errors[] = $vtpassError->getMessage();
        }
    }

    if ($wantLocal) {
        try {
            foreach (adildata_vtu_local_data_plans($conn, $rawNetwork) as $plan) {
                $dt = strtolower($plan['data_type'] . ' ' . $plan['type_title']);
                $plan['category'] = str_contains($dt, 'sme') ? 'sme' : (str_contains($dt, 'awoof') ? 'awoof' : 'cg');
                $plans[] = $plan;
            }
        } catch (Throwable $localError) {
            $errors[] = $localError->getMessage();
        }
    }

    if (empty($plans)) {
        throw new RuntimeException($errors[0] ?? 'No data plans available for this network.', 503);
    }

    $resolvedSource = !$wantLocal ? 'vtpass' : (!$wantVtpass ? 'local_plans' : 'vtpass+bardetech');
    echo json_encode(['success' => true, 'source' => $resolvedSource, 'plans' => $plans]);
} catch (Throwable $error) {
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
}
