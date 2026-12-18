<?php
$conn=new mysqli("localhost","eduowrav_abz","uCq.4WRLNOsT","eduowrav_rahausub");
$r=$conn->query("DESCRIBE users_tbl");
$cols=[];
while($row=$r->fetch_assoc()) $cols[]=$row["Field"];
$tbls_r=$conn->query("SHOW TABLES");
$tables=[];
while($row=$tbls_r->fetch_row()) $tables[]=$row[0];
header("Content-Type: application/json");
echo json_encode(["cols"=>$cols,"tables"=>$tables,"err"=>$conn->error]);

