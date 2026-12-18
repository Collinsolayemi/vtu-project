<?php

$type = $_GET['type'] ?? '';
if (!is_string($type) || !in_array($type,['dstv','gotv','startimes','showmax'],true)) $type = 'dstv';
header('Location: /easyfinder/dashboard/cable-tv.php?type=' . $type, true, 302);
exit;
