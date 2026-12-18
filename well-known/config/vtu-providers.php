<?php

require_once __DIR__ . '/vtpass.php';

function adildata_vtu_network_id(string $network): int
{
    $key = preg_replace('/-(?:data|airtime)$/', '', strtolower(trim($network)));
    $map = [
        '1' => 1, 'mtn' => 1,
        '2' => 2, 'glo' => 2,
        '3' => 3, 'etisalat' => 3, '9mobile' => 3,
        '4' => 4, 'airtel' => 4,
    ];
    if (!isset($map[$key])) {
        throw new RuntimeException('Select a supported network (mtn, glo, airtel, 9mobile).', 400);
    }
    return $map[$key];
}

function adildata_vtu_active_provider(mysqli $connection, bool $allowVtpass = true): ?array
{
    $sql = "SELECT * FROM api_settings WHERE is_active = 1 "
        . ($allowVtpass ? '' : "AND LOWER(TRIM(api_name)) <> 'vtpass' ")
        . "ORDER BY FIELD(LOWER(TRIM(api_name)), 'vtpass', 'bardetech', 'datastation', 'husmodata', 'alafindata'), id ASC LIMIT 1";
    $result = $connection->query($sql);
    if ($result && ($row = $result->fetch_assoc())) {
        $result->free();
        return $row;
    }
    if ($result) {
        $result->free();
    }

    if (!$allowVtpass) {
        $fallback = $connection->query(
            "SELECT * FROM api_settings WHERE LOWER(TRIM(api_name)) IN ('bardetech','datastation','husmodata','alafindata') "
            . "AND api_key IS NOT NULL AND api_key <> '' "
            . "ORDER BY is_active DESC, FIELD(LOWER(TRIM(api_name)), 'bardetech', 'datastation', 'husmodata', 'alafindata'), id ASC LIMIT 1"
        );
        if ($fallback && ($row = $fallback->fetch_assoc())) {
            $fallback->free();
            return $row;
        }
    }
    return null;
}

function adildata_vtu_is_vtpass(?array $provider): bool
{
    return $provider !== null && strtolower(trim((string) ($provider['api_name'] ?? ''))) === 'vtpass';
}

/*
 * Provider routing (fixed per service, NOT driven by the global is_active flag):
 *   - VTpass    => Airtime, Data bundles (VTpass variations), Electricity, Cable TV / bills, Exam pins
 *   - Bardetech => SME, Corporate Gifting (CG), Awoof and all other local plan_types data
 */
function adildata_vtu_vtpass_provider(mysqli $connection): array
{
    $settings = adildata_vtpass_settings($connection);
    if (!$settings || trim((string) ($settings['api_key'] ?? '')) === '' || trim((string) ($settings['secret'] ?? '')) === '') {
        throw new RuntimeException('VTpass is not configured. Add the VTpass API key and secret key in API settings.', 503);
    }
    return $settings;
}

function adildata_vtu_endpoint(string $dataUrl, string $segment): string
{
    $segment = trim($segment, '/');
    if (preg_match('~/api/data/?$~i', $dataUrl)) {
        return preg_replace('~/api/data/?$~i', '/api/' . $segment . '/', $dataUrl);
    }
    return rtrim($dataUrl, '/') . '/api/' . $segment . '/';
}

function adildata_vtu_http(string $url, string $apiKey, ?array $payload = null, int $timeout = 30): array
{
    $headers = [
        'Accept: application/json',
        'Authorization: Token ' . trim($apiKey),
    ];
    $handle = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => ($payload === null),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($handle, $options);
    $raw = curl_exec($handle);
    $error = curl_error($handle);
    $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'response' => is_array($decoded) ? $decoded : null,
        'raw' => is_string($raw) ? $raw : '',
        'error' => $error,
        'http_code' => $httpCode,
    ];
}

function adildata_vtu_is_success(?array $response, int $httpCode): bool
{
    if ($httpCode < 200 || $httpCode >= 300 || !$response) {
        return false;
    }
    foreach (['Status', 'status'] as $key) {
        if (isset($response[$key]) && is_scalar($response[$key])) {
            $val = strtolower(trim((string) $response[$key]));
            if (in_array($val, ['successful', 'success', 'delivered', 'completed'], true)) {
                return true;
            }
            if (in_array($val, ['failed', 'failure', 'error'], true)) {
                return false;
            }
        }
    }
    if (isset($response['code']) && (string) $response['code'] === '000') {
        return true;
    }
    return false;
}

function adildata_vtu_local_data_plans(mysqli $connection, string $network): array
{
    $networkId = adildata_vtu_network_id($network);
    $stmt = $connection->prepare(
        "SELECT p.id, p.plan_id, p.api_id, p.plan, p.validity, p.price, t.data_type, t.title AS type_title, a.api_name "
        . "FROM plans p "
        . "INNER JOIN plan_types t ON t.id = p.plan_type_id "
        . "INNER JOIN api_settings a ON a.id = p.api_id "
        . "WHERE t.network_id = ? AND t.status = 1 AND LOWER(TRIM(a.api_name)) = 'bardetech' "
        . "ORDER BY p.price ASC, p.id ASC"
    );
    if (!$stmt || !$stmt->bind_param('i', $networkId) || !$stmt->execute()) {
        throw new RuntimeException('Could not load local data plans.', 503);
    }
    $res = $stmt->get_result();
    $plans = [];
    while ($row = $res->fetch_assoc()) {
        $plans[] = [
            'id' => (int) $row['id'],
            'plan_id' => (string) $row['id'],
            'provider_plan_id' => (string) $row['plan_id'],
            'api_id' => (int) $row['api_id'],
            'provider' => (string) $row['api_name'],
            'data_type' => (string) $row['data_type'],
            'type_title' => (string) $row['type_title'],
            'name' => trim($row['plan'] . ' (' . $row['validity'] . ')'),
            'validity' => (string) $row['validity'],
            'amount' => (float) $row['price'],
        ];
    }
    $stmt->close();
    return $plans;
}

function adildata_vtu_cable_id(string $service): int
{
    $map = ['gotv' => 1, 'dstv' => 2, 'startimes' => 3];
    $key = strtolower(trim($service));
    if (!isset($map[$key])) {
        throw new RuntimeException('Select a supported TV serviceID (dstv, gotv, startimes).', 400);
    }
    return $map[$key];
}

function adildata_vtu_disco_id(string $service): int
{
    $map = [
        'ikeja-electric' => 1,
        'eko-electric' => 2,
        'abuja-electric' => 3,
        'kano-electric' => 4,
        'enugu-electric' => 5,
        'portharcourt-electric' => 6,
        'ibadan-electric' => 7,
        'kaduna-electric' => 8,
        'jos-electric' => 9,
        'benin-electric' => 10,
        'yola-electric' => 11,
        'aba-electric' => 12,
    ];
    $key = strtolower(trim($service));
    if (!isset($map[$key])) {
        throw new RuntimeException('Select a supported electricity distribution company.', 400);
    }
    return $map[$key];
}
