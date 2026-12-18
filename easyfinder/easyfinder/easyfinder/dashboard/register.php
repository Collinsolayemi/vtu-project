<?php
require_once __DIR__ . '/../lib/adildata/ReferralManager.php';

$code = $_GET['join_with_referal'] ?? $_GET['referral_code'] ?? '';
$destination = \Adildata\ReferralManager::link(is_string($code) ? $code : '');
$status = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) ? 302 : 303;
header('Cache-Control: no-store');
header('Location: ' . $destination, true, $status);
exit;
