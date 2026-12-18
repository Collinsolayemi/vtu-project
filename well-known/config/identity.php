<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/data-purchase.php';
require_once __DIR__ . '/monnify.php';
require_once __DIR__ . '/identity-qrcode.php';
if (!class_exists(\Adildata\NinSlipRenderer::class, false)) {
    require_once dirname(__DIR__).'/lib/adildata/NinSlipRenderer.php';
}

function adildata_identity_sql($connection, string $sql, string $types = '', array $values = []) {
    $statement = $connection->prepare($sql);
    if (!$statement || ($types !== '' && !$statement->bind_param($types, ...$values)) || !$statement->execute()) throw new RuntimeException('Verification storage is temporarily unavailable.', 503);
    return $statement;
}

function adildata_identity_initialize_slip_prices($connection): void {
    // The marker makes this a one-time upgrade; later administrator changes survive.
    if (!$connection->begin_transaction()) throw new RuntimeException('Verification prices are temporarily unavailable.', 503);
    try {
        $statement = adildata_identity_sql($connection, "SELECT setting_key,setting_value FROM edutech_settings WHERE LOWER(setting_key) IN ('nin_slip_pricing_version','nin_search_regular_price','nin_search_improve_price','nin_search_premium_price') FOR UPDATE");
        $saved = [];
        foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $saved[strtolower($row['setting_key'])] = $row['setting_value'];
        $statement->close();
        if (($saved['nin_slip_pricing_version'] ?? '') !== '1') {
            foreach (['nin_search_regular_price' => '170.00', 'nin_search_improve_price' => '200.00', 'nin_search_premium_price' => '320.00', 'nin_slip_pricing_version' => '1'] as $setting => $value) {
                $statement = array_key_exists($setting, $saved)
                    ? adildata_identity_sql($connection, 'UPDATE edutech_settings SET setting_value=? WHERE LOWER(setting_key)=?', 'ss', [$value, $setting])
                    : adildata_identity_sql($connection, 'INSERT INTO edutech_settings (setting_key,setting_value) VALUES(?,?)', 'ss', [$setting, $value]);
                $statement->close();
            }
        }
        if (!$connection->commit()) throw new RuntimeException('Verification prices are temporarily unavailable.', 503);
    } catch (Throwable $error) { $connection->rollback(); throw $error; }
}

