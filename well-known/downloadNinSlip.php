<?php
require_once __DIR__.'/lib/adildata/IdentityPdfResponse.php';
\Adildata\IdentityPdfResponse::privateHeaders();
header('Access-Control-Allow-Origin: *');header('Access-Control-Allow-Methods: GET, POST, OPTIONS');header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');
if(($_SERVER['REQUEST_METHOD']??'')==='OPTIONS'){http_response_code(200);exit;}
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','POST'],true)){http_response_code(405);exit;}
$outputLevel=ob_get_level();ob_start();
try{
    require_once __DIR__.'/conn.php';require_once __DIR__.'/transactionToken.php';require_once __DIR__.'/config/identity.php';require_once __DIR__.'/lib/adildata/NinSlipRenderer.php';
    $input=adildata_data_input();
    if (($input['format']??'')==='png' && ($_SERVER['REQUEST_METHOD']??'')==='GET') unset($input['token']);
    $verified=verifyUserToken($conn,adildata_data_token($input));if(!$verified['success'])throw new RuntimeException('Authentication is required.',401);
    $id=adildata_data_field($input,['verification_id']);if(!ctype_digit($id)||(int)$id<1)throw new RuntimeException('A valid verification_id is required.',400);
    $row=adildata_identity_row($conn,(int)$id,(int)$verified['user']['id']);
    if(!str_starts_with($row['service'],'nin_'))throw new RuntimeException('This verification is not a NIN slip.',404);
    if($row['status']!=='success')throw new RuntimeException('The NIN lookup has not completed successfully.',409);
    $data=adildata_identity_decrypt($row);
    if(!isset($data['slip_type'])&&$row['service']==='nin_basic')throw new RuntimeException('This older verification has no saved slip data.',409);
    $original=adildata_data_field($input,['original'])==='1';$pdf=\Adildata\NinSlipRenderer::pdf($data,$original);
    \Adildata\IdentityPdfResponse::sendDocument($pdf,'adildata-'.($original?'provider-original':$data['slip_type']).'-nin-slip-'.(int)$id.'.pdf',adildata_data_field($input,['inline'])==='1',$input,$outputLevel,$data);
}catch(Throwable $error){\Adildata\IdentityPdfResponse::discardOutput($outputLevel);$code=(int)$error->getCode();http_response_code($code>=400&&$code<=599?$code:503);header('Content-Type: application/json');echo json_encode(['success'=>false,'message'=>$error instanceof RuntimeException&&!($error instanceof PDOException)?$error->getMessage():'NIN PDF download is temporarily unavailable.']);}
