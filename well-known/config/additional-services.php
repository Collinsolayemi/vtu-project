<?php

require_once __DIR__ . '/database.php';
require_once dirname(__DIR__) . '/lib/adildata/ManagedFulfilment.php';
require_once dirname(__DIR__) . '/lib/adildata/BankTransferService.php';
require_once dirname(__DIR__) . '/lib/adildata/StoreCheckoutPayments.php';

function adildata_service_ledger(): \Adildata\ServiceLedger
{
    static $service;
    if ($service !== null) return $service;
    $db = adildata_database_config();
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>$db['timeout']];
    if ($db['ssl_ca'] !== '') {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $db['ssl_ca'];
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    $pdo = new PDO('mysql:host='.$db['host'].';port='.$db['port'].';dbname='.$db['database'].';charset=utf8mb4',
        $db['user'],$db['password'],$options);
    return $service = new \Adildata\ServiceLedger($pdo);
}

function adildata_bank_transfer(): \Adildata\BankTransferService
{
    $db = adildata_database_config();
    $local = $db['profile'] === 'local';
    $ca = adildata_env('CURL_CA_BUNDLE',(string) ini_get('curl.cainfo'));
    return new \Adildata\BankTransferService(adildata_service_ledger(), [
        'local'=>$local,'key'=>adildata_env('FLUTTERWAVE_TRANSFER_KEY',''),
        'url'=>$local ? adildata_env('FLUTTERWAVE_TRANSFER_TEST_URL','https://api.flutterwave.com') : 'https://api.flutterwave.com',
        'ca'=>$ca,
        '9psb'=>[
            'local'=>$local && in_array($db['host'],['127.0.0.1','localhost'],true),
            'mode'=>adildata_env('PAYOUT_9PSB_MODE','disabled'),
            'url'=>adildata_env('PAYOUT_9PSB_URL',''),
            'username'=>adildata_env('PAYOUT_9PSB_USERNAME',''),
            'password'=>adildata_env('PAYOUT_9PSB_PASSWORD',''),
            'clientId'=>adildata_env('PAYOUT_9PSB_CLIENT_ID',''),
            'clientSecret'=>adildata_env('PAYOUT_9PSB_CLIENT_SECRET',''),
            'source'=>adildata_env('PAYOUT_9PSB_SOURCE_ACCOUNT',''),
            'source_name'=>adildata_env('PAYOUT_9PSB_SOURCE_NAME',''),
            'fee'=>adildata_env('PAYOUT_9PSB_FEE_NGN',''),
            'ca'=>$ca,
        ],
    ]);
}

function adildata_store_providers(): \Adildata\StoreProviders
{
    return new \Adildata\StoreProviders([
        'local'=>adildata_database_config()['profile']==='local',
        'test_url'=>adildata_env('STORE_PROVIDER_TEST_URL',''),
        'ca'=>adildata_env('CURL_CA_BUNDLE',(string)ini_get('curl.cainfo')),
        'maps_key'=>adildata_env('STORE_GOOGLE_MAPS_KEY',''),
        'sms_key'=>adildata_env('STORE_TERMII_KEY',''),
        'sms_sender'=>adildata_env('STORE_TERMII_SENDER',''),
        'termii_host'=>adildata_env('STORE_TERMII_HOST','https://api.termii.com'),
        'payment_key'=>adildata_env('FLUTTERWAVE_CHECKOUT_KEY',''),
        'payment_redirect'=>adildata_env('FLUTTERWAVE_CHECKOUT_REDIRECT_URL',''),
        'bank_account_name'=>adildata_env('FLUTTERWAVE_CHECKOUT_ACCOUNT_NAME',''),
        'webhook_secret'=>adildata_env('FLUTTERWAVE_CHECKOUT_WEBHOOK_SECRET',''),
    ]);
}

function adildata_store_payments(): \Adildata\StoreCheckoutPayments
{
    $db=adildata_service_ledger();
    $provider=adildata_store_providers();
    return new \Adildata\StoreCheckoutPayments($db,$provider,new \Adildata\ManagedFulfilment($db,$provider));
}

function adildata_store_sms(int $actor,array $input,\Adildata\ServiceLedger $db,\Adildata\StoreProviders $provider,\Adildata\ManagedFulfilment $orders): array
{
    $db->admin($actor);
    if (!$provider->smsEnabled()) throw new RuntimeException('Recipient SMS is not configured.',503);
    $reference=\Adildata\ServiceLedger::text($input['reference'] ?? null,'order reference',64);
    $order=$orders->listing('store',null,$actor,['reference'=>$reference])['order'];
    if ($order['status']!=='dispatched'||!($order['details']['notify_recipient'] ?? false)) {
        throw new RuntimeException('Recipient SMS requires an opted-in gift order that has been dispatched.',409);
    }
    $db->query("CREATE TABLE IF NOT EXISTS store_recipient_sms (
        reference VARCHAR(64) CHARACTER SET ascii PRIMARY KEY,status VARCHAR(20) NOT NULL,provider_id VARCHAR(150) NULL,
        sent_by INT NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $claim=$db->query("INSERT IGNORE INTO store_recipient_sms(reference,status,sent_by) VALUES(?,'sending',?)",[$reference,$actor]);
    if ($claim->rowCount()===1) {
        $receipt=$provider->sms($order['details']['delivery']['phone'],'ADILDATA: your gift delivery is on its way. Please be available to receive it.');
        $db->query('UPDATE store_recipient_sms SET status=?,provider_id=? WHERE reference=?',[$receipt?'accepted':'unknown',$receipt,$reference]);
    }
    return $db->query('SELECT reference,status,created_at FROM store_recipient_sms WHERE reference=?',[$reference])->fetch(PDO::FETCH_ASSOC);
}
