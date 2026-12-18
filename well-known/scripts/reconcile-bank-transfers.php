<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config/additional-services.php';

try {
    $service = adildata_bank_transfer();
    $result = ($argv[1] ?? '') === 'recheck' ? $service->recheckSuccessful($argv[2] ?? '') : $service->reconcile((int) ($argv[1] ?? 10));
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Bank transfer reconciliation is unavailable.\n");
    exit(1);
}
