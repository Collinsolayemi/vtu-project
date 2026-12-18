<?php
require_once __DIR__.'/database.php';
require_once dirname(__DIR__).'/lib/adildata/ElectricityPurchase.php';
function adildata_electricity(): \Adildata\ElectricityPurchase{
    static $service=null;if($service!==null)return $service;$s=adildata_database_config();
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>$s['timeout']];
    if($s['ssl_ca']!==''){$options[PDO::MYSQL_ATTR_SSL_CA]=$s['ssl_ca'];$options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=true;}
    $db=new PDO('mysql:host='.$s['host'].';port='.$s['port'].';dbname='.$s['database'].';charset=utf8mb4',$s['user'],$s['password'],$options);
    return $service=new \Adildata\ElectricityPurchase($db,['profile'=>$s['profile'],'timeout'=>adildata_env('ELECTRICITY_HTTP_TIMEOUT','30'),'requery_interval'=>adildata_env('ELECTRICITY_REQUERY_INTERVAL','15'),'ca_file'=>adildata_env('CURL_CA_BUNDLE',(string)ini_get('curl.cainfo'))]);
}
