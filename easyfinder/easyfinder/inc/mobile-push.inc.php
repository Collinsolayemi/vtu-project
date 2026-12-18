<?php

require_once dirname(__DIR__) . '/lib/adildata/MobilePush.php';

function adildata_web_mobile_push(): \Adildata\MobilePush
{
    static $push;
    if ($push !== null) {
        return $push;
    }
    $serviceAccount = '';
    foreach ([
        getenv('FCM_SERVICE_ACCOUNT_PATH') ?: '',
        dirname(__DIR__) . '/firebase_service_account.json',
        dirname(__DIR__, 2) . '/firebase_service_account.json',
        dirname(__DIR__, 3) . '/firebase_service_account.json',
        '/home/adilahlx/firebase_service_account.json',
        '/home/eduowrav/firebase_service_account.json',
    ] as $candidate) {
        if (is_string($candidate) && $candidate !== '' && is_readable($candidate)) {
            $serviceAccount = $candidate;
            break;
        }
    }
    if ($serviceAccount === '') {
        $serviceAccount = getenv('FCM_SERVICE_ACCOUNT_PATH') ?: '/home/adilahlx/firebase_service_account.json';
    }
    return $push = new \Adildata\MobilePush(\EduTech\DB\Conn::instance(), new \Adildata\MobilePushTransport([
        'local' => getenv('ADILDATA_WEB_DB_PROFILE') === 'local',
        'expo_send' => getenv('EXPO_PUSH_TEST_URL') ?: '',
        'expo_receipts' => getenv('EXPO_RECEIPTS_TEST_URL') ?: '',
        'expo_access' => getenv('EXPO_ACCESS_TOKEN') ?: '',
        'fcm_send' => getenv('FCM_PUSH_TEST_URL') ?: '',
        'fcm_oauth' => getenv('FCM_OAUTH_TEST_URL') ?: '',
        'firebase_service_account' => $serviceAccount,
        'firebase_project' => getenv('FCM_PROJECT_ID') ?: '',
        'ca_file' => getenv('CURL_CA_BUNDLE') ?: (string) ini_get('curl.cainfo'),
    ]));
}