function adildata_identity_config($connection, bool $lockPrices = false): array {
    $statement = adildata_identity_sql($connection, "SELECT setting_key,setting_value FROM edutech_settings WHERE UPPER(setting_key) LIKE 'DOJA_%' OR LOWER(setting_key) IN ('nin_slip_pricing_version','nin_search_regular_price','nin_search_improve_price','nin_search_premium_price','nin_search_basic_price','bvn_verification_price','bvn_advance_verification_price') ORDER BY id" . ($lockPrices ? ' FOR UPDATE' : ''));
    $saved = [];
    foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $saved[strtoupper($row['setting_key'])] = trim($row['setting_value']);
    $statement->close();
    if (($saved['NIN_SLIP_PRICING_VERSION'] ?? '') !== '1') {
        if ($lockPrices) throw new RuntimeException('Verification prices changed. Please retry.', 503);
        adildata_identity_initialize_slip_prices($connection);
        return adildata_identity_config($connection);
    }
    $config = ['provider' => 'Dojah', 'base_url' => rtrim(adildata_env('DOJAH_BASE_URL', adildata_env('DOJA_BASE_URL', $saved['DOJA_BASE_URL'] ?? 'https://api.dojah.io/api')), '/'), 'api_key' => adildata_env('DOJAH_API_KEY', adildata_env('DOJA_API_KEY', $saved['DOJA_API_KEY'] ?? '')), 'app_id' => adildata_env('DOJAH_APP_ID', adildata_env('DOJA_APP_ID', $saved['DOJA_APP_ID'] ?? ''))];
    if (parse_url($config['base_url'], PHP_URL_PATH) === null || parse_url($config['base_url'], PHP_URL_PATH) === '') $config['base_url'] .= '/api';
    $config['services'] = [
        'nin_regular' => ['code' => 'nin_regular', 'kind' => 'nin', 'variant' => 'regular', 'slip_type' => 'regular', 'name' => 'Regular NIN Slip', 'path' => '/v1/kyc/nin/nin_slip', 'price' => $saved['NIN_SEARCH_REGULAR_PRICE'] ?? '', 'price_setting' => 'nin_search_regular_price'],
        'nin_improved' => ['code' => 'nin_improved', 'kind' => 'nin', 'variant' => 'improved', 'slip_type' => 'improved', 'name' => 'Improved NIN Slip', 'path' => '/v1/kyc/nin/nin_slip', 'price' => $saved['NIN_SEARCH_IMPROVE_PRICE'] ?? '', 'price_setting' => 'nin_search_improve_price'],
        'nin_premium' => ['code' => 'nin_premium', 'kind' => 'nin', 'variant' => 'premium', 'slip_type' => 'premium', 'name' => 'Premium NIN Slip', 'path' => '/v1/kyc/nin/nin_slip', 'price' => $saved['NIN_SEARCH_PREMIUM_PRICE'] ?? '', 'price_setting' => 'nin_search_premium_price'],
        'nin_basic' => ['code' => 'nin_basic', 'kind' => 'nin', 'variant' => 'basic', 'slip_type' => 'basic', 'name' => 'Basic NIN Slip', 'path' => \Adildata\NinSlipData::providerPath('basic'), 'price' => $saved['NIN_SEARCH_BASIC_PRICE'] ?? '', 'price_setting' => 'nin_search_basic_price'],
        'bvn_basic' => ['code' => 'bvn_basic', 'kind' => 'bvn', 'variant' => 'basic', 'name' => 'BVN lookup', 'path' => '/v1/kyc/bvn/full', 'price' => $saved['BVN_VERIFICATION_PRICE'] ?? ''],
        'bvn_advanced' => ['code' => 'bvn_advanced', 'kind' => 'bvn', 'variant' => 'advanced', 'name' => 'Advanced BVN lookup', 'path' => '/v1/kyc/bvn/advance', 'price' => $saved['BVN_ADVANCE_VERIFICATION_PRICE'] ?? ''],
    ];
    foreach ($config['services'] as &$service) {
        try { $service['price'] = adildata_monnify_money($service['price']); $service['configured'] = $config['api_key'] !== '' && $config['app_id'] !== ''; }
        catch (Throwable $error) { $service['price'] = null; $service['configured'] = false; }
    }
    unset($service);
    return $config;
}

function adildata_identity_services($connection): array {
    $config = adildata_identity_config($connection);
    return ['provider' => $config['provider'], 'currency' => 'NGN', 'default_slip_type' => 'regular', 'services' => array_map(fn($service) => ['code' => $service['code'], 'kind' => $service['kind'], 'variant' => $service['variant'], 'name' => $service['name'], 'price' => $service['price'] === null ? null : (float) $service['price'], 'configured' => $service['configured']] + ($service['kind'] === 'nin' ? ['slip_type' => $service['slip_type'], 'price_setting' => $service['price_setting']] : []), array_values($config['services']))];
}

