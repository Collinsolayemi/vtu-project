<?php
require_once __DIR__.'/../../lib/adildata/IdentityPdfResponse.php';
\Adildata\IdentityPdfResponse::privateHeaders();
$level=ob_get_level();ob_start();
try{
    require_once __DIR__.'/../../inc/user_session.inc.php';
    if (empty($Auth->email)) {
        \Adildata\IdentityPdfResponse::discardOutput($level);
        if (http_response_code() < 300) http_response_code(401);
        exit;
    }
    session_write_close();
    $id=$_GET['id']??'';
    if(!is_string($id)||!ctype_digit($id)||(int)$id<1)throw new RuntimeException('A valid NIN slip ID is required.',400);
    $data=adildata_web_slip((int)$id,$Auth->email);
    if ($data['slip_type'] === 'virtual') {
        if (($_GET['original'] ?? '') === '1') throw new RuntimeException('This slip has no provider PDF.', 409);
        require_once __DIR__ . '/../../lib/adildata/VirtualNinSlipRenderer.php';
        $pdf = \Adildata\VirtualNinSlipRenderer::pdf($data, __DIR__ . '/../images/verification');
    } else {
        $pdf = \Adildata\NinSlipRenderer::pdf($data, ($_GET['original'] ?? '') === '1');
    }
    \Adildata\IdentityPdfResponse::sendDocument($pdf,'adildata-'.$data['slip_type'].'-nin-slip-'.(int)$id.'.pdf',($_GET['inline']??'')==='1',$_GET,$level,$data);
}catch(Throwable $e){\Adildata\IdentityPdfResponse::discardOutput($level);$code=(int)$e->getCode();$public=$e instanceof RuntimeException&&!($e instanceof PDOException)&&$code>=400&&$code<=599;http_response_code($public?$code:503);header('Content-Type: text/plain; charset=UTF-8');echo $public?$e->getMessage():'PDF generation is temporarily unavailable.';}
