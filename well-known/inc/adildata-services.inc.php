<?php
foreach(['ReferralManager','NinSlipData','NinSlipRenderer','QrImage','WebNinService','AdminWalletManager'] as $service)if(!class_exists('Adildata\\'.$service,false))require_once dirname(__DIR__).'/lib/adildata/'.$service.'.php';
function adildata_web_wallet_admin(): \Adildata\AdminWalletManager {
    static $manager=null;
    if($manager===null)$manager=new \Adildata\AdminWalletManager(\EduTech\DB\Conn::instance());
    return $manager;
}
function adildata_web_referrals(): \Adildata\ReferralManager {
    static $manager=null;
    if($manager===null)$manager=new \Adildata\ReferralManager(\EduTech\DB\Conn::instance());
    return $manager;
}
function adildata_web_nin(): \Adildata\WebNinService {
    static $service=null;
    if($service===null)$service=new \Adildata\WebNinService(\EduTech\DB\Conn::instance(),[\Adildata\QrImage::class,'png']);
    return $service;
}
function adildata_web_slip(int $id,string $email,?string $type=null): array {
    $db=\EduTech\DB\Conn::instance();
    $s=$db->prepare('SELECT n.* FROM nin_details n JOIN users_tbl u ON u.email=n.user_email WHERE n.id=? AND n.user_email=? AND u.status=1 LIMIT 1');$s->execute([$id,$email]);$row=$s->fetch(\PDO::FETCH_ASSOC);
    if(!$row||($type!==null&&$row['type']!==ucfirst($type).' NIN Slip'))throw new \RuntimeException('NIN slip not found.',404);
    $row['slip_type']=['Regular NIN Slip'=>'regular','Improved NIN Slip'=>'improved','Premium NIN Slip'=>'premium'][$row['type']]??'';
    if($row['slip_type']==='')throw new \RuntimeException('NIN slip not found.',404);
    if(empty($row['qrcode'])||!str_starts_with($row['qrcode'],'data:image/png;base64,')){
        $payload=array_intersect_key($row,array_flip(['nin','first_name','middle_name','last_name','date_of_birth','gender','tracking_id','residence_adressline','residence_lga','residence_state']));
        $row['qrcode']=\Adildata\QrImage::png(json_encode($payload,JSON_THROW_ON_ERROR));
    }
    return $row;
}
