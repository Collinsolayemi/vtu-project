<?php
require_once __DIR__ . '/config/monnify.php';
function generateBankAccount($email, $name, $phone) {
    require_once __DIR__ . '/conn.php';
    global $conn;
    try { return adildata_monnify_create_account($conn, adildata_monnify_user($conn, $email)); }
    catch (Throwable $error) { return ['success' => false, 'provider' => 'Monnify', 'message' => $error->getMessage()]; }
}
