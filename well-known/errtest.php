<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Capture all errors
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    echo json_encode(["php_error"=>$errstr,"errno"=>$errno,"file"=>basename($errfile),"line"=>$errline]);
    exit;
});

// Simulate the token we know is valid
$_SERVER['HTTP_X_API_TOKEN'] = '6790be8815d9cd42b422208a459d7ca45ffc3926ee08a78823d8991c16c35ab0';
$_GET['action'] = 'profile';

// Buffer and include real api.php
ob_start();
try {
    include('/home/eduowrav/api.rahausub.com.ng/api.php');
} catch (Throwable $e) {
    ob_clean();
    echo json_encode([
        "fatal" => $e->getMessage(),
        "file"  => basename($e->getFile()),
        "line"  => $e->getLine(),
        "trace" => substr($e->getTraceAsString(), 0, 500)
    ]);
}
$out = ob_get_clean();
echo $out;
