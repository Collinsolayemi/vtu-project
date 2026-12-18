<?php
require_once __DIR__.'/referrals.php';
require_once __DIR__.'/vtpass.php';

function adildata_data_headers(): void {
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

function adildata_data_input(): array {
    $json = json_decode(file_get_contents('php://input'), true);
    return array_merge($_GET, $_POST, is_array($json) ? $json : []);
}

function adildata_data_field(array $input, array $names): string {
    foreach ($names as $name) {
        if (isset($input[$name]) && is_scalar($input[$name]) && trim((string) $input[$name]) !== '') {
            return trim((string) $input[$name]);
        }
    }
    return '';
}

function adildata_data_token(array $input): string {
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches)) return trim($matches[1]);
    return trim($_SERVER['HTTP_X_API_TOKEN'] ?? adildata_data_field($input, ['token']));
}

function adildata_data_service(string $network): string {
    $network = preg_replace('/-data$/', '', strtolower(trim($network)));
    $networks = ['mtn' => 'mtn', 'glo' => 'glo', 'airtel' => 'airtel', 'etisalat' => 'etisalat', '9mobile' => 'etisalat'];
    if (!isset($networks[$network])) throw new RuntimeException('Select a supported data network.', 400);
    return $networks[$network] . '-data';
}

function adildata_data_request_id(): string {
    // VTpass requires YYYYMMDDHHII in Africa/Lagos, followed by a unique suffix.
    $now = new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos'));
    return $now->format('YmdHi') . bin2hex(random_bytes(8));
}

function adildata_data_sql($connection, string $query, string $types = '', array $values = []) {
    $statement = $connection->prepare($query);
    if (!$statement || ($types !== '' && !$statement->bind_param($types, ...$values)) || !$statement->execute()) {
        throw new RuntimeException('The data transaction could not be saved. Please try again.', 503);
    }
    return $statement;
}

function adildata_data_balance($connection, string $email): float {
    $statement = adildata_data_sql($connection, 'SELECT balance FROM wallet_tbl WHERE user_id=? LIMIT 1', 's', [$email]);
    $wallet = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!$wallet) throw new RuntimeException('Wallet not found.', 400);
    return (float) $wallet['balance'];
}

function adildata_data_http(string $url, array $headers = [], ?array $payload = null): array {
    $handle = curl_init($url);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => $payload === null ? 15 : 30, CURLOPT_HTTPHEADER => $headers];
    $caBundle = adildata_env('CURL_CA_BUNDLE', (string) ini_get('curl.cainfo'));
    $localCa = dirname(__DIR__) . '/.local/data-ca.pem';
    if ($caBundle === '' && adildata_env('DB_PROFILE', 'cpanel') === 'local' && is_file($localCa)) $caBundle = $localCa;
    if ($caBundle !== '') $options[CURLOPT_CAINFO] = $caBundle;
    if ($payload !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload);
    }
    curl_setopt_array($handle, $options);
    $raw = curl_exec($handle);
    $error = curl_error($handle);
    $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return ['response' => is_array($decoded) ? $decoded : null, 'error' => $error, 'http_code' => $httpCode];
}

function adildata_data_message(?array $response, string $fallback): string {
    if ($response) {
        foreach (['api_response', 'message', 'response_description', 'detail', 'error', 'errors'] as $key) {
            $val = $response[$key] ?? null;
            if (is_string($val) && trim($val) !== '' && !ctype_digit(trim($val))) return trim($val);
            if (is_array($val) && !empty($val)) {
                $first = reset($val);
                if (is_string($first) && trim($first) !== '') return trim($first);
                if (is_array($first) && isset($first[0]) && is_string($first[0]) && trim($first[0]) !== '') return trim($first[0]);
            }
        }
    }
    return $fallback;
}

function adildata_vtpass_plans($connection, string $service, ?\Adildata\VtpassClient $client = null): array {
    $client ??= adildata_vtpass_client(adildata_vtpass_settings($connection));
    $response = $client->catalog($service);
    $plans = [];
    foreach ($response['content']['variations'] as $plan) {
        if (isset($plan['variation_code'], $plan['name'], $plan['variation_amount'])) $plans[] = ['plan_id' => (string) $plan['variation_code'], 'name' => (string) $plan['name'], 'amount' => $plan['variation_amount']];
    }
    return $plans;
}

