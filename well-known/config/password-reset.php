<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/mail.php';

function adildata_reset_sql($connection, string $query, string $types = '', array $values = []) {
    $statement = $connection->prepare($query);
    if (!$statement || ($types !== '' && !$statement->bind_param($types, ...$values)) || !$statement->execute()) throw new RuntimeException('Password reset storage is temporarily unavailable.', 503);
    return $statement;
}

function adildata_reset_schema($connection): void {
    $queries = [
        "CREATE TABLE IF NOT EXISTS password_reset_requests (user_id INT NOT NULL PRIMARY KEY,token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,issued_at DATETIME NOT NULL,expires_at DATETIME NOT NULL,used_at DATETIME NULL,UNIQUE KEY uq_password_reset_hash(token_hash)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS password_reset_request_limits (scope VARCHAR(10) CHARACTER SET ascii NOT NULL,key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,window_start BIGINT UNSIGNED NOT NULL,attempts INT UNSIGNED NOT NULL,PRIMARY KEY(scope,key_hash),INDEX idx_password_reset_limit_window(window_start)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($queries as $query) if (!$connection->query($query)) throw new RuntimeException('Password reset storage is temporarily unavailable.', 503);
}

function adildata_reset_field(array $input, array $names, bool $trim = true): string {
    foreach ($names as $name) {
        if (!array_key_exists($name, $input)) continue;
        if (!is_string($input[$name])) throw new RuntimeException('Invalid password reset input.', 400);
        return $trim ? trim($input[$name]) : $input[$name];
    }
    return '';
}

function adildata_password_matches(string $password, string $hash): bool {
    if (password_verify($password, $hash)) return true;
    // Older API registration trimmed passwords before hashing them.
    return $password !== trim($password) && password_verify(trim($password), $hash);
}

function adildata_reset_mail_config($connection): array {
    $config=adildata_mail_config($connection);$resetUrl=$config['reset_url'];$parts=parse_url($resetUrl);
    $localUrl=strtolower(adildata_env('DB_PROFILE','cpanel'))==='local'&&in_array($parts['host']??'',['127.0.0.1','localhost','::1'],true);
    if(!filter_var($resetUrl,FILTER_VALIDATE_URL)||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])||(($parts['scheme']??'')!=='https'&&!(($parts['scheme']??'')==='http'&&$localUrl)))throw new RuntimeException('The password reset link is not configured. Please contact support.',503);
    return $config;
}

