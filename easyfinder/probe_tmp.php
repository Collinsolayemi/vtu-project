<?php
error_reporting(0);
// DB query probe
$db = new PDO("mysql:host=127.0.0.1;dbname=eduowrav_bikyensub","eduowrav_bikyensub","bikyensub12345678");

// Show settings table
$rows = $db->query("SELECT setting_key, setting_value FROM settings_tbl WHERE setting_key LIKE \"%vtpass%\" OR setting_key = \"website_url\" OR setting_key = \"website_title\" LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($rows);

// Also list vendor dir
echo "\n---VENDOR---\n";
$dirs = glob("/home/eduowrav/bikyensub.com.ng/easyfinder/vendor/EduTech/Controller/*.php");
if(!$dirs) $dirs = glob("/home/eduowrav/public_html/easyfinder/vendor/EduTech/Controller/*.php");
foreach($dirs as $d) echo basename($d)."\n";
?>