function adildata_identity_key(): string {
    if (!function_exists('openssl_encrypt') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) throw new RuntimeException('Verification result storage is not available.', 503);
    $override = trim(adildata_env('IDENTITY_ENCRYPTION_KEY', ''));
    if ($override !== '') {
        if (!preg_match('/^[a-f0-9]{64}$/i', $override)) throw new RuntimeException('Verification result storage is not configured correctly.', 503);
        return hex2bin($override);
    }
    $file = adildata_env('IDENTITY_KEY_FILE', __DIR__ . '/identity-storage-key.php');
    $handle = @fopen($file, 'c+');
    if (!$handle || !flock($handle, LOCK_EX)) throw new RuntimeException('Verification result storage is not available.', 503);
    try {
        rewind($handle);
        $contents = stream_get_contents($handle);
        if ($contents === '') {
            $hex = bin2hex(random_bytes(32));
            $contents = "<?php\nhttp_response_code(404);\nreturn '" . $hex . "';\n";
            rewind($handle);
            if (fwrite($handle, $contents) !== strlen($contents) || !fflush($handle)) throw new RuntimeException('Verification result storage could not be prepared.', 503);
            @chmod($file, 0600);
        }
        if (!preg_match("/return '([a-f0-9]{64})';/", $contents, $matches)) throw new RuntimeException('Verification storage key is invalid.', 503);
        return hex2bin($matches[1]);
    } finally { flock($handle, LOCK_UN); fclose($handle); }
}

