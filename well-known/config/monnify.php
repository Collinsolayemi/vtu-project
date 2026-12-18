<?php
require_once __DIR__ . '/database.php';

function adildata_monnify_sql($connection, string $sql, string $types = '', array $parameters = []) {
    $statement = $connection->prepare($sql);
    if (!$statement || ($types !== '' && !$statement->bind_param($types, ...$parameters)) || !$statement->execute()) {
        throw new RuntimeException('Funding records are temporarily unavailable. Please try again.', 503);
    }
    return $statement;
}

function adildata_monnify_config($connection): array {
    $statement = adildata_monnify_sql($connection, "SELECT setting_key, setting_value FROM edutech_settings WHERE UPPER(setting_key) LIKE 'MONNIFY_%'");
    $saved = [];
    foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $saved[strtoupper($row['setting_key'])] = trim($row['setting_value']);
    $statement->close();
    $configuration = [
        'base_url' => rtrim(adildata_env('MONNIFY_BASE_URL', $saved['MONNIFY_BASE_URL'] ?? 'https://api.monnify.com'), '/'),
        'api_key' => adildata_env('MONNIFY_API_KEY', $saved['MONNIFY_API_KEY'] ?? ''),
        'secret' => adildata_env('MONNIFY_API_SECRET', $saved['MONNIFY_API_SECRET'] ?? ''),
        'contract_code' => adildata_env('MONNIFY_CONTRACT_CODE', adildata_env('MONNIFY_API_CONTRACT', $saved['MONNIFY_API_CONTRACT'] ?? '')),
    ];
    foreach (['api_key', 'secret', 'contract_code'] as $key) if (trim($configuration[$key]) === '') throw new RuntimeException('Monnify funding is not configured. Please contact support.', 503);
    $host = parse_url($configuration['base_url'], PHP_URL_HOST);
    $local = adildata_env('DB_PROFILE', 'cpanel') === 'local' && $host === '127.0.0.1' && parse_url($configuration['base_url'], PHP_URL_SCHEME) === 'http';
    if (!$local && (parse_url($configuration['base_url'], PHP_URL_SCHEME) !== 'https' || !in_array($host, ['api.monnify.com', 'sandbox.monnify.com'], true))) throw new RuntimeException('The Monnify service address is not configured correctly.', 503);
    return $configuration;
}

function adildata_monnify_request(array $configuration, string $method, string $path, array $headers = [], ?array $payload = null): array {
    $handle = curl_init($configuration['base_url'] . $path);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers)];
    $ca = adildata_env('CURL_CA_BUNDLE', (string) ini_get('curl.cainfo'));
    $localCa = dirname(__DIR__) . '/.local/data-ca.pem';
    if ($ca === '' && adildata_env('DB_PROFILE', 'cpanel') === 'local' && is_file($localCa)) $ca = $localCa;
    if ($ca !== '') $options[CURLOPT_CAINFO] = $ca;
    if ($payload !== null) $options[CURLOPT_POSTFIELDS] = json_encode($payload);
    curl_setopt_array($handle, $options);
    $raw = curl_exec($handle);
    $error = curl_errno($handle);
    $http = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if ($error || !is_array($json)) throw new RuntimeException('Could not reach Monnify. Please try again.', 502);
    return ['http_code' => $http, 'body' => $json];
}

function adildata_monnify_message(array $configuration, array $response, string $fallback): string {
    $message = is_string($response['responseMessage'] ?? null) ? $response['responseMessage'] : $fallback;
    foreach (['api_key', 'secret', 'contract_code'] as $key) if ($configuration[$key] !== '') $message = str_replace($configuration[$key], '[redacted]', $message);
    return trim($message) !== '' ? trim($message) : $fallback;
}

function adildata_monnify_token(array $configuration): string {
    static $tokens = [];
    $key = hash('sha256', $configuration['base_url'] . $configuration['api_key'] . $configuration['secret']);
    if (isset($tokens[$key]) && $tokens[$key]['expires'] > time()) return $tokens[$key]['token'];
    $result = adildata_monnify_request($configuration, 'POST', '/api/v1/auth/login', ['Authorization: Basic ' . base64_encode($configuration['api_key'] . ':' . $configuration['secret'])]);
    $body = $result['body'];
    if ($result['http_code'] < 200 || $result['http_code'] >= 300 || ($body['requestSuccessful'] ?? false) !== true || empty($body['responseBody']['accessToken'])) {
        error_log('Monnify authentication rejected: HTTP ' . $result['http_code']);
        throw new RuntimeException('Monnify account creation is temporarily unavailable. Please contact support.', 503);
    }
    $token = (string) $body['responseBody']['accessToken'];
    $tokens[$key] = ['token' => $token, 'expires' => time() + max(1, (int) ($body['responseBody']['expiresIn'] ?? 300) - 30)];
    return $token;
}

