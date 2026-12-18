<?php
header('Access-Control-Allow-Origin: *');header('Content-Type: application/json');header('Cache-Control: no-store');
header('Access-Control-Allow-Methods: POST, OPTIONS');header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token, Idempotency-Key');
if(($_SERVER['REQUEST_METHOD']??'')==='OPTIONS'){http_response_code(200);exit;}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);header('Allow: POST, OPTIONS');echo json_encode(['success'=>false,'message'=>'Use POST.']);exit;}
require_once __DIR__.'/conn.php';require_once __DIR__.'/transactionToken.php';require_once __DIR__.'/config/electricity.php';
try{
    $raw=file_get_contents('php://input');$json=$raw!==''?json_decode($raw,true,512,JSON_THROW_ON_ERROR):[];
    if(!is_array($json)||($raw!==''&&substr(ltrim($raw),0,1)!=='{'))throw new RuntimeException('Send a JSON object.',400);$input=array_merge($_POST,$json);
    $token=is_string($input['token']??null)?$input['token']:'';$auth=$_SERVER['HTTP_AUTHORIZATION']??'';
    if(preg_match('/^Bearer\s+(\S+)$/i',trim($auth),$m))$token=$m[1];elseif(is_string($_SERVER['HTTP_X_API_TOKEN']??null))$token=$_SERVER['HTTP_X_API_TOKEN'];
    $verify=verifyUserToken($conn,$token);if(!$verify['success']){http_response_code(401);echo json_encode($verify);exit;}
    if(($_SERVER['HTTP_IDEMPOTENCY_KEY']??'')!=='')$input['idempotency_key']=$_SERVER['HTTP_IDEMPOTENCY_KEY'];
    $action=$input['action']??'purchase';
    if($action==='status'){
        $reference=is_string($input['request_id']??null)?trim($input['request_id']):'';
        if(!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D',$reference))throw new RuntimeException('A valid purchase request_id is required.',400);
        $response=adildata_electricity()->status((int)$verify['user']['id'],$reference);
    }elseif($action==='purchase')$response=adildata_electricity()->purchase($verify['user'],$input);
    else throw new RuntimeException('Use action purchase or status.',400);
    if($response['pending'])http_response_code(202);echo json_encode($response,JSON_THROW_ON_ERROR);
}catch(JsonException $error){http_response_code(400);echo json_encode(['success'=>false,'message'=>'Send a valid JSON object.']);}
catch(Throwable $error){$code=(int)$error->getCode();http_response_code($code>=400&&$code<=599?$code:503);echo json_encode(['success'=>false,'message'=>$error instanceof RuntimeException&&!($error instanceof PDOException)?$error->getMessage():'Electricity storage is unavailable. If you already paid, check the original request status before retrying.']);}