function adildata_identity_schema($connection): void {
    if (!$connection->query("CREATE TABLE IF NOT EXISTS identity_verifications (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,service VARCHAR(30) NOT NULL,request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,identifier_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,identifier_last4 CHAR(4) CHARACTER SET ascii NOT NULL,reference VARCHAR(50) NOT NULL,amount DECIMAL(14,2) NOT NULL,status ENUM('pending','success','failed') NOT NULL DEFAULT 'pending',encrypted_result LONGTEXT NULL,provider_http_code SMALLINT NULL,error_message VARCHAR(255) NULL,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,UNIQUE KEY uq_identity_request(user_id,request_hash),UNIQUE KEY uq_identity_reference(reference),INDEX idx_identity_owner(user_id,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) throw new RuntimeException('Verification storage could not be prepared.', 503);
}

function adildata_identity_row($connection, int $id, int $userId): array {
    $statement = adildata_identity_sql($connection, 'SELECT *,TIMESTAMPDIFF(SECOND,created_at,CURRENT_TIMESTAMP) AS age_seconds FROM identity_verifications WHERE id=? AND user_id=? LIMIT 1', 'ii', [$id, $userId]);
    $row = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!$row) throw new RuntimeException('Verification not found.', 404);
    return $row;
}

function adildata_identity_encrypt(array $value, array $row, string $key): string {
    $iv = random_bytes(12);
    $tag = '';
    $aad = $row['user_id'] . ':' . $row['id'] . ':' . $row['reference'];
    $json = json_encode($value, JSON_THROW_ON_ERROR);
    $cipher = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($cipher === false) throw new RuntimeException('Verification result could not be stored.', 503);
    return json_encode(['v' => 1, 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'data' => base64_encode($cipher)], JSON_THROW_ON_ERROR);
}

function adildata_identity_decrypt(array $row): array {
    $payload = json_decode($row['encrypted_result'] ?? '', true);
    if (!is_array($payload) || ($payload['v'] ?? 0) !== 1) throw new RuntimeException('Verification result could not be read.', 503);
    $iv = base64_decode($payload['iv'] ?? '', true); $tag = base64_decode($payload['tag'] ?? '', true); $cipher = base64_decode($payload['data'] ?? '', true);
    if ($iv === false || strlen($iv) !== 12 || $tag === false || strlen($tag) !== 16 || $cipher === false) throw new RuntimeException('Verification result could not be read.', 503);
    $aad = $row['user_id'] . ':' . $row['id'] . ':' . $row['reference'];
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', adildata_identity_key(), OPENSSL_RAW_DATA, $iv, $tag, $aad);
    $value = $plain === false ? null : json_decode($plain, true);
    if (!is_array($value)) throw new RuntimeException('Verification result could not be read.', 503);
    return $value;
}

function adildata_identity_summary(array $row): array {
    $result = ['verification_id' => (int) $row['id'], 'reference' => $row['reference'], 'service' => $row['service'], 'provider' => 'Dojah', 'status' => $row['status'], 'identifier' => '*******' . $row['identifier_last4'], 'price' => (float) $row['amount'], 'amount_charged' => $row['status'] === 'success' ? (float) $row['amount'] : 0, 'amount_reserved' => $row['status'] === 'pending' ? (float) $row['amount'] : 0, 'created_at' => $row['created_at'], 'provider_http_code' => $row['provider_http_code'] === null ? null : (int) $row['provider_http_code']];
    if (preg_match('/^nin_(regular|improved|premium|basic)$/', $row['service'], $matches)) $result['slip_type'] = $matches[1];
    return $result;
}

function adildata_identity_settle($connection, array $row, string $email, ?string $encrypted, ?int $http, string $message): array {
    if (!$connection->begin_transaction()) throw new RuntimeException('Verification storage is temporarily unavailable.', 503);
    try {
        $statement = adildata_identity_sql($connection, 'SELECT * FROM identity_verifications WHERE id=? AND user_id=? FOR UPDATE', 'ii', [(int) $row['id'], (int) $row['user_id']]);
        $current = $statement->get_result()->fetch_assoc(); $statement->close();
        if (!$current) throw new RuntimeException('Verification not found.', 404);
        if ($current['status'] !== 'pending') { $connection->rollback(); return adildata_identity_row($connection, (int) $row['id'], (int) $row['user_id']); }
        $row = $current;
        $success = $encrypted !== null;
        if (!$success) {
            $statement = adildata_identity_sql($connection, 'UPDATE wallet_tbl SET balance=balance+? WHERE user_id=? LIMIT 1', 'ss', [$row['amount'], $email]);
            $refunded = $statement->affected_rows === 1; $statement->close();
            if (!$refunded) throw new RuntimeException('The wallet refund could not be completed. Please contact support with your verification reference.', 503);
            $balance = adildata_data_balance($connection, $email);
            $statement = adildata_identity_sql($connection, "INSERT INTO wallet_history_tbl (trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'refund',1)", 'ssss', [$row['reference'] . '_refund', $email, $row['amount'], number_format($balance, 2, '.', '')]); $statement->close();
        }
        $statement = adildata_identity_sql($connection, 'UPDATE wallet_history_tbl SET status=1 WHERE trans_id=? AND email=?', 'ss', [$row['reference'], $email]); $statement->close();
        $description = json_encode(['verification_id' => (int) $row['id'], 'service' => $row['service'], 'status' => $success ? 'success' : 'failed', 'provider_http_code' => $http]);
        $statement = adildata_identity_sql($connection, 'UPDATE transactions_tbl SET status=?,response_description=? WHERE request_id=? AND email=?', 'isss', [$success ? 1 : 0, $description, $row['reference'], $email]); $statement->close();
        $statement = adildata_identity_sql($connection, 'UPDATE identity_verifications SET status=?,encrypted_result=?,provider_http_code=?,error_message=? WHERE id=? AND user_id=?', 'ssisii', [$success ? 'success' : 'failed', $encrypted, $http, $success ? null : substr($message, 0, 255), (int) $row['id'], (int) $row['user_id']]);
        $statement->close();
        if (!$connection->commit()) throw new RuntimeException('Verification storage is temporarily unavailable.', 503);
    } catch (Throwable $error) { $connection->rollback(); throw $error; }
    return adildata_identity_row($connection, (int) $row['id'], (int) $row['user_id']);
}

function adildata_identity_output($connection, array $row, array $user, bool $replayed = false): array {
    if ($row['status'] === 'pending' && (int) ($row['age_seconds'] ?? 0) >= 300) $row = adildata_identity_settle($connection, $row, $user['email'], null, null, 'Verification timed out. Your wallet was refunded.');
    $result = adildata_identity_summary($row) + ['success' => $row['status'] === 'success', 'pending' => $row['status'] === 'pending', 'replayed' => $replayed, 'balance' => adildata_data_balance($connection, $user['email']), 'message' => $row['status'] === 'success' ? 'Identity lookup successful' : ($row['status'] === 'pending' ? 'Verification is processing. Check its result before retrying.' : ($row['error_message'] ?? 'Verification failed.'))];
    if ($row['status'] === 'success') {
        $result['identity'] = adildata_identity_decrypt($row);
        if($result['identity']['kind']==='nin'){
            $result['provider_pdf_available']=!empty($result['identity']['nin_id']);
            if (isset($result['identity']['slip_type'])) $result['pdf_url']='downloadNinSlip.php?verification_id='.(int)$row['id'];
        }
        if($result['identity']['kind']==='bvn')$result['pdf_url']='downloadBvnSlip.php?verification_id='.(int)$row['id'];
        if(isset($result['pdf_url'])) $result['preview_url']=$result['pdf_url'].'&format=png';
    }
    return $result;
}

function adildata_identity_normalize(array $entity, string $kind, string $variant, string $identifier): array {
    if ($kind === 'nin' && $variant === 'basic') {
        $identity = \Adildata\NinSlipData::normalize($entity, $variant, $identifier, 'adildata_identity_qrcode');
        \Adildata\NinSlipRenderer::image($identity['photo']);
        return $identity;
    }
    $text = fn(array $names) => adildata_data_field($entity, $names);
    $returned = $text([$kind, strtoupper($kind)]);
    if (($kind==='nin'&&!\Adildata\DojahNinDocument::matchesNin($returned,$identifier))||($kind!=='nin'&&$returned!==''&&preg_replace('/[\s-]/','',$returned)!==$identifier)) throw new RuntimeException('The provider returned an unexpected identity record.', 502);
    $first = $text(['first_name', 'firstname', 'firstName']); $last = $text(['last_name', 'lastname', 'surname', 'lastName']); $middle = $text(['middle_name', 'middlename', 'middleName']);
    $full = $text(['full_name', 'fullname', 'fullName']);
    if ($first === '' && $last === '' && $full === '') throw new RuntimeException('The provider did not return a valid identity record.', 502);
    $gender = $text(['gender', 'sex']);
    $gender = ['m' => 'Male', 'male' => 'Male', 'f' => 'Female', 'female' => 'Female'][strtolower($gender)] ?? $gender;
    $result = ['kind' => $kind, 'variant' => $variant, $kind => $identifier, 'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last, 'full_name' => $full !== '' ? $full : trim(implode(' ', array_filter([$first, $middle, $last]))), 'gender' => $gender, 'date_of_birth' => $text(['date_of_birth', 'dateOfBirth', 'birthdate', 'dob']), 'phone_number' => $text(['phone_number1', 'phone_number', 'phoneNumber', 'mobile', 'telephoneno']), 'photo' => $text(['photo', 'image', 'photograph'])];
    if ($kind === 'nin' || $variant === 'advanced') {
        $result += ['email' => $text(['email']), 'address' => $text(['residence_address_line_1', 'residenceAddress', 'residential_address', 'residence_AdressLine1', 'residence_adressline', 'residence_address', 'residence_address_line1', 'address']), 'residence_lga' => $text(['lgaOfResidence', 'residence_lga', 'residenceLga']), 'residence_state' => $text(['stateOfResidence', 'residence_state', 'residenceState'])];
    }
    if ($kind === 'nin') {
        $result += [
            'slip_type' => $variant, 'type' => ucfirst($variant) . ' NIN Slip',
            'tracking_id' => $text(['tracking_id', 'trackingId', 'trackingid', 'trackingID']),
            'residence_adressline' => $result['address'],
            'signature' => $text(['signature']), 'nationality' => $text(['nationality', 'nationality_name']),
            'birth_state' => $text(['birth_state', 'birthstate']), 'birth_lga' => $text(['birth_lga', 'birthlga']),
            'state_of_origin' => $text(['state_of_origin', 'stateOfOrigin', 'self_origin_state']),
            'lga_of_origin' => $text(['lga_of_origin', 'lgaOfOrigin', 'self_origin_lga']),
            'marital_status' => $text(['marital_status', 'maritalstatus']),
        ];
        $required = ['nin', 'first_name', 'last_name', 'photo', 'date_of_birth'];
        if ($variant !== 'improved') $required[] = 'gender';
        foreach ($required as $field) if ($result[$field] === '') throw new RuntimeException('The provider returned incomplete NIN slip data. Your wallet was refunded.', 502);
        try{\Adildata\NinSlipRenderer::image($result['photo']);}catch(RuntimeException $error){throw new RuntimeException('The provider returned incomplete NIN slip data. Your wallet was refunded.',502);}
        $result+=\Adildata\DojahNinDocument::fromEntity($entity);
        $result['qr_data'] = array_intersect_key($result, array_flip(['nin', 'first_name', 'middle_name', 'last_name', 'date_of_birth', 'gender', 'tracking_id', 'residence_adressline', 'residence_lga', 'residence_state']));
        $result['qrcode'] = adildata_identity_qrcode(json_encode($result['qr_data'], JSON_THROW_ON_ERROR));
        $result['qr_source'] = 'backend';
        $result['issued_at'] = (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->format(DATE_ATOM);
    }
    if ($kind === 'bvn' && $variant === 'advanced') {
        $result += [
            'nin' => $text(['nin','NIN']),
            'enrollment_bank' => $text(['enrollment_bank','enrollmentBank']),
            'enrollment_branch' => $text(['enrollment_branch','enrollmentBranch']),
            'registration_date' => $text(['registration_date','registrationDate']),
        ];
    }
    return $result;
}

function adildata_identity_lookup($connection, array $user, array $input, string $kind): array {
    $identifier = preg_replace('/[\s-]/', '', adildata_data_field($input, [$kind, 'identifier']));
    if (!preg_match('/^\d{11}$/', $identifier) || $identifier === '00000000000') throw new RuntimeException(strtoupper($kind) . ' must contain 11 digits.', 400);
    $pin = adildata_data_field($input, ['pin']);
    if (!preg_match('/^[0-9]{4}$/D', $pin) || !hash_equals((string) ($user['pin'] ?? ''), md5($pin))) throw new RuntimeException('Invalid transaction PIN. Enter your 4-digit PIN.', 400);
    if (isset($input['variant']) && !is_string($input['variant'])) throw new RuntimeException('Invalid verification variant.', 400);
    $variant = strtolower(adildata_data_field($input, ['variant']) ?: 'basic');
    $variant = ['full' => 'basic', 'advance' => 'advanced'][$variant] ?? $variant;
    if (($kind === 'nin' && $variant !== 'basic') || !in_array($variant, ['basic', 'advanced'], true)) throw new RuntimeException('Unsupported verification variant.', 400);
    if ($kind === 'nin') {
        if (array_key_exists('slip_type', $input) && !is_string($input['slip_type'])) throw new RuntimeException('Invalid NIN slip type.', 400);
        $variant = array_key_exists('slip_type', $input) ? \Adildata\NinSlipData::canonicalType(strtolower(trim($input['slip_type']))) : 'regular';
        if (!isset(\Adildata\NinSlipData::PRICE_KEYS[$variant])) throw new RuntimeException('Select regular, improved, premium or basic for slip_type.', 400);
    } elseif (array_key_exists('slip_type', $input)) throw new RuntimeException('slip_type is only supported for NIN lookups.', 400);
    $configuration = adildata_identity_config($connection);
    $service = $configuration['services'][$kind . '_' . $variant];
    if (isset($input['request_id']) && !is_string($input['request_id'])) throw new RuntimeException('Invalid request ID.', 400);
    $request = trim($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? adildata_data_field($input, ['request_id']));
    if ($request === '') $request = bin2hex(random_bytes(16));
    if (strlen($request) > 128 || preg_match('/[\x00-\x1f]/', $request)) throw new RuntimeException('Invalid request ID.', 400);
    $key = adildata_identity_key();
    $fingerprint = hash_hmac('sha256', $kind . ':' . $variant . ':' . $identifier, $key);
    $requestHash = hash('sha256', $request);
    adildata_identity_schema($connection);
    $statement = adildata_identity_sql($connection, 'SELECT *,TIMESTAMPDIFF(SECOND,created_at,CURRENT_TIMESTAMP) AS age_seconds FROM identity_verifications WHERE user_id=? AND request_hash=? LIMIT 1', 'is', [(int) $user['id'], $requestHash]);
    $existing = $statement->get_result()->fetch_assoc(); $statement->close();
    if ($existing) {
        // Old NIN requests without slip_type keep their original result and debit.
        $legacy = $kind === 'nin' && !array_key_exists('slip_type', $input) && $existing['service'] === 'nin_basic';
        $expectedFingerprint = $legacy ? hash_hmac('sha256', 'nin:basic:' . $identifier, $key) : $fingerprint;
        if ((!$legacy && $existing['service'] !== $service['code']) || !hash_equals($existing['identifier_hash'], $expectedFingerprint)) throw new RuntimeException('This request ID was used for a different lookup.', 409);
        return adildata_identity_output($connection, $existing, $user, true) + ['request_id' => $request];
    }
    if (!$service['configured']) throw new RuntimeException('Identity verification is not configured. Please contact support.', 503);
    $host = parse_url($configuration['base_url'], PHP_URL_HOST); $scheme = parse_url($configuration['base_url'], PHP_URL_SCHEME);
    $local = adildata_env('DB_PROFILE', 'cpanel') === 'local' && $host === '127.0.0.1' && $scheme === 'http';
    if (!$local && ($scheme !== 'https' || $host !== 'api.dojah.io')) throw new RuntimeException('The identity provider address is not configured correctly.', 503);
    adildata_referral_prepare();
    adildata_monnify_schema($connection);
    $columns = $connection->query('SHOW COLUMNS FROM transactions_tbl');
    if (!$columns) throw new RuntimeException('Verification transaction storage is not ready.', 503);
    foreach ($columns->fetch_all(MYSQLI_ASSOC) as $column) {
        if (in_array($column['Field'], ['amount', 'real_amount'], true) && preg_match('/^(?:tinyint|smallint|mediumint|int|bigint|float|double)/i', $column['Type'])) {
            if (!$connection->query('ALTER TABLE transactions_tbl MODIFY `' . $column['Field'] . '` DECIMAL(14,2) NOT NULL DEFAULT 0.00')) throw new RuntimeException('Verification transaction storage is not ready.', 503);
        }
    }
    $reference = 'IDV_' . bin2hex(random_bytes(12));
    $price = $service['price']; $email = $user['email']; $userId = (int) $user['id']; $last4 = substr($identifier, -4);
    if (!$connection->begin_transaction()) throw new RuntimeException('Verification storage is temporarily unavailable.', 503);
    try {
        // Lock and re-read settings at the debit, rather than trusting a cached quote.
        $latestConfiguration = adildata_identity_config($connection, true);
        $service = $latestConfiguration['services'][$kind . '_' . $variant];
        if (!$service['configured']) throw new RuntimeException('Identity verification is not configured. Please contact support.', 503);
        $price = $service['price'];
        $statement = $connection->prepare("INSERT INTO identity_verifications (user_id,service,request_hash,identifier_hash,identifier_last4,reference,amount) VALUES(?,?,?,?,?,?,?)");
        if (!$statement) throw new RuntimeException('Verification storage is temporarily unavailable.', 503);
        $statement->bind_param('issssss', $userId, $service['code'], $requestHash, $fingerprint, $last4, $reference, $price);
        if (!$statement->execute()) {
            if ($statement->errno === 1062) { $connection->rollback(); $statement->close(); return adildata_identity_lookup($connection, $user, $input, $kind); }
            throw new RuntimeException('Verification storage is temporarily unavailable.', 503);
        }
        $id = (int) $statement->insert_id; $statement->close();
        $statement = adildata_identity_sql($connection, 'UPDATE wallet_tbl SET balance=balance-? WHERE user_id=? AND balance>=? LIMIT 1', 'sss', [$price, $email, $price]);
        $debited = $statement->affected_rows === 1; $statement->close();
        if (!$debited) throw new RuntimeException('Insufficient wallet balance.', 400);
        $balance = number_format(adildata_data_balance($connection, $email), 2, '.', '');
        $statement = adildata_identity_sql($connection, "INSERT INTO wallet_history_tbl (trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'debit',0)", 'ssss', [$reference, $email, $price, $balance]); $statement->close();
        $description = json_encode(['verification_id' => $id, 'service' => $service['code'], 'status' => 'pending']);
        $statement = adildata_identity_sql($connection, 'INSERT INTO transactions_tbl (unique_element,amount,real_amount,email,phone,request_id,product_name,response_description,status,is_bill,our_commission,referral_service) VALUES(?,?,?,?,?,?,?,?,0,1,0,?)', 'sssssssss', [$reference, $price, $price, $email, (string) ($user['phone'] ?? ''), $reference, $service['name'], $description,$kind]); $statement->close();
        if (!$connection->commit()) throw new RuntimeException('Verification storage is temporarily unavailable.', 503);
    } catch (Throwable $error) { $connection->rollback(); throw $error; }
    $row = adildata_identity_row($connection, $id, $userId);
    $encrypted = null; $http = null; $message = 'Verification failed. Your wallet was refunded.';
    try {
        $result = adildata_data_http($configuration['base_url'] . $service['path'] . '?' . $kind . '=' . urlencode($identifier), ['Accept: application/json', 'Authorization: ' . $configuration['api_key'], 'AppId: ' . $configuration['app_id']]);
        $http = $result['http_code']; $response = $result['response'];
        if ($result['error'] !== '' || $http < 200 || $http >= 300 || !is_array($response['entity'] ?? null)) {
            if ($http === 401 || $http === 403) $message = 'The identity provider rejected authorization. Your wallet was refunded.';
            elseif ($http === 404) $message = 'No identity record was found. Your wallet was refunded.';
            else $message = 'The identity provider could not complete the lookup. Your wallet was refunded.';
        } else {
            $identity = adildata_identity_normalize($response['entity'], $kind, $variant, $identifier);
            $encrypted = adildata_identity_encrypt($identity, $row, $key);
        }
    } catch (Throwable $error) { $message = $error->getMessage() === 'The provider returned incomplete NIN slip data. Your wallet was refunded.' ? $error->getMessage() : 'The identity provider did not return a usable record. Your wallet was refunded.'; }
    $row = adildata_identity_settle($connection, $row, $email, $encrypted, $http, $message);
    if ($row['status']==='success') {
        $statement=adildata_identity_sql($connection,'SELECT id FROM transactions_tbl WHERE request_id=? AND email=? LIMIT 1','ss',[$row['reference'],$email]);
        $purchase=$statement->get_result()->fetch_assoc();$statement->close();
        if ($purchase) adildata_referral_complete((int)$purchase['id']);
        if (is_file(__DIR__ . '/mobile-push.php')) {
            require_once __DIR__ . '/mobile-push.php';
            if (function_exists('adildata_notify_user')) {
                adildata_notify_user($connection, $email, strtoupper($kind) . ' Verification Complete', $service['name'] . ' is ready to view and download.', ['type' => $kind . '_verification', 'verification_id' => (string) $row['id']]);
            }
        }
    }
    return adildata_identity_output($connection, $row, $user) + ['request_id' => $request];
}

function adildata_identity_history($connection, array $user, int $limit = 20): array {
    adildata_identity_schema($connection);
    $statement = adildata_identity_sql($connection, 'SELECT * FROM identity_verifications WHERE user_id=? ORDER BY id DESC LIMIT ?', 'ii', [(int) $user['id'], max(1, min(100, $limit))]);
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC); $statement->close();
    return ['verifications' => array_map('adildata_identity_summary', $rows)];
}
