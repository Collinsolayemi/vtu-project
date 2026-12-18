<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config/exam-tokens.php';

try {
    echo json_encode(adildata_exam_tokens()->reconcile((int) ($argv[1] ?? 20)), JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Exam settlement is unavailable. Check the database and provider configuration.\n");
    exit(1);
}
