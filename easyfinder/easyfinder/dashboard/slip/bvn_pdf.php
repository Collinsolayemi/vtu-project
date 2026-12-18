<?php

require_once __DIR__ . '/../../lib/adildata/IdentityPdfResponse.php';
use Adildata\IdentityPdfResponse;

IdentityPdfResponse::privateHeaders();
$level = ob_get_level();
ob_start();
try {
    require_once __DIR__ . '/../../inc/user_session.inc.php';
    if (empty($Auth->email)) {
        IdentityPdfResponse::discardOutput($level);
        if (http_response_code() < 300) http_response_code(401);
        exit;
    }
    session_write_close();
    require_once __DIR__ . '/../../inc/bvn-slips.inc.php';
    require_once adildata_web_bvn_api_root() . '/lib/adildata/BvnSlipRenderer.php';

    $legacy = !isset($_GET['verification_id']);
    $id = $_GET[$legacy ? 'id' : 'verification_id'] ?? '';
    if (!is_string($id) || !ctype_digit($id) || (int) $id < 1) throw new RuntimeException('A valid BVN slip ID is required.', 400);
    if ($legacy) {
        $row = $VerificationController->Get_All_Verifications_By_Type(userEmail: $Auth->email, id: $id)[0] ?? null;
        $variant = ['Basic BVN Slip' => 'basic', 'Advanced BVN Slip' => 'advanced'][$row->type ?? ''] ?? null;
        if (!$variant || (int) ($Auth->status ?? 0) !== 1) throw new RuntimeException('BVN slip not found.', 404);
        $identity = (array) $row;
        $identity['bvn'] = $row->search_query;
        $identity['variant'] = $variant;
        $identity['email'] = $row->owner_email ?? '';
        $identity['address'] = $row->residential_address ?? '';
    } else {
        [$connection, $user] = adildata_web_bvn_context($Auth);
        adildata_identity_schema($connection);
        $row = adildata_identity_row($connection, (int) $id, (int) $user['id']);
        if (!in_array($row['service'], ['bvn_basic','bvn_advanced'], true)) throw new RuntimeException('BVN slip not found.', 404);
        if ($row['status'] !== 'success') throw new RuntimeException('The BVN lookup has not completed successfully.', 409);
        $identity = adildata_identity_decrypt($row) + ['issued_at' => $row['created_at']];
    }

    if (!empty($showSlipImage)) {
        $title = $identity['variant'] === 'advanced' ? 'BVN Advanced Slip (Premium)' : 'BVN Basic Slip';
        $download = 'bvn_pdf.php?' . ($legacy ? 'id=' : 'verification_id=') . (int) $id;
        $back = '../bvn_validation.php';
        IdentityPdfResponse::discardOutput($level);
        header('Content-Type: text/html; charset=UTF-8');
        require __DIR__ . '/slip-image-view.inc.php';
        return;
    }
    $pdf = \Adildata\BvnSlipRenderer::pdf($identity);
    IdentityPdfResponse::sendDocument($pdf, 'adildata-bvn-' . $identity['variant'] . '-' . (int) $id . '.pdf',
        ($_GET['inline'] ?? '') === '1', $_GET, $level, $identity);
} catch (Throwable $error) {
    IdentityPdfResponse::discardOutput($level);
    $code = (int) $error->getCode();
    $public = $error instanceof RuntimeException && !$error instanceof PDOException && $code >= 400 && $code <= 599;
    http_response_code($public ? $code : 503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $public ? $error->getMessage() : 'BVN PDF download is temporarily unavailable.';
}