function adildata_monnify_accounts(array $user): array {
    $details = $user['monnify_account_details'] ?? '';
    if (is_string($details)) $details = html_entity_decode($details, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $decoded = is_array($details) ? $details : json_decode((string) $details, true);
    for ($attempt = 0; is_string($decoded) && $attempt < 2; $attempt++) $decoded = json_decode(html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
    $rawAccounts = [];
    if (is_array($decoded)) {
        if (isset($decoded['provider']) && strcasecmp((string) $decoded['provider'], 'Monnify') !== 0) return [];
        $rawAccounts = $decoded['accounts'] ?? $decoded['responseBody']['accounts'] ?? $decoded;
    } elseif (is_string($details)) {
        // The companion website stored "Bank - Number - Name" for Monnify accounts.
        foreach (explode(',', $details) as $item) {
            if (preg_match('/^\s*(.+?)\s+-\s+(\d{10})\s+-\s+(.+?)\s*$/', $item, $parts)) $rawAccounts[] = ['bankName' => trim($parts[1]), 'accountNumber' => $parts[2], 'accountName' => trim($parts[3])];
        }
    }
    $accounts = [];
    foreach (is_array($rawAccounts) ? $rawAccounts : [] as $account) {
        if (!is_array($account)) continue;
        $number = (string) ($account['accountNumber'] ?? $account['account_number'] ?? '');
        $bank = (string) ($account['bankName'] ?? $account['bank_name'] ?? '');
        if (!preg_match('/^\d{10}$/', $number) || trim($bank) === '') continue;
        $accounts[$bank . ':' . $number] = ['provider' => 'Monnify', 'bank_name' => $bank, 'bank_code' => (string) ($account['bankCode'] ?? $account['bank_code'] ?? ''), 'account_number' => $number, 'account_name' => (string) ($account['accountName'] ?? $account['account_name'] ?? ''), 'account_reference' => (string) ($decoded['accountReference'] ?? $user['monnify_account_ref'] ?? '')];
    }
    return array_values($accounts);
}

function adildata_monnify_user($connection, string $email): array {
    $statement = adildata_monnify_sql($connection, 'SELECT * FROM users_tbl WHERE email=? LIMIT 1', 's', [$email]);
    $user = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!$user) throw new RuntimeException('User account not found.', 404);
    return $user;
}

function adildata_monnify_schema($connection): void {
    static $installed = [];
    $database = $connection->query('SELECT DATABASE() AS db')->fetch_assoc()['db'];
    if (isset($installed[$database])) return;
    $connection->query('CREATE TABLE IF NOT EXISTS monnify_webhook_events (transaction_reference VARCHAR(191) NOT NULL PRIMARY KEY, payment_reference VARCHAR(191) NOT NULL, account_reference VARCHAR(100) NOT NULL, user_email VARCHAR(255) NOT NULL, amount_paid DECIMAL(14,2) NOT NULL, processed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_monnify_payment (payment_reference), INDEX idx_monnify_user (user_email)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    foreach (['wallet_tbl' => ['balance'], 'wallet_history_tbl' => ['trans_amount', 'available_balance'], 'payment_history_tbl' => ['amount']] as $table => $fields) {
        $columns = $connection->query('SHOW COLUMNS FROM `' . $table . '`');
        if (!$columns) throw new RuntimeException('Monnify funding storage is not ready. Please contact support.', 503);
        $saved = [];
        foreach ($columns->fetch_all(MYSQLI_ASSOC) as $column) $saved[$column['Field']] = $column;
        foreach ($fields as $field) {
            if (!isset($saved[$field])) throw new RuntimeException('Monnify funding storage is not ready. Please contact support.', 503);
            if (preg_match('/^(?:tinyint|smallint|mediumint|int|bigint|float|double)/i', $saved[$field]['Type'])) {
                $null = $saved[$field]['Null'] === 'YES' ? 'NULL DEFAULT NULL' : 'NOT NULL DEFAULT 0.00';
                if (!$connection->query('ALTER TABLE `' . $table . '` MODIFY `' . $field . '` DECIMAL(14,2) ' . $null)) throw new RuntimeException('Monnify funding storage could not be prepared. Please contact support.', 503);
            }
        }
    }
    if (!$connection->query('SELECT 1 FROM monnify_webhook_events LIMIT 1')) throw new RuntimeException('Monnify funding storage is not ready. Please contact support.', 503);
    $installed[$database] = true;
}

function adildata_monnify_store($connection, array $user, array $body, array $configuration, string $reference): array {
    if (!is_array($body['accounts'] ?? null) || empty($body['accounts'])) throw new RuntimeException('Monnify did not return a funding account. Please try again.', 502);
    if (isset($body['accountReference']) && (string) $body['accountReference'] !== $reference) throw new RuntimeException('Monnify returned an unexpected account reference.', 502);
    if (isset($body['customerEmail']) && strcasecmp((string) $body['customerEmail'], $user['email']) !== 0) throw new RuntimeException('Monnify returned an unexpected customer account.', 502);
    if (isset($body['contractCode']) && (string) $body['contractCode'] !== $configuration['contract_code']) throw new RuntimeException('Monnify returned an unexpected contract.', 502);
    $details = ['provider' => 'Monnify', 'accountReference' => $reference, 'contractCode' => $configuration['contract_code'], 'accounts' => $body['accounts']];
    $accounts = adildata_monnify_accounts(['monnify_account_details' => $details]);
    if (!$accounts) throw new RuntimeException('Monnify did not return valid bank account details.', 502);
    $first = $accounts[0];
    $second = $accounts[1] ?? ['account_number' => '', 'bank_name' => '', 'account_name' => ''];
    $statement = adildata_monnify_sql($connection, 'UPDATE users_tbl SET monnify_account_ref=?, monnify_account_details=?, acc_no=?, bank_name=?, acc_name=?, acc_no2=?, bank_name2=?, acc_name2=? WHERE id=?', 'ssssssssi', [$reference, json_encode($details), $first['account_number'], $first['bank_name'], $first['account_name'], $second['account_number'], $second['bank_name'], $second['account_name'], (int) $user['id']]);
    $statement->close();
    return ['success' => true, 'message' => 'Monnify funding account is ready.', 'provider' => 'Monnify', 'reference' => $reference, 'accounts' => $accounts];
}

function adildata_monnify_create_account($connection, array $user): array {
    $user = adildata_monnify_user($connection, $user['email']);
    $accounts = adildata_monnify_accounts($user);
    if ($accounts) return ['success' => true, 'message' => 'Monnify funding account is ready.', 'provider' => 'Monnify', 'reference' => $user['monnify_account_ref'] ?? '', 'accounts' => $accounts];
    $bvn = preg_replace('/\D/', '', (string) ($user['bvn'] ?? ''));
    $nin = preg_replace('/\D/', '', (string) ($user['nin'] ?? ''));
    if (strlen($bvn) !== 11 && strlen($nin) !== 11) throw new RuntimeException('Please submit your BVN or NIN to create a funding account.', 422);
    $configuration = adildata_monnify_config($connection);
    $token = adildata_monnify_token($configuration);
    adildata_monnify_schema($connection);
    $reference = trim((string) ($user['monnify_account_ref'] ?? ''));
    if ($reference === '') $reference = 'ADILDATA_' . $user['id'] . '_' . substr(hash('sha256', strtolower($user['email'])), 0, 24);
    if (strlen($reference) > 100) throw new RuntimeException('This funding account reference is not valid.', 422);
    $statement = adildata_monnify_sql($connection, 'UPDATE users_tbl SET monnify_account_ref=? WHERE id=?', 'si', [$reference, (int) $user['id']]);
    $statement->close();
    $path = '/api/v2/bank-transfer/reserved-accounts';
    $headers = ['Authorization: Bearer ' . $token];
    $existing = adildata_monnify_request($configuration, 'GET', $path . '/' . rawurlencode($reference), $headers);
    if ($existing['http_code'] >= 200 && $existing['http_code'] < 300 && ($existing['body']['requestSuccessful'] ?? false) === true) return adildata_monnify_store($connection, $user, $existing['body']['responseBody'] ?? [], $configuration, $reference);
    if (!in_array($existing['http_code'], [200, 400, 404], true)) throw new RuntimeException(adildata_monnify_message($configuration, $existing['body'], 'Could not verify the Monnify funding account. Please try again.'), 502);
    $name = trim(($user['sname'] ?? '') . ' ' . ($user['oname'] ?? ''));
    $payload = ['accountReference' => $reference, 'accountName' => $name, 'currencyCode' => 'NGN', 'contractCode' => $configuration['contract_code'], 'customerEmail' => $user['email'], 'customerName' => $name, 'getAllAvailableBanks' => true];
    if (strlen($bvn) === 11) $payload['bvn'] = $bvn;
    if (strlen($nin) === 11) $payload['nin'] = $nin;
    $created = adildata_monnify_request($configuration, 'POST', $path, $headers, $payload);
    if ($created['http_code'] >= 200 && $created['http_code'] < 300 && ($created['body']['requestSuccessful'] ?? false) === true) return adildata_monnify_store($connection, $user, $created['body']['responseBody'] ?? [], $configuration, $reference);
    // A concurrent request may have created the same deterministic reference.
    $recovered = adildata_monnify_request($configuration, 'GET', $path . '/' . rawurlencode($reference), $headers);
    if ($recovered['http_code'] >= 200 && $recovered['http_code'] < 300 && ($recovered['body']['requestSuccessful'] ?? false) === true) return adildata_monnify_store($connection, $user, $recovered['body']['responseBody'] ?? [], $configuration, $reference);
    throw new RuntimeException(adildata_monnify_message($configuration, $created['body'], 'Monnify account creation failed. Please try again.'), 422);
}

function adildata_monnify_account_response(array $user, string $message = ''): array {
    $accounts = adildata_monnify_accounts($user);
    $first = $accounts[0] ?? [];
    $response = ['success' => !empty($accounts), 'provider' => 'Monnify', 'has_account' => !empty($accounts), 'accounts' => $accounts, 'account_number' => $first['account_number'] ?? '', 'bank_name' => $first['bank_name'] ?? '', 'account_name' => $first['account_name'] ?? '', 'acc_no' => $first['account_number'] ?? '', 'acc_name' => $first['account_name'] ?? ''];
    if ($message !== '') $response['message'] = $message;
    if (isset($accounts[1])) $response += ['account_number2' => $accounts[1]['account_number'], 'bank_name2' => $accounts[1]['bank_name'], 'account_name2' => $accounts[1]['account_name']];
    return $response;
}

function adildata_monnify_money($value): string {
    if (!is_scalar($value) || !preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', (string) $value, $parts)) throw new RuntimeException('Invalid payment amount.', 400);
    $amount = ltrim($parts[1], '0');
    $amount = ($amount === '' ? '0' : $amount) . '.' . str_pad($parts[2] ?? '', 2, '0');
    if ($amount === '0.00') throw new RuntimeException('Invalid payment amount.', 400);
    return $amount;
}

function adildata_monnify_webhook_user($connection, string $reference, string $accountNumber): array {
    $statement = adildata_monnify_sql($connection, 'SELECT * FROM users_tbl WHERE monnify_account_ref=?', 's', [$reference]);
    $candidates = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    if (!$candidates) {
        $statement = adildata_monnify_sql($connection, 'SELECT * FROM users_tbl WHERE monnify_account_details LIKE ?', 's', ['%' . $accountNumber . '%']);
        $candidates = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
        $statement->close();
    }
    $matches = [];
    foreach ($candidates as $user) foreach (adildata_monnify_accounts($user) as $account) if ($account['account_number'] === $accountNumber) { $matches[] = $user; break; }
    if (count($matches) !== 1) throw new RuntimeException('Monnify funding account not found.', 404);
    return $matches[0];
}

function adildata_monnify_deposit($connection, array $configuration, array $payload): array {
    $event = $payload['eventType'] ?? '';
    $data = $payload['eventData'] ?? null;
    if ($event !== 'SUCCESSFUL_TRANSACTION' || !is_array($data)) return ['status' => 'ok', 'message' => 'Event acknowledged'];
    if (($data['paymentStatus'] ?? '') !== 'PAID' || ($data['product']['type'] ?? '') !== 'RESERVED_ACCOUNT') return ['status' => 'ok', 'message' => 'Event acknowledged'];
    $reference = $data['transactionReference'] ?? '';
    $paymentReference = $data['paymentReference'] ?? '';
    $accountReference = $data['product']['reference'] ?? '';
    $account = $data['destinationAccountInformation']['accountNumber'] ?? '';
    foreach ([$reference, $paymentReference, $accountReference, $account] as $field) if (!is_string($field) || trim($field) === '') throw new RuntimeException('Required payment fields are missing.', 400);
    if (strlen($reference) > 191 || strlen($paymentReference) > 191 || strlen($accountReference) > 100 || !preg_match('/^\d{10}$/', $account)) throw new RuntimeException('Invalid payment references.', 400);
    $contract = $data['contractCode'] ?? $data['product']['contractCode'] ?? $configuration['contract_code'];
    if ((string) $contract !== $configuration['contract_code']) throw new RuntimeException('Unexpected Monnify contract.', 400);
    $amount = adildata_monnify_money($data['amountPaid'] ?? null);
    $user = adildata_monnify_webhook_user($connection, $accountReference, $account);
    $email = $user['email'];
    adildata_monnify_schema($connection);
    if (!$connection->begin_transaction()) throw new RuntimeException('Payment storage is temporarily unavailable.', 503);
    try {
        $eventStatement = $connection->prepare('INSERT INTO monnify_webhook_events (transaction_reference,payment_reference,account_reference,user_email,amount_paid) VALUES(?,?,?,?,?)');
        if (!$eventStatement) throw new RuntimeException('Payment storage is temporarily unavailable.', 503);
        $eventStatement->bind_param('sssss', $reference, $paymentReference, $accountReference, $email, $amount);
        if (!$eventStatement->execute()) {
            if ($eventStatement->errno === 1062) { $connection->rollback(); $eventStatement->close(); return ['status' => 'ok', 'message' => 'Already processed']; }
            throw new RuntimeException('Payment storage is temporarily unavailable.', 503);
        }
        $eventStatement->close();
        $statement = adildata_monnify_sql($connection, 'SELECT id FROM users_tbl WHERE id=? FOR UPDATE', 'i', [(int) $user['id']]);
        $statement->close();
        $statement = adildata_monnify_sql($connection, 'SELECT id,status FROM payment_history_tbl WHERE trans_id=? LIMIT 1 FOR UPDATE', 's', [$reference]);
        $history = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($history && (int) $history['status'] === 1) { $connection->rollback(); return ['status' => 'ok', 'message' => 'Already processed']; }
        $statement = adildata_monnify_sql($connection, 'SELECT id,balance FROM wallet_tbl WHERE user_id=? LIMIT 1 FOR UPDATE', 's', [$email]);
        $wallet = $statement->get_result()->fetch_assoc();
        $statement->close();
        if ($wallet) $statement = adildata_monnify_sql($connection, 'UPDATE wallet_tbl SET balance=balance+? WHERE id=?', 'si', [$amount, (int) $wallet['id']]);
        else $statement = adildata_monnify_sql($connection, 'INSERT INTO wallet_tbl (user_id,balance,status) VALUES(?,?,1)', 'ss', [$email, $amount]);
        $statement->close();
        $statement = adildata_monnify_sql($connection, 'SELECT balance FROM wallet_tbl WHERE user_id=? LIMIT 1', 's', [$email]);
        $balance = $statement->get_result()->fetch_assoc()['balance'];
        $statement->close();
        if (empty($user['monnify_account_ref'])) {
            $statement = adildata_monnify_sql($connection, 'UPDATE users_tbl SET monnify_account_ref=? WHERE id=?', 'si', [$accountReference, (int) $user['id']]);
            $statement->close();
        }
        $reason = 'Monnify wallet funding';
        if ($history) $statement = adildata_monnify_sql($connection, 'UPDATE payment_history_tbl SET amount=?,email=?,status=1,reason=? WHERE id=?', 'sssi', [$amount, $email, $reason, (int) $history['id']]);
        else $statement = adildata_monnify_sql($connection, 'INSERT INTO payment_history_tbl (trans_id,amount,email,status,reason) VALUES(?,?,?,1,?)', 'ssss', [$reference, $amount, $email, $reason]);
        $statement->close();
        $statement = adildata_monnify_sql($connection, "INSERT INTO wallet_history_tbl (trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'credit',1)", 'ssss', [$reference, $email, $amount, $balance]);
        $statement->close();
        $message = '₦' . number_format((float) $amount, 2) . ' has been added to your wallet. New balance: ₦' . number_format((float) $balance, 2) . '.';
        $statement = adildata_monnify_sql($connection, "INSERT INTO notifications_tbl (title,message,type,target,target_email,created_by,is_read_by,status) VALUES('Wallet Credited',?,'success','specific',?,'system','[]',1)", 'ss', [$message, $email]);
        $statement->close();
        if (!$connection->commit()) throw new RuntimeException('Payment storage is temporarily unavailable.', 503);
    } catch (Throwable $error) {
        $connection->rollback();
        throw $error;
    }
    return ['status' => 'ok', 'message' => 'Payment processed', 'email' => $email, 'amount' => (float) $amount, 'new_balance' => (float) $balance, 'reference' => $reference];
}
