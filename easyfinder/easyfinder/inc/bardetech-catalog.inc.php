<?php

function adildata_bardetech_catalog(string $apiUrl, string $apiKey): ?array
{
    $userUrl = preg_match('~/api/data/?$~i', trim($apiUrl))
        ? preg_replace('~/api/data/?$~i', '/api/user/', trim($apiUrl))
        : rtrim(trim($apiUrl), '/') . '/api/user/';

    $cacheFile = sys_get_temp_dir() . '/bardetech_catalog_' . substr(hash('sha256', $userUrl . '|' . trim($apiKey)), 0, 16) . '.json';
    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 300) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['Dataplans'])) {
            return $cached;
        }
    }

    $ch = curl_init($userUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Authorization: Token ' . trim($apiKey),
        ],
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if ($code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['Dataplans'])) {
        @file_put_contents($cacheFile, $raw, LOCK_EX);
        return $decoded;
    }
    return null;
}

function adildata_bardetech_direct_data_plans(string $apiUrl, string $apiKey, int $networkId): array
{
    $catalog = adildata_bardetech_catalog($apiUrl, $apiKey);
    if (!$catalog) {
        return [];
    }
    $keyMap = [1 => 'MTN_PLAN', 2 => 'GLO_PLAN', 3 => '9MOBILE_PLAN', 4 => 'AIRTEL_PLAN'];
    $netKey = $keyMap[$networkId] ?? '';
    if ($netKey === '' || empty($catalog['Dataplans'][$netKey])) {
        return [];
    }

    $plans = [];
    foreach ($catalog['Dataplans'][$netKey] as $groupOrItem) {
        $items = isset($groupOrItem[0]) && is_array($groupOrItem[0]) ? $groupOrItem : [$groupOrItem];
        foreach ($items as $p) {
            if (!is_array($p) || empty($p['dataplan_id'])) {
                continue;
            }
            $pt = strtoupper(trim((string) ($p['plan_type'] ?? '')));
            if ($pt !== 'GIFTING') {
                continue;
            }
            $price = (float) ($p['plan_amount'] ?? 0);
            if ($price <= 0) {
                continue;
            }
            $planName = trim((string) ($p['plan'] ?? ''));
            $validity = trim((string) ($p['month_validate'] ?? ''));
            $plans[] = [
                'id' => (string) $p['dataplan_id'],
                'name' => $planName . ($validity !== '' ? " ($validity)" : '') . ' - N' . number_format($price, 0),
                'amount' => $price,
            ];
        }
    }

    usort($plans, static fn(array $a, array $b): int => $a['amount'] <=> $b['amount']);
    return $plans;
}

function adildata_bardetech_cable_plans(string $apiUrl, string $apiKey, string $service): array
{
    $catalog = adildata_bardetech_catalog($apiUrl, $apiKey);
    if (!$catalog) {
        return [];
    }
    $map = ['gotv' => 'GOTVPLAN', 'dstv' => 'DSTVPLAN', 'startimes' => 'STARTIMEPLAN'];
    $key = $map[strtolower(trim($service))] ?? '';
    if ($key === '' || empty($catalog['Cableplan'][$key])) {
        return [];
    }

    $plans = [];
    foreach ($catalog['Cableplan'][$key] as $c) {
        if (!is_array($c) || empty($c['cableplan_id'])) {
            continue;
        }
        $code = (string) $c['cableplan_id'];
        $price = (float) ($c['plan_amount'] ?? 0);
        if ($price <= 0) {
            continue;
        }
        $formatted = number_format($price, 2, '.', '');
        $plans[$code] = [
            'code' => $code,
            'name' => trim((string) ($c['package'] ?? '')) . ' - N' . number_format($price, 0),
            'amount' => $formatted,
            'principal' => $formatted,
            'fixed_price' => true,
        ];
    }
    return $plans;
}
