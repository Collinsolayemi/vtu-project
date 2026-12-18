<?php
require_once __DIR__ . '/database.php';
if (!class_exists(\Adildata\ReferralManager::class, false)) {
    require_once dirname(__DIR__) . '/lib/adildata/ReferralManager.php';
}
function adildata_referrals(): \Adildata\ReferralManager {
    static $manager = null;
    if ($manager === null) {
        $s = adildata_database_config();
        $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
        if($s['ssl_ca']!==''){$options[PDO::MYSQL_ATTR_SSL_CA]=$s['ssl_ca'];$options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=true;}
        $db = new PDO('mysql:host='.$s['host'].';port='.$s['port'].';dbname='.$s['database'].';charset=utf8mb4',$s['user'],$s['password'],$options);
        $manager = new \Adildata\ReferralManager($db);
    }
    return $manager;
}
function adildata_referral_complete(int $purchaseId): void {
    try { adildata_referrals()->processPurchase($purchaseId); }
    catch (Throwable $error) { error_log('Referral commission queued for retry for purchase '.$purchaseId); }
}
function adildata_referral_prepare(): void {
    try { adildata_referrals()->prepare(); }
    catch (PDOException $error) { throw new RuntimeException('Referral storage is temporarily unavailable.',503); }
}