function adildata_reset_send(array $config, array $user, string $token): void {
    $query=[];parse_str(parse_url($config['reset_url'],PHP_URL_QUERY)??'',$query);$query['token']=$token;
    $link=preg_replace('/\?.*$/','',$config['reset_url']).'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    $name=trim(preg_replace('/[\r\n]+/',' ',($user['sname']??'').' '.($user['oname']??'')));
    $safeName=htmlspecialchars($name!==''?$name:'there',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$safeLink=htmlspecialchars($link,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    try{adildata_mail_send($config,$user['email'],$name,'Reset your Adildata password','<h2>Reset your password</h2><p>Hello '.$safeName.',</p><p>Use this link to choose a new password:</p><p><a href="'.$safeLink.'">Reset password</a></p><p>This link expires in 30 minutes and can be used once.</p><p>If you did not request a password reset, you can ignore this email.</p>',"Reset your Adildata password\n\n".$link."\n\nThis link expires in 30 minutes and can be used once. If you did not request it, you can ignore this email.");}
    catch(Throwable $error){throw new RuntimeException('Could not send the reset email. Please try again later.',503);}
}

function adildata_reset_limits($connection, string $email): bool {
    $clock = $connection->query('SELECT UNIX_TIMESTAMP() AS now');
    if (!$clock) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    $now = (int) $clock->fetch_assoc()['now']; $window = intdiv($now, 900) * 900;
    if (random_int(1, 100) === 1) $connection->query('DELETE FROM password_reset_request_limits WHERE window_start<' . ($now - 86400) . ' LIMIT 1000');
    if (!$connection->begin_transaction()) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    $counts = [];
    try {
        foreach (['ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown', 'email' => $email] as $scope => $key) {
            $hash = hash('sha256', $key);
            $statement = adildata_reset_sql($connection, 'INSERT INTO password_reset_request_limits(scope,key_hash,window_start,attempts) VALUES(?,?,?,1) ON DUPLICATE KEY UPDATE attempts=IF(window_start=VALUES(window_start),LEAST(attempts+1,1000000),1),window_start=VALUES(window_start)', 'ssi', [$scope, $hash, $window]); $statement->close();
            $statement = adildata_reset_sql($connection, 'SELECT attempts FROM password_reset_request_limits WHERE scope=? AND key_hash=?', 'ss', [$scope, $hash]);
            $counts[$scope] = (int) $statement->get_result()->fetch_assoc()['attempts']; $statement->close();
            if ($scope === 'ip' && $counts['ip'] > 20) break;
        }
        if (!$connection->commit()) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    } catch (Throwable $error) { $connection->rollback(); throw $error; }
    if ($counts['ip'] > 20) throw new RuntimeException('Too many reset requests. Please try again later.', 429);
    return $counts['email'] <= 5;
}

function adildata_reset_request($connection, array $input): array {
    $email = strtolower(adildata_reset_field($input, ['email']));
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.', 400);
    $config = adildata_reset_mail_config($connection);
    adildata_reset_schema($connection);
    $accepted = ['success' => true, 'message' => 'If an active account uses this email, a reset link has been sent. Check your inbox and spam folder.', 'expires_in' => 1800];
    if (!adildata_reset_limits($connection, $email)) return $accepted;
    if (!$connection->begin_transaction()) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    try {
        $statement = adildata_reset_sql($connection, 'SELECT id,email,sname,oname FROM users_tbl WHERE email=? AND status=1 LIMIT 1 FOR UPDATE', 's', [$email]);
        $user = $statement->get_result()->fetch_assoc(); $statement->close();
        if (!$user) { $connection->rollback(); return $accepted; }
        $statement = adildata_reset_sql($connection, 'SELECT token_hash,TIMESTAMPDIFF(SECOND,issued_at,UTC_TIMESTAMP()) AS age_seconds FROM password_reset_requests WHERE user_id=? FOR UPDATE', 'i', [(int) $user['id']]);
        $existing = $statement->get_result()->fetch_assoc(); $statement->close();
        if ($existing && $existing['token_hash'] !== null && (int) $existing['age_seconds'] < 60) { $connection->rollback(); return $accepted; }
        $token = bin2hex(random_bytes(32)); $hash = hash('sha256', $token);
        $statement = adildata_reset_sql($connection, 'INSERT INTO password_reset_requests(user_id,token_hash,issued_at,expires_at,used_at) VALUES(?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE),NULL) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),issued_at=VALUES(issued_at),expires_at=VALUES(expires_at),used_at=NULL', 'is', [(int) $user['id'], $hash]); $statement->close();
        if (!$connection->commit()) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    } catch (Throwable $error) { $connection->rollback(); throw $error; }
    try { adildata_reset_send($config, $user, $token); }
    catch (Throwable $error) {
        $statement = adildata_reset_sql($connection, 'UPDATE password_reset_requests SET token_hash=NULL,expires_at=UTC_TIMESTAMP(),used_at=UTC_TIMESTAMP() WHERE user_id=? AND token_hash=?', 'is', [(int) $user['id'], $hash]); $statement->close();
        throw $error;
    }
    return $accepted;
}

function adildata_reset_token(array $input): string {
    $token = adildata_reset_field($input, ['reset_token', 'token']);
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) throw new RuntimeException('Reset link is invalid or expired. Request a new one.', 400);
    return strtolower($token);
}

function adildata_reset_validate($connection, array $input): array {
    $hash = hash('sha256', adildata_reset_token($input));
    adildata_reset_schema($connection);
    $statement = adildata_reset_sql($connection, 'SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),pr.expires_at) AS remaining FROM password_reset_requests pr JOIN users_tbl u ON u.id=pr.user_id WHERE pr.token_hash=? AND pr.used_at IS NULL AND pr.expires_at>UTC_TIMESTAMP() AND u.status=1 LIMIT 1', 's', [$hash]);
    $row = $statement->get_result()->fetch_assoc(); $statement->close();
    if (!$row) throw new RuntimeException('Reset link is invalid or expired. Request a new one.', 400);
    return ['valid' => true, 'expires_in' => (int) $row['remaining']];
}

function adildata_reset_complete($connection, array $input): array {
    $hash = hash('sha256', adildata_reset_token($input));
    $password = adildata_reset_field($input, ['new_password', 'password'], false);
    $characters = preg_match_all('/./us', $password, $matches);
    if ($characters === false || strpos($password, "\0") !== false || $characters < 8) throw new RuntimeException('Use a password with at least 8 characters.', 400);
    if (strlen($password) > 72) throw new RuntimeException('This password is too long. Choose a shorter password.', 400);
    if (isset($input['password_confirmation']) || isset($input['confirm_password'])) {
        $confirmation = adildata_reset_field($input, ['password_confirmation', 'confirm_password'], false);
        if (!hash_equals($password, $confirmation)) throw new RuntimeException('The passwords do not match.', 400);
    }
    adildata_reset_schema($connection);
    $statement = adildata_reset_sql($connection, 'SELECT pr.user_id FROM password_reset_requests pr JOIN users_tbl u ON u.id=pr.user_id WHERE pr.token_hash=? AND pr.used_at IS NULL AND pr.expires_at>UTC_TIMESTAMP() AND u.status=1 LIMIT 1', 's', [$hash]);
    $candidate = $statement->get_result()->fetch_assoc(); $statement->close();
    if (!$candidate) throw new RuntimeException('Reset link is invalid or expired. Request a new one.', 400);
    $newHash = password_hash($password, PASSWORD_DEFAULT);
    if ($newHash === false) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    $rememberTable = $connection->query("SHOW TABLES LIKE 'tbl_token_auth'");
    if (!$rememberTable) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    if (!$connection->begin_transaction()) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    try {
        $statement = adildata_reset_sql($connection, 'SELECT id,email FROM users_tbl WHERE id=? AND status=1 FOR UPDATE', 'i', [(int) $candidate['user_id']]);
        $user = $statement->get_result()->fetch_assoc(); $statement->close();
        $statement = adildata_reset_sql($connection, 'SELECT user_id FROM password_reset_requests WHERE user_id=? AND token_hash=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE', 'is', [(int) $candidate['user_id'], $hash]);
        $reset = $statement->get_result()->fetch_assoc(); $statement->close();
        if (!$user || !$reset) throw new RuntimeException('Reset link is invalid or expired. Request a new one.', 400);
        $statement = adildata_reset_sql($connection, "UPDATE users_tbl SET password=?,token=NULL,expired_token=1,reset_token='',reset_expiry='' WHERE id=?", 'si', [$newHash, (int) $user['id']]); $statement->close();
        if ($rememberTable->num_rows) { $statement = adildata_reset_sql($connection, 'UPDATE tbl_token_auth SET is_expired=1 WHERE email=?', 's', [$user['email']]); $statement->close(); }
        $statement = adildata_reset_sql($connection, 'UPDATE password_reset_requests SET token_hash=NULL,used_at=UTC_TIMESTAMP() WHERE user_id=? AND token_hash=?', 'is', [(int) $user['id'], $hash]); $statement->close();
        if (!$connection->commit()) throw new RuntimeException('Password reset is temporarily unavailable.', 503);
    } catch (Throwable $error) { $connection->rollback(); throw $error; }
    return ['success' => true, 'message' => 'Password reset successfully. Sign in with your new password.'];
}

function adildata_reset_endpoint(string $operation): void {
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(200); return; }
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); throw new RuntimeException('POST required', 405); }
        $raw = file_get_contents('php://input'); $json = [];
        if ($raw !== '' && empty($_POST)) {
            $json = json_decode($raw, true);
            if (!is_array($json) || ($json !== [] && array_keys($json) === range(0, count($json) - 1))) throw new RuntimeException('Send a valid JSON object.', 400);
        }
        $input = array_merge($_POST, $json);
        $connection = adildata_db_connect();
        $result = $operation === 'request' ? adildata_reset_request($connection, $input) : adildata_reset_complete($connection, $input);
        echo json_encode($result);
    } catch (Throwable $error) {
        $code = (int) $error->getCode(); $code = $code >= 400 && $code <= 599 ? $code : 503;
        http_response_code($code); if ($code === 429) header('Retry-After: 900');
        echo json_encode(['success' => false, 'message' => $code === 503 && (int) $error->getCode() > 599 ? 'Password reset is temporarily unavailable.' : $error->getMessage()]);
    }
}
