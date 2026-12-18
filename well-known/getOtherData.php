<?php
require_once __DIR__ . '/config/data-purchase.php';
adildata_data_headers();

include_once 'conn.php';
require_once 'transactionToken.php';

$data = adildata_data_input();

$token = adildata_data_token($data);
$planTypeId = (int) ($data['plan_id'] ?? 0);

if (empty($token) || $planTypeId < 1) {
    echo json_encode([
        "success" => false,
        "message" => "Token and valid plan_id are required"
    ]);
    exit;
}

$verify = verifyUserToken($conn, $token);
if (!$verify['success']) {
    echo json_encode($verify);
    exit;
}

$plans = [];
$query = mysqli_query($conn, "
    SELECT
        p.id,
        p.api_id,
        p.plan_id,
        p.plan,
        p.validity,
        p.price,
        p.reseller,
        p.topuser
    FROM plans p
    INNER JOIN api_settings a
        ON p.api_id = a.id
    WHERE p.plan_type_id = $planTypeId
    AND LOWER(TRIM(a.api_name)) = 'bardetech'
    ORDER BY p.price ASC
");

if ($query && mysqli_num_rows($query) > 0) {
    while ($row = mysqli_fetch_assoc($query)) {
        $plans[] = [
            "id" => $row['id'],
            "plan_id" => $row['plan_id'],
            "api_id" => $row['api_id'],
            "name" => $row['plan'] . " (" . $row['validity'] . ")",
            "validity" => $row['validity'],
            "amount" => (float) $row['price']
        ];
    }
}

if (empty($plans)) {
    echo json_encode([
        "success" => false,
        "message" => "No plans found"
    ]);
    exit;
}

echo json_encode([
    "success" => true,
    "plans" => $plans
]);
