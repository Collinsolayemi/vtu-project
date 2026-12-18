<?php
foreach(['ReferralManager','NinSlipData','NinSlipRenderer','QrImage','WebNinService','AdminWalletManager','Leaderboard'] as $service)if(!class_exists('Adildata\\'.$service,false))require_once dirname(__DIR__).'/lib/adildata/'.$service.'.php';
function adildata_web_leaderboard_prizes(): \Adildata\LeaderboardPrizes {
    static $manager=null;
    if($manager===null)$manager=new \Adildata\LeaderboardPrizes(\EduTech\DB\Conn::instance());
    return $manager;
}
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
    adildata_web_nin()->prepare();
    $db=\EduTech\DB\Conn::instance();
    $s=$db->prepare('SELECT * FROM nin_details WHERE id=? AND user_email=? AND EXISTS (SELECT 1 FROM users_tbl WHERE email=? AND status=1) LIMIT 1');
    $s->execute([$id,$email,$email]);$row=$s->fetch(\PDO::FETCH_ASSOC);
    if(!$row)throw new \RuntimeException('NIN slip not found.',404);
    $row['slip_type']=$row['type']==='Virtual NIN Slip'?'virtual':\Adildata\NinSlipData::typeFromLabel($row['type']);
    if($row['slip_type']===''||($type!==null&&$row['slip_type']!==$type))throw new \RuntimeException('NIN slip not found.',404);
    if ($row['slip_type'] === 'virtual') return $row;
    $document=$db->prepare("SELECT provider_pdf FROM web_nin_requests WHERE nin_details_id=? AND user_id=(SELECT id FROM users_tbl WHERE email=? LIMIT 1) AND status='success' ORDER BY id DESC LIMIT 1");
    $document->execute([$id,$email]);$row['nin_id']=$document->fetchColumn()?:null;
    if(in_array($row['slip_type'],['improved','premium'],true)&&(empty($row['qrcode'])||!str_starts_with($row['qrcode'],'data:image/png;base64,'))){
        $payload=array_intersect_key($row,array_flip(['nin','first_name','middle_name','last_name','date_of_birth','gender','tracking_id','residence_adressline','residence_lga','residence_state']));
        $row['qrcode']=\Adildata\QrImage::png(json_encode($payload,JSON_THROW_ON_ERROR));
    }
    return $row;
}
