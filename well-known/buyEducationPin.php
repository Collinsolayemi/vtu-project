<?php

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token, Idempotency-Key');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'OPTIONS') {
    exit;
}
if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: POST, OPTIONS');
    echo json_encode(['success' => false, 'message' => 'Use POST.']);
    exit;
}

require_once __DIR__ . '/config/exam-tokens.php';
require_once __DIR__ . '/transactionToken.php';

try {
    $raw = file_get_contents('php://input');
    $input = $_POST;
    if ($raw !== '' && !$_POST) {
        $input = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input) || !str_starts_with(ltrim($raw), '{')) {
            throw new RuntimeException('Send a JSON object.', 400);
        }
    }
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = $_SERVER['HTTP_X_API_TOKEN'] ?? ($input['token'] ?? '');
    if (preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $matches)) {
        $token = $matches[1];
    }
    if (!is_string($token) || $token === '') {
        throw new RuntimeException('Token required.', 401);
    }
    $verified = verifyUserToken(adildata_db_connect(), $token);
    if (!$verified['success']) {
        throw new RuntimeException('Invalid or expired token.', 401);
    }
    if (!empty($_SERVER['HTTP_IDEMPOTENCY_KEY'])) {
        $input['idempotency_key'] = $_SERVER['HTTP_IDEMPOTENCY_KEY'];
    }
    $result = adildata_exam_tokens()->dispatch($verified['user'], $input);
    if ($result['pending'] ?? false) {
        http_response_code(202);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (JsonException $error) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Send valid JSON.']);
} catch (Throwable $error) {
    $code = (int) $error->getCode();
    http_response_code($code >= 400 && $code <= 599 ? $code : 503);
    $message = $error instanceof RuntimeException && !($error instanceof PDOException) && $code >= 400 && $code <= 599
        ? $error->getMessage() : 'Exam token storage is unavailable. Check the original purchase before trying again.';
    echo json_encode(['success' => false, 'message' => $message]);
}
