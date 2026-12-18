<?php
require_once __DIR__ . '/database.php';

function adildata_pin_value($value): string {
    if (!is_string($value) || !preg_match('/^[0-9]{4}$/D', $value)) throw new RuntimeException('PIN must be exactly 4 digits.', 400);
    return $value;
}

function adildata_pin_has_pin(array $user): bool {
    return isset($user['pin']) && $user['pin'] !== '' && ($user['pin'] !== md5('0000') || (string) ($user['has_pin'] ?? '') === '1');
}

function adildata_pin_save($connection, array $user, array $input, bool $change = false): array {
    $pin = adildata_pin_value($input[$change ? 'new_pin' : 'pin'] ?? null);
    if (array_key_exists('pin_confirmation', $input) && $input['pin_confirmation'] !== $pin) throw new RuntimeException('PIN confirmation does not match.', 400);
    if (!$connection->begin_transaction()) throw new RuntimeException('PIN storage is temporarily unavailable.', 503);
    try {
        $columns = $connection->query("SHOW COLUMNS FROM users_tbl LIKE 'has_pin'");
        $hasPinColumn = $columns && $columns->num_rows;
        $statement = $connection->prepare('SELECT pin' . ($hasPinColumn ? ',has_pin' : '') . ' FROM users_tbl WHERE id=? AND status=1 FOR UPDATE');
        $id = (int) $user['id']; $statement->bind_param('i', $id);
        if (!$statement->execute()) throw new RuntimeException('PIN storage is temporarily unavailable.', 503);
        $current = $statement->get_result()->fetch_assoc(); $statement->close();
        if (!$current) throw new RuntimeException('Invalid or inactive user.', 401);
        if ($change) {
            $old = $input['old_pin'] ?? null;
            if (!is_string($old) || !preg_match('/^\d{4,5}$/D', $old) || !hash_equals((string) ($current['pin'] ?? ''), md5($old))) throw new RuntimeException('Current PIN is incorrect.', 400);
        } elseif (adildata_pin_has_pin($current)) throw new RuntimeException('A PIN already exists. Use change_pin with your current PIN.', 409);
        $sql = 'UPDATE users_tbl SET pin=?' . ($hasPinColumn ? ",has_pin='1'" : '') . ' WHERE id=? AND status=1';
        $statement = $connection->prepare($sql); $hashed = md5($pin); $statement->bind_param('si', $hashed, $id);
        if (!$statement->execute() || !$connection->commit()) throw new RuntimeException('PIN storage is temporarily unavailable.', 503);
        $statement->close();
    } catch (Throwable $error) { $connection->rollback(); throw $error; }
    return ['success' => true, 'message' => $change ? 'PIN changed successfully' : 'PIN created successfully', 'haspin' => true, 'pin_length' => 4];
}

function adildata_pin_endpoint(): void {
    require_once dirname(__DIR__) . '/transactionToken.php';
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(200); return; }
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new RuntimeException('POST required', 405);
        $json = json_decode(file_get_contents('php://input'), true);
        $input = array_merge($_POST, is_array($json) ? $json : []);
        $token = $_SERVER['HTTP_X_API_TOKEN'] ?? ($input['token'] ?? '');
        if (preg_match('/^Bearer\s+(.+)$/i', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $matches)) $token = trim($matches[1]);
        if (!is_string($token) || $token === '') throw new RuntimeException('Unauthorized: token required', 401);
        $connection = adildata_db_connect();
        $verified = verifyUserToken($connection, $token);
        if (!$verified['success']) throw new RuntimeException('Unauthorized: invalid or expired token', 401);
        echo json_encode(adildata_pin_save($connection, $verified['user'], $input));
    } catch (Throwable $error) {
        $code = (int) $error->getCode();
        http_response_code($code >= 400 && $code <= 599 ? $code : 503);
        echo json_encode(['success' => false, 'message' => $error instanceof mysqli_sql_exception ? 'PIN storage is temporarily unavailable.' : $error->getMessage()]);
    }
}
