<?php
require_once __DIR__ . '/config/referrals.php';
require_once __DIR__ . '/config/email-otp.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if (($_SERVER['REQUEST_METHOD']??'')==='OPTIONS') { http_response_code(200); exit; }
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') throw new RuntimeException('POST required',405);
    $json=json_decode(file_get_contents('php://input'),true);
    $registrationInput=array_merge($_POST,is_array($json)?$json:[]);
    $registration=adildata_referrals()->registerUser($registrationInput);$registration['email_verified']=false;
    if(filter_var(adildata_env('EMAIL_VERIFICATION_ON_REGISTER','true'),FILTER_VALIDATE_BOOLEAN)){
        try{$emailConnection=adildata_db_connect();$registration=adildata_registration_email($emailConnection,$registration,$registrationInput['email']);$emailConnection->close();}
        catch(Throwable $error){$registration['email_verification']=['success'=>false,'message'=>'Your account was created. Request a new email verification code to continue.'];}
    }
    echo json_encode($registration);
} catch (Throwable $error) {
    $code=(int)$error->getCode(); http_response_code($code>=400&&$code<=599?$code:503);
    echo json_encode(['success'=>false,'message'=>$error instanceof PDOException?'Registration storage is temporarily unavailable.':$error->getMessage()]);
}
