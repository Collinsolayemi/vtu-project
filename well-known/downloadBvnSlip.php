<?php

require_once __DIR__ . '/lib/adildata/IdentityPdfResponse.php';

use Adildata\BvnSlipRenderer;
use Adildata\IdentityPdfResponse;

IdentityPdfResponse::privateHeaders();
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'OPTIONS') exit;
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST, OPTIONS');
    exit;
}

$outputLevel = ob_get_level();
ob_start();
try {
    require_once __DIR__ . '/conn.php';
    require_once __DIR__ . '/transactionToken.php';
    require_once __DIR__ . '/config/identity.php';
    require_once __DIR__ . '/lib/adildata/BvnSlipRenderer.php';
    $input = adildata_data_input();
    if ($method === 'GET') unset($input['token']);
    $verified = verifyUserToken($conn, adildata_data_token($input));
    if (!$verified['success']) throw new RuntimeException('Authentication is required.', 401);
    $id = adildata_data_field($input, ['verification_id']);
    if (!ctype_digit($id) || (int) $id < 1) throw new RuntimeException('A valid verification_id is required.', 400);
    adildata_identity_schema($conn);
    $row = adildata_identity_row($conn, (int) $id, (int) $verified['user']['id']);
    if (!in_array($row['service'], ['bvn_basic', 'bvn_advanced'], true)) throw new RuntimeException('BVN slip not found.', 404);
    if ($row['status'] !== 'success') throw new RuntimeException('The BVN lookup has not completed successfully.', 409);
    $identity = adildata_identity_decrypt($row) + ['issued_at' => $row['created_at']];
    $pdf = BvnSlipRenderer::pdf($identity);
    IdentityPdfResponse::sendDocument($pdf, 'adildata-bvn-' . $identity['variant'] . '-' . (int) $id . '.pdf',
        adildata_data_field($input, ['inline']) === '1', $input, $outputLevel, $identity);
} catch (Throwable $error) {
    IdentityPdfResponse::discardOutput($outputLevel);
    $status = (int) $error->getCode();
    $public = $error instanceof RuntimeException && !$error instanceof PDOException && $status >= 400 && $status <= 599;
    http_response_code($public ? $status : 503);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $public ? $error->getMessage() : 'BVN PDF download is temporarily unavailable.']);
}
