<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/config/additional-services.php';
try {
    echo json_encode(adildata_store_payments()->expire((int)($argv[1] ?? 10)),JSON_THROW_ON_ERROR),PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,"Store payment expiry is unavailable.\n"); exit(1);
}
