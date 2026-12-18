<?php
require_once __DIR__ . '/config/database.php';
try {
    $conn = adildata_db_connect();
} catch (Throwable $error) {
    adildata_database_unavailable($error);
}
