<?php

function adildata_web_bvn_api_root(): string
{
    $configured = getenv('ADILDATA_IDENTITY_API_ROOT') ?: dirname(__DIR__, 3) . '/backend';
    $root = realpath($configured);
    if (!$root || !is_readable($root . '/config/identity.php') || !is_readable($root . '/lib/adildata/BvnSlipRenderer.php')) {
        throw new RuntimeException('BVN slips are temporarily unavailable. Please contact support.', 503);
    }
    return $root;
}

function adildata_web_bvn_context(object $account): array
{
    require_once adildata_web_bvn_api_root() . '/config/identity.php';
    $connection = adildata_db_connect();
    $query = adildata_identity_sql($connection, 'SELECT id,email,phone,pin FROM users_tbl WHERE id=? AND email=? AND status=1 LIMIT 1',
        'is', [(int) $account->id, (string) $account->email]);
    $user = $query->get_result()->fetch_assoc();
    $query->close();
    if (!$user) throw new RuntimeException('Your ADILDATA account could not be verified for this request.', 403);
    return [$connection, $user];
}

function adildata_web_bvn_lookup(object $account, array $input, string $variant): array
{
    [$connection, $user] = adildata_web_bvn_context($account);
    $input['variant'] = $variant;
    $result = adildata_identity_lookup($connection, $user, $input, 'bvn');
    return [
        'success' => $result['success'], 'pending' => $result['pending'], 'message' => $result['message'],
        'pdf_url' => $result['success'] ? 'slip/bvn_pdf.php?verification_id=' . $result['verification_id'] : null,
        'preview_url' => $result['success'] ? 'slip/bvn_pdf.php?verification_id=' . $result['verification_id'] . '&format=png' : null,
    ];
}

function adildata_web_bvn_history(object $account): array
{
    [$connection, $user] = adildata_web_bvn_context($account);
    adildata_identity_schema($connection);
    $query = adildata_identity_sql($connection, "SELECT id,service,amount,created_at FROM identity_verifications
        WHERE user_id=? AND service IN ('bvn_basic','bvn_advanced') AND status='success' ORDER BY id DESC LIMIT 100", 'i', [$user['id']]);
    $rows = $query->get_result()->fetch_all(MYSQLI_ASSOC);
    $query->close();
    return $rows;
}
