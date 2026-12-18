<?php
/** Shared connection settings for the local API and its original PHP endpoints. */

function adildata_env(string $name, $default = null) {
    static $loaded = false;
    if (!$loaded) {
        $loaded = true;
        // cPanel keeps credentials inside its protected config directory.
        $envFile = __DIR__ . '/.env';
        if (!is_file($envFile)) $envFile = dirname(__DIR__) . '/.env';
        if (is_file($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES) as $line) {
                $line = trim($line, "\xEF\xBB\xBF \t\r\n");
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);
                if (!preg_match('/^[A-Z_][A-Z0-9_]*$/', $key)) continue;
                if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
                    $value = json_decode($value, true) ?? substr($value, 1, -1);
                } elseif (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'") {
                    $value = substr($value, 1, -1);
                }
                if (getenv($key) === false) putenv($key . '=' . $value);
            }
        }
    }
    $value = getenv($name);
    return $value === false ? $default : $value;
}

function adildata_database_config(?string $profile = null): array {
    $profile = strtolower($profile ?? adildata_env('DB_PROFILE', 'cpanel'));
    if (!in_array($profile, ['cpanel', 'local'], true)) {
        throw new RuntimeException('DB_PROFILE must be cpanel or local.');
    }
    $prefix = 'DB_' . strtoupper($profile) . '_';
    return [
        'profile' => $profile,
        'host' => adildata_env($prefix . 'HOST', $profile === 'local' ? '127.0.0.1' : 'localhost'),
        'port' => (int) adildata_env($prefix . 'PORT', $profile === 'local' ? '3307' : '3306'),
        'database' => adildata_env($prefix . 'NAME', ''),
        'user' => adildata_env($prefix . 'USER', ''),
        'password' => adildata_env($prefix . 'PASSWORD', ''),
        'timeout' => max(1, (int) adildata_env('DB_CONNECT_TIMEOUT', '5')),
        'ssl_ca' => adildata_env($prefix . 'SSL_CA', ''),
    ];
}

function adildata_db_connect(?string $profile = null) {
    $settings = adildata_database_config($profile);
    if (!extension_loaded('mysqli')) {
        throw new RuntimeException('The mysqli PHP extension must be enabled in your PHP configuration.');
    }
    if ($settings['database'] === '' || $settings['user'] === '') {
        throw new RuntimeException('Database credentials are missing from .env.');
    }
    // The original application checks false query results rather than exceptions.
    mysqli_report(MYSQLI_REPORT_OFF);
    $connection = mysqli_init();
    mysqli_options($connection, MYSQLI_OPT_CONNECT_TIMEOUT, $settings['timeout']);
    $flags = 0;
    if ($settings['ssl_ca'] !== '') {
        mysqli_ssl_set($connection, null, null, $settings['ssl_ca'], null, null);
        mysqli_options($connection, MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true);
        $flags = MYSQLI_CLIENT_SSL;
    }
    $connected = @mysqli_real_connect(
        $connection, $settings['host'], $settings['user'], $settings['password'],
        $settings['database'], $settings['port'], null, $flags
    );
    // localhost uses a Unix socket on cPanel. Retry local TCP if that socket fails.
    $mysqlCode = $connected ? 0 : (mysqli_connect_errno() ?: $connection->connect_errno);
    if (!$connected && $settings['host'] === 'localhost' && in_array($mysqlCode, [2002, 2003], true)) {
        mysqli_close($connection);
        $connection = mysqli_init();
        mysqli_options($connection, MYSQLI_OPT_CONNECT_TIMEOUT, $settings['timeout']);
        if ($settings['ssl_ca'] !== '') {
            mysqli_ssl_set($connection, null, null, $settings['ssl_ca'], null, null);
            mysqli_options($connection, MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true);
        }
        $connected = @mysqli_real_connect(
            $connection, '127.0.0.1', $settings['user'], $settings['password'],
            $settings['database'], $settings['port'], null, $flags
        );
    }
    if (!$connected) {
        $mysqlCode = mysqli_connect_errno() ?: $connection->connect_errno;
        $reasons = [
            1044 => 'The MySQL user does not have permission to access this database. In cPanel, add the user to the database and grant the required privileges.',
            1045 => 'MySQL rejected the username or password. Check DB_CPANEL_USER and DB_CPANEL_PASSWORD in config/.env.',
            1049 => 'The database does not exist. Check DB_CPANEL_NAME in config/.env.',
            2002 => 'MySQL could not be reached. Check the database host, port, or local socket.',
            2003 => 'MySQL could not be reached. Check the database host and port.',
        ];
        $reason = $reasons[$mysqlCode] ?? 'The database connection was rejected. Check the hosting MySQL settings.';
        mysqli_close($connection);
        throw new RuntimeException('MySQL error ' . $mysqlCode . ': ' . $reason, $mysqlCode);
    }
    if (!mysqli_set_charset($connection, 'utf8mb4')) {
        mysqli_close($connection);
        throw new RuntimeException('Unable to set the database character set.');
    }
    return $connection;
}

function adildata_database_unavailable(Throwable $error): void {
    http_response_code(503);
    header('Content-Type: application/json');
    $response = ['status' => 'error', 'success' => false, 'message' => $error->getMessage()];
    if ($error->getCode() > 0) $response['mysql_code'] = $error->getCode();
    echo json_encode($response);
    exit;
}
