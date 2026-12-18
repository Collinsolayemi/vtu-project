<?php
$conn = new mysqli("localhost","eduowrav_abz","uCq.4WRLNOsT","eduowrav_rahausub");
$results = [];

$stmts = [
  // token lookup — the #1 bottleneck (full table scan every auth)
  "ALTER TABLE users_tbl ADD INDEX idx_token (token(64))",
  // wallet balance lookup
  "ALTER TABLE wallet_tbl ADD INDEX idx_wallet_user (user_id(191))",
  // email-based lookups used everywhere
  "ALTER TABLE users_tbl ADD INDEX idx_email (email(191))",
  // device token FCM lookup
  "ALTER TABLE device_tokens ADD INDEX idx_dt_email (email(191))",
  // notification target lookup
  "ALTER TABLE notifications_tbl ADD INDEX idx_notif_target (target_email(191))",
  // referral lookups
  "ALTER TABLE referal_tbl ADD INDEX idx_ref_referal (referal(191))",
  "ALTER TABLE referal_earn_transaction_tbl ADD INDEX idx_earn_email (referal_email(191))",
];

foreach ($stmts as $sql) {
    $ok = $conn->query($sql);
    $results[] = ["sql" => substr($sql,0,60), "ok" => $ok ? true : false, "err" => $conn->error];
}
header("Content-Type: application/json");
echo json_encode($results, JSON_PRETTY_PRINT);
