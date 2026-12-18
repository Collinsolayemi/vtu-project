<?php

use Adildata\ServiceLedger;
use Adildata\VtpassClient;

require_once dirname(__DIR__) . '/lib/adildata/VtpassClient.php';

function adildata_web_vtpass(): VtpassClient
{
    static $client;
    if ($client === null) {
        $query = \EduTech\DB\Conn::instance()->query(VtpassClient::SETTINGS_QUERY);
        if (!$query) {
            throw new RuntimeException('VTPass settings could not be loaded.', 503);
        }
        $settings = $query->fetch(PDO::FETCH_ASSOC) ?: [
            'api_url' => defined('VTPASS_LINK') ? VTPASS_LINK : 'https://vtpass.com',
            'api_key' => defined('VTPASS_API_KEY') ? VTPASS_API_KEY : '',
            'secret' => defined('VTPASS_SECRET_KEY') ? VTPASS_SECRET_KEY : '',
        ];
        $client = new VtpassClient($settings, [
            'local' => getenv('ADILDATA_WEB_DB_PROFILE') === 'local',
            'ca_file' => getenv('CURL_CA_BUNDLE') ?: (string) ini_get('curl.cainfo'),
        ]);
    }
    return $client;
}

function adildata_web_vtpass_priced_catalog(string $service): array
{
    require_once dirname(__DIR__) . '/lib/adildata/ServiceLedger.php';
    $catalog = adildata_web_vtpass()->catalog($service)['content'];
    $fee = trim((string) ($catalog['convinience_fee'] ?? $catalog['convenience_fee'] ?? '0'));
    $plans = [];
    foreach ($catalog['variations'] as $row) {
        $id = $row['variation_code'] ?? '';
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id)) {
            continue;
        }
        $minimum = in_array($service, VtpassClient::ELECTRICITY_SERVICES, true) ? 0 : 1;
        try {
            $principal = ServiceLedger::amount($row['variation_amount'] ?? null, $minimum);
        } catch (RuntimeException $error) {
            continue;
        }
        if (preg_match('/^([0-9]+(?:\.[0-9]{1,2})?)\s*%$/D', $fee, $parts)) {
            $extra = intdiv($principal * ServiceLedger::amount($parts[1], 0, 10000) + 9999, 10000);
        } else {
            $extra = ServiceLedger::amount(trim(preg_replace('/^(?:NGN|N|₦)\s*/iu', '', $fee)), 0);
        }
        $plans[$id] = ['id' => $id, 'name' => (string) ($row['name'] ?? $id),
            'amount' => ServiceLedger::money($principal + $extra), 'principal' => ServiceLedger::money($principal)];
    }
    return $plans;
}
