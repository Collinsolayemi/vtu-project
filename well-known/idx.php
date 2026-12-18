<?php
$conn = new mysqli("localhost","eduowrav_abz","uCq.4WRLNOsT","eduowrav_rahausub");
$r = $conn->query("SHOW INDEX FROM users_tbl");
$indexes = [];
while($row = $r->fetch_assoc()) $indexes[] = $row['Key_name'].' on '.$row['Column_name'];
echo json_encode(["indexes"=>$indexes]);
