<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config/mobile-push.php';

try {
    echo json_encode(adildata_mobile_push()->process((int) ($argv[1] ?? 10)), JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Push processing is temporarily unavailable.\n");
    exit(1);
}
