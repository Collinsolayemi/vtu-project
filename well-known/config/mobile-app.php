<?php

require_once __DIR__ . '/database.php';
require_once dirname(__DIR__) . '/lib/adildata/AppBanners.php';

function adildata_mobile_storage(): PDO
{
    static $pdo;
    if ($pdo !== null) {
        return $pdo;
    }
    $db = adildata_database_config();
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => $db['timeout']];
    if ($db['ssl_ca'] !== '') {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $db['ssl_ca'];
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    return $pdo = new PDO('mysql:host=' . $db['host'] . ';port=' . $db['port'] . ';dbname=' . $db['database'] . ';charset=utf8mb4',
        $db['user'], $db['password'], $options);
}

function adildata_banner_url(string $path): string
{
    $profile = adildata_database_config()['profile'];
    $base = $profile === 'local' ? 'http://127.0.0.1:8000' : 'https://api.adildata.com.ng';
    $base = rtrim(adildata_env('APP_URL', $base), '/');
    return $base . $path;
}
