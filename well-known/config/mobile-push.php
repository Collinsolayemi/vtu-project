<?php

require_once __DIR__ . '/mobile-app.php';
require_once dirname(__DIR__) . '/transactionToken.php';
require_once dirname(__DIR__) . '/lib/adildata/MobilePush.php';

function adildata_mobile_push(): \Adildata\MobilePush
{
    static $push;
    if ($push !== null) {
        return $push;
    }
    $local = adildata_database_config()['profile'] === 'local';
    $serviceAccount = '';
    foreach ([
        adildata_env('FCM_SERVICE_ACCOUNT_PATH', ''),
        dirname(__DIR__) . '/firebase_service_account.json',
        dirname(__DIR__, 2) . '/firebase_service_account.json',
        '/home/adilahlx/firebase_service_account.json',
        '/home/eduowrav/firebase_service_account.json',
    ] as $candidate) {
        if (is_string($candidate) && $candidate !== '' && is_readable($candidate)) {
            $serviceAccount = $candidate;
            break;
        }
    }
    if ($serviceAccount === '') {
        $serviceAccount = adildata_env('FCM_SERVICE_ACCOUNT_PATH', '/home/adilahlx/firebase_service_account.json');
    }
    return $push = new \Adildata\MobilePush(adildata_mobile_storage(), new \Adildata\MobilePushTransport([
        'local' => $local,
        'expo_send' => adildata_env('EXPO_PUSH_TEST_URL', ''),
        'expo_receipts' => adildata_env('EXPO_RECEIPTS_TEST_URL', ''),
        'expo_access' => adildata_env('EXPO_ACCESS_TOKEN', ''),
        'fcm_send' => adildata_env('FCM_PUSH_TEST_URL', ''),
        'fcm_oauth' => adildata_env('FCM_OAUTH_TEST_URL', ''),
        'firebase_service_account' => $serviceAccount,
        'firebase_project' => adildata_env('FCM_PROJECT_ID', ''),
        'ca_file' => adildata_env('CURL_CA_BUNDLE', (string) ini_get('curl.cainfo')),
    ]));
}

function adildata_notify_user($connection, string $email, string $title, string $body, array $data = []): void
{
    if ($email === '') {
        return;
    }
    try {
        adildata_mobile_push()->create(null, [
            'email' => $email,
            'title' => $title,
            'body' => $body,
            'data' => $data,
        ]);
    } catch (Throwable $error) {
        error_log('[ADILDATA_PUSH] Event push failed for ' . $email . ': ' . $error->getMessage());
    }
}

function adildata_push_user(array $input): array
{
    $token = $_SERVER['HTTP_X_API_TOKEN'] ?? ($input['token'] ?? '');
    if (preg_match('/^Bearer\s+(\S+)$/i', trim($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $matches)) {
        $token = $matches[1];
    }
    if (!is_string($token) || $token === '') {
        throw new RuntimeException('User token required.', 401);
    }
    $verified = verifyUserToken(adildata_db_connect(), $token);
    if (!$verified['success']) {
        throw new RuntimeException('Invalid or expired user token.', 401);
    }
    return $verified['user'];
}

function adildata_push_admin(array $input): ?int
{
    $legacyKey = adildata_env('PUSH_ADMIN_KEY', '');
    $submitted = $input['admin_key'] ?? null;
    if (is_string($legacyKey) && strlen($legacyKey) >= 32 && is_string($submitted) && hash_equals($legacyKey, $submitted)) {
        return null;
    }
    $user = adildata_push_user($input);
    $query = adildata_mobile_storage()->prepare('SELECT admin_role FROM users_tbl WHERE id=? AND status=1');
    $query->execute([$user['id']]);
    $role = $query->fetchColumn();
    if (!$role || !in_array('1', array_map('trim', explode(',', (string) $role)), true)) {
        throw new RuntimeException('Administrator access required.', 403);
    }
    return (int) $user['id'];
}

function adildata_push_endpoint(string $mode): void
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'OPTIONS') {
        return;
    }
    try {
        if ($method !== 'POST') {
            throw new RuntimeException('Use POST.', 405);
        }
        $raw = file_get_contents('php://input');
        $input = $_POST ?: ($raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
        if (!is_array($input) || ($raw !== '' && !$_POST && !str_starts_with(ltrim($raw), '{'))) {
            throw new RuntimeException('Send a JSON object.', 400);
        }
        if ($mode === 'register') {
            $result = adildata_mobile_push()->register(adildata_push_user($input), $input);
        } else {
            $admin = adildata_push_admin($input);
            $action = $input['action'] ?? 'send';
            if ($action === 'status') {
                $result = adildata_mobile_push()->status($input['push_id'] ?? null);
            } elseif ($action === 'process') {
                $result = adildata_mobile_push()->process((int) ($input['limit'] ?? 25));
            } elseif ($action === 'send') {
                $result = adildata_mobile_push()->create($admin, $input, $mode === 'broadcast');
            } else {
                throw new RuntimeException('Select send, status, or process.', 400);
            }
            $result['message'] ??= sprintf('Accepted or confirmed: %d. Queued: %d. Failed: %d. Unknown: %d.',
                $result['sent'], $result['counts']['queued'], $result['failed'], $result['counts']['unknown']);
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Send valid JSON.']);
    } catch (Throwable $error) {
        error_log('[ADILDATA_PUSH_ENDPOINT] ' . get_class($error) . ': ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine());
        $code = (int) $error->getCode();
        $public = $error instanceof RuntimeException && !($error instanceof PDOException) && $code >= 400 && $code <= 599;
        http_response_code($public ? $code : 503);
        echo json_encode(['success' => false, 'message' => $public ? $error->getMessage() : 'Push notification storage is unavailable.']);
    }
}
