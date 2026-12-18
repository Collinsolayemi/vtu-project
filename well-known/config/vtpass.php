<?php

require_once __DIR__ . '/database.php';
require_once dirname(__DIR__) . '/lib/adildata/VtpassClient.php';

function adildata_vtpass_settings(mysqli $connection): array
{
    $result = $connection->query(\Adildata\VtpassClient::SETTINGS_QUERY);
    if (!$result) {
        throw new RuntimeException('VTPass settings could not be loaded.', 503);
    }
    $settings = $result->fetch_assoc() ?? [];
    $result->free();
    return $settings;
}

function adildata_vtpass_client(array $settings): \Adildata\VtpassClient
{
    $local = adildata_env('DB_PROFILE', 'cpanel') === 'local';
    $ca = adildata_env('CURL_CA_BUNDLE', (string) ini_get('curl.cainfo'));
    $localCa = dirname(__DIR__) . '/.local/data-ca.pem';
    if ($ca === '' && $local && is_file($localCa)) {
        $ca = $localCa;
    }
    return new \Adildata\VtpassClient($settings, ['local' => $local, 'ca_file' => $ca]);
}
