<?php

require_once dirname(__DIR__) . '/lib/adildata/ExamTokenPurchase.php';

function adildata_web_exam_tokens(): \Adildata\ExamTokenPurchase
{
    static $service;
    return $service ??= new \Adildata\ExamTokenPurchase(\EduTech\DB\Conn::instance(), [
        'local' => getenv('ADILDATA_WEB_DB_PROFILE') === 'local',
        'timeout' => max(1, min(60, (int) (getenv('EXAM_HTTP_TIMEOUT') ?: 20))),
        'ca_file' => getenv('CURL_CA_BUNDLE') ?: (string) ini_get('curl.cainfo'),
    ]);
}