function adildata_purchase_data($connection, array $user, array $input, bool $other = false): array {
    $number = adildata_data_field($input, ['number', 'phone', 'mobile_number', 'billersCode']);
    $pin = adildata_data_field($input, ['pin']);
    if ($number === '' || $pin === '') throw new RuntimeException('Phone number and PIN are required.', 400);
    $number = preg_replace('/[\s()-]+/', '', $number);
    if (preg_match('/^(?:\+?234)(\d{10})$/', $number, $matches)) $number = '0' . $matches[1];
    if (!preg_match('/^0\d{10}$/', $number)) throw new RuntimeException('Enter a valid Nigerian phone number.', 400);
    if ($pin !== 'fingerprint' && !hash_equals((string) ($user['pin'] ?? ''), md5($pin))) throw new RuntimeException('Invalid PIN.', 400);

    $requestId = adildata_data_request_id();
    $client = null;
    // Routing: numeric plan ids are local plans (SME / CG / Awoof ...) => Bardetech only.
    // VTpass variation codes (e.g. "mtn-10mb-100") => VTpass data bundle.
    if (!$other) {
        $candidateId = adildata_data_field($input, ['id', 'variation', 'variation_code', 'plan_id']);
        if (ctype_digit($candidateId) && (int) $candidateId > 0) {
            $other = true;
            $input['id'] = $candidateId;
        }
    }
    if ($other) {
        $hasRowId = isset($input['id']) && is_scalar($input['id']) && ctype_digit(trim((string) $input['id'])) && (int) $input['id'] > 0;
        $planId = adildata_data_field($input, ['id', 'plan_id']);
        if (!ctype_digit($planId) || (int) $planId < 1) throw new RuntimeException('Select a valid data plan.', 400);
        if ($hasRowId) {
            $statement = adildata_data_sql($connection, 'SELECT p.*, t.network_id AS type_network_id, a.api_name, a.api_url, a.api_key, a.secret FROM plans p INNER JOIN api_settings a ON a.id=p.api_id INNER JOIN plan_types t ON t.id=p.plan_type_id WHERE p.id=? AND LOWER(TRIM(a.api_name))=\'bardetech\' AND t.status=1 LIMIT 1', 'i', [(int) $planId]);
        } else {
            $statement = adildata_data_sql($connection, 'SELECT p.*, t.network_id AS type_network_id, a.api_name, a.api_url, a.api_key, a.secret FROM plans p INNER JOIN api_settings a ON a.id=p.api_id INNER JOIN plan_types t ON t.id=p.plan_type_id WHERE (p.id=? OR p.plan_id=?) AND LOWER(TRIM(a.api_name))=\'bardetech\' AND t.status=1 ORDER BY (p.id=?) DESC LIMIT 1', 'isi', [(int) $planId, $planId, (int) $planId]);
        }
        $provider = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!$provider) throw new RuntimeException('This data plan is unavailable. Refresh the plans and try again.', 400);
        $amount = (int) $provider['price'];
        $product = $provider['plan'];
        $url = trim((string) $provider['api_url']);
        $networkId = (int) (($provider['network_id'] ?? 0) ?: ($provider['type_network_id'] ?? 0));
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Token ' . trim((string) $provider['api_key'])];
        $payload = ['network' => $networkId, 'mobile_number' => $number, 'plan' => (int) $provider['plan_id'], 'Ported_number' => true];
    } else {
        $service = adildata_data_service(adildata_data_field($input, ['serviceID', 'network']));
        $variation = adildata_data_field($input, ['variation', 'variation_code', 'plan_id']);
        if ($variation === '') throw new RuntimeException('Select a data plan.', 400);
        $provider = adildata_vtpass_settings($connection);
        if (!$provider || trim((string)$provider['api_url']) === '') throw new RuntimeException('VTpass data service is not configured.', 503);
        $client = adildata_vtpass_client($provider);
        $client->requireMerchantKeys();
        $selected = null;
        foreach (adildata_vtpass_plans($connection, $service, $client) as $plan) {
            if ($plan['plan_id'] === $variation) { $selected = $plan; break; }
        }
        if (!$selected) throw new RuntimeException('This data plan is unavailable. Refresh the plans and try again.', 400);
        $price = (float) $selected['amount'];
        if (!is_finite($price) || $price <= 0 || floor($price) !== $price || $price > PHP_INT_MAX) throw new RuntimeException('This plan has an invalid price.', 502);
        $amount = (int) $price;
        $submitted = adildata_data_field($input, ['amount']);
        if ($submitted !== '' && (!is_numeric($submitted) || (float) $submitted !== $price)) throw new RuntimeException('This plan\'s price has changed. Refresh the data plans and try again.', 400);
        $product = $selected['name'];
        $payload = ['request_id' => $requestId, 'serviceID' => $service, 'billersCode' => $number, 'variation_code' => $variation, 'amount' => $amount, 'phone' => $number];
    }
    if ($amount <= 0 || empty($provider['api_url']) || empty($provider['api_key'])) throw new RuntimeException('This data plan is not configured correctly.', 503);
    $email = $user['email'];
    adildata_referral_prepare();
    // Reserve funds and save the transaction together, before contacting the provider.
    $connection->begin_transaction();
    try {
        $statement = adildata_data_sql($connection, 'UPDATE wallet_tbl SET balance=balance-? WHERE user_id=? AND balance>=? LIMIT 1', 'isi', [$amount, $email, $amount]);
        $debited = $statement->affected_rows === 1;
        $statement->close();
        if (!$debited) throw new RuntimeException('Insufficient wallet balance.', 400);
        $statement = adildata_data_sql($connection, "INSERT INTO transactions_tbl (unique_element,amount,real_amount,email,phone,request_id,product_name,response_description,status,is_bill,our_commission,referral_service) VALUES(?,?,?,?,?,?,?,NULL,0,1,0,'data')", 'siissss', [$number, $amount, $amount, $email, $number, $requestId, $product]);
        $transactionRow = $statement->insert_id;
        $statement->close();
        $connection->commit();
    } catch (Throwable $error) {
        $connection->rollback();
        throw $error;
    }

    $result = $client ? $client->post('pay', $payload) : adildata_data_http($url, $headers, $payload);
    $transportFailed = !empty($result['error']);
    $response = $result['response'];
    $success = false;
    if (!$transportFailed && $result['http_code'] >= 200 && $result['http_code'] < 300 && $response) {
        if (!$other) $success = \Adildata\VtpassClient::code($response) === '000';
        elseif (isset($response['Status'])) $success = in_array(strtolower((string) $response['Status']), ['successful', 'success'], true);
        elseif (isset($response['status'])) $success = in_array(strtolower((string) $response['status']), ['successful', 'success'], true);
        elseif (isset($response['code'])) $success = in_array(strtolower((string) $response['code']), ['200', 'success'], true);
    }
    $transactionId = (string) ($response['content']['transactions']['transactionId'] ?? $response['id'] ?? $response['transaction_id'] ?? '');
    $description = json_encode($response ?? ['message' => 'Could not get a valid response from the data provider.', 'http_code' => $result['http_code']]);
    if (!$success) {
        error_log(sprintf('[ADILDATA_DATA] provider=%s other=%d http=%d err=%s response=%s',
            $provider['api_name'] ?? '', $other ? 1 : 0, $result['http_code'] ?? 0, $result['error'] ?? '', is_string($description) ? substr($description, 0, 500) : ''));
    }
    $connection->begin_transaction();
    try {
        if (!$success) {
            // Add back this debit; preserve concurrent wallet credits or purchases.
            $statement = adildata_data_sql($connection, 'UPDATE wallet_tbl SET balance=balance+? WHERE user_id=? LIMIT 1', 'is', [$amount, $email]);
            $statement->close();
        }
        $statement = adildata_data_sql($connection, 'UPDATE transactions_tbl SET transaction_id=?, response_description=?, status=? WHERE id=? AND email=?', 'ssiis', [$transactionId, $description, $success ? 1 : 0, $transactionRow, $email]);
        $statement->close();
        $connection->commit();
    } catch (Throwable $error) {
        $connection->rollback();
        throw $error;
    }
    if ($success) {
        adildata_referral_complete((int)$transactionRow);
        if (is_file(__DIR__ . '/mobile-push.php')) {
            require_once __DIR__ . '/mobile-push.php';
            if (function_exists('adildata_notify_user')) {
                adildata_notify_user($connection, $email, 'Data Purchase Successful', $product . ' sent to ' . $number . '.', ['type' => 'data', 'request_id' => $requestId]);
            }
        }
    }
    $fallback = $transportFailed ? 'Could not reach the data provider. Your wallet was refunded.' : 'Data purchase failed. Your wallet was refunded.';
    return ['success' => $success, 'message' => $success ? 'Data purchase successful' : adildata_data_message($response, $fallback), 'balance' => adildata_data_balance($connection, $email), 'request_id' => $requestId, 'api_used' => $provider['api_name'], 'provider_code' => $response['code'] ?? $response['Status'] ?? $response['status'] ?? null, 'api_response' => $response];
}
