<?php
require_once __DIR__.'/../../inc/user_session.inc.php';
if (empty($Auth->email)) {
    if (http_response_code() < 300) http_response_code(401);
    exit;
}
header('Content-Type: text/html; charset=UTF-8');header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
try{
    $id=$_GET['id']??'';
    if(!is_string($id)||!ctype_digit($id)||(int)$id<1)throw new RuntimeException('A valid NIN slip ID is required.',400);
    $data=adildata_web_slip((int)$id,$Auth->email,$slipType);
    $title=ucfirst($slipType).' NIN Slip';
    $provider='';
    if (!empty($data['nin_id'])) {
        try {
            \Adildata\DojahNinDocument::bytes($data['nin_id']);
            $provider='<a href="nin_pdf.php?id='.(int)$id.'&amp;original=1">Provider original</a>';
        } catch (RuntimeException $error) {
            if ($error->getCode()!==422) throw $error;
        }
    }
    $download='nin_pdf.php?id='.(int)$id;
    $allowPages = $slipType === 'regular' && $provider !== '';
    $back = '../nin_search_verification.php';
    require __DIR__.'/slip-image-view.inc.php';
}catch(Throwable $e){http_response_code($e instanceof RuntimeException && $e->getCode()>=400 && $e->getCode()<=599?$e->getCode():503);echo htmlspecialchars($e instanceof RuntimeException?$e->getMessage():'NIN slip is temporarily unavailable.',ENT_QUOTES,'UTF-8');}
