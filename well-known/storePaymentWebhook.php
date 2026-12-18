<?php

require_once __DIR__ . '/config/additional-services.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit; }
$raw=file_get_contents('php://input',false,null,0,65537);
if (!is_string($raw)||strlen($raw)>65536) { http_response_code(400); exit; }
$provider=adildata_store_providers();
if (!$provider->authentic($raw,$_SERVER['HTTP_FLUTTERWAVE_SIGNATURE'] ?? '',$_SERVER['HTTP_VERIF_HASH'] ?? '')) {
    http_response_code(401);
    exit;
}
try {
    $payload=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $ref=$payload['data']['tx_ref'] ?? '';
    $id=$payload['data']['id'] ?? '';
    if (($payload['event'] ?? '')!=='charge.completed'||!is_string($ref)||(!is_int($id)&&!is_string($id))||!preg_match('/^\d{1,20}$/D',(string)$id)) {
        echo '{}';
        exit;
    }
    $state=adildata_store_payments()->confirm($ref,(string)$id);
    if ($state==='unconfirmed') http_response_code(503);
    echo json_encode(['status'=>$state],JSON_THROW_ON_ERROR);
} catch (JsonException $error) {
    http_response_code(400);
} catch (Throwable $error) {
    http_response_code(503);
}
