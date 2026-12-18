<?php

require_once __DIR__ . '/database.php';
require_once dirname(__DIR__) . '/lib/adildata/ExamTokenPurchase.php';

function adildata_exam_tokens(): \Adildata\ExamTokenPurchase
{
    static $service;
    if ($service !== null) {
        return $service;
    }
    $db = adildata_database_config();
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => $db['timeout']];
    if ($db['ssl_ca'] !== '') {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $db['ssl_ca'];
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    $pdo = new PDO('mysql:host=' . $db['host'] . ';port=' . $db['port'] . ';dbname=' . $db['database'] . ';charset=utf8mb4', $db['user'], $db['password'], $options);
    return $service = new \Adildata\ExamTokenPurchase($pdo, [
        'local' => $db['profile'] === 'local',
        'timeout' => max(1, min(60, (int) adildata_env('EXAM_HTTP_TIMEOUT', '20'))),
        'ca_file' => adildata_env('CURL_CA_BUNDLE', (string) ini_get('curl.cainfo')),
        'allow_fingerprint' => true,
    ]);
}
