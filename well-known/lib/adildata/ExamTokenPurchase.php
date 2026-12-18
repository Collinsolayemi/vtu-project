<?php

namespace Adildata;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/ExamVtpass.php';

final class ExamTokenPurchase
{
    private bool $ready = false;
    private const LEGACY_TITLES = [
        'WAEC', 'WAEC PIN', 'WAEC-REGISTRATION', 'WAEC-REGISTRATION PIN', 'WAEC Result Checker', 'WAEC Registration',
        'JAMB', 'JAMB PIN', 'NECO', 'NECO PIN', 'NABTEB', 'NABTEB PIN', 'NBAIS', 'NBAIS PIN',
    ];
    private const LEGACY_PRICES = ['waec' => 350000, 'neco' => 120000, 'nabteb' => 100000, 'nbais' => 100000, 'jamb' => 700000];

    public function __construct(private object $db, private array $options = [])
    {
    }

    private function query(string $sql, array $arguments = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($arguments);
        return $statement;
    }

    private function locked(string $key, callable $work)
    {
        $database = $this->query('SELECT DATABASE()')->fetchColumn();
        $lock = 'adildata_exam_' . substr(hash('sha256', $database . '|' . $key), 0, 48);
        if ((int) $this->query('SELECT GET_LOCK(?, 8)', [$lock])->fetchColumn() !== 1) {
            throw new RuntimeException('This exam purchase is being processed. Check it again shortly.', 409);
        }
        try {
            return $work();
        } finally {
            $this->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function atomic(callable $work)
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function prepare(): void
    {
        if ($this->ready) {
            return;
        }
        $this->locked('schema', function () {
            foreach (['wallet_tbl' => ['balance'], 'wallet_history_tbl' => ['trans_amount', 'available_balance'],
                'transactions_tbl' => ['amount', 'real_amount']] as $table => $columns) {
                foreach ($columns as $column) {
                    $type = $this->query('SELECT COLUMN_TYPE FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', [$table, $column])->fetchColumn();
                    if (!$type) {
                        throw new RuntimeException('Exam wallet storage is unavailable.', 503);
                    }
                    if (strtolower($type) !== 'decimal(14,2)') {
                        $this->db->exec("ALTER TABLE $table MODIFY $column DECIMAL(14,2) NOT NULL DEFAULT 0.00");
                    }
                }
            }
            $this->db->exec("CREATE TABLE IF NOT EXISTS save_pin_and_token_buy (
                id INT AUTO_INCREMENT PRIMARY KEY, pin VARCHAR(255) NOT NULL, serial_no VARCHAR(255) NULL,
                email VARCHAR(255) NOT NULL, trans_id VARCHAR(255) NOT NULL, status INT NOT NULL DEFAULT 1,
                date_buy TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, super_admin INT NOT NULL DEFAULT 1,
                INDEX exam_pin_owner(email, trans_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->db->exec("CREATE TABLE IF NOT EXISTS exam_token_orders (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, email VARCHAR(255) NOT NULL,
                client_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                wallet_id INT NOT NULL, transaction_row_id INT NOT NULL, debit_history_id INT NOT NULL,
                service VARCHAR(40) NOT NULL, package VARCHAR(60) NOT NULL, quantity INT NOT NULL,
                phone VARCHAR(20) NOT NULL, profile_id VARCHAR(30) NOT NULL, amount DECIMAL(14,2) NOT NULL,
                provider_api_id INT NOT NULL, provider_url VARCHAR(255) NOT NULL,
                status ENUM('reserved','submitted','pending','successful','refunded') NOT NULL DEFAULT 'reserved',
                provider_reference VARCHAR(120) NOT NULL DEFAULT '', provider_code VARCHAR(12) NOT NULL DEFAULT '',
                last_checked DATETIME NULL, not_found_count INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                submitted_at DATETIME NULL, UNIQUE KEY exam_client_key(user_id, client_key),
                UNIQUE KEY exam_transaction_row(transaction_row_id),
                INDEX exam_payload(user_id, payload_hash), INDEX exam_status(status, last_checked)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        });
        $this->ready = true;
    }

    private function provider(?array $order = null): array
    {
        $settings = $order
            ? $this->query("SELECT * FROM api_settings WHERE id=? AND LOWER(api_name)='vtpass'", [$order['provider_api_id']])->fetch(PDO::FETCH_ASSOC)
            : $this->query(VtpassClient::SETTINGS_QUERY)->fetch(PDO::FETCH_ASSOC);
        if (!$settings) {
            throw new RuntimeException('The exam provider is unavailable.', 503);
        }
        $provider = new ExamVtpass($settings, $this->options);
        if ($order && (new VtpassClient(['api_url' => $order['provider_url']], $this->options))->url() !== $provider->url()) {
            throw new RuntimeException('The original exam provider endpoint is needed to resolve this purchase.', 503);
        }
        return [$provider, (int) $settings['id']];
    }

    private static function field(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    private static function money(int $value): string
    {
        return sprintf('%d.%02d', intdiv($value, 100), $value % 100);
    }

    private static function service(array $input): string
    {
        $service = strtolower(self::field($input, 'service') ?: self::field($input, 'exam_type'));
        if (!isset(ExamVtpass::SERVICES[$service])) {
            throw new RuntimeException('Select a supported exam service.', 400);
        }
        return $service;
    }

    private static function profileId(array $input): string
    {
        $profile = self::field($input, 'profileId') ?: self::field($input, 'profile_id');
        if (!preg_match('/^[0-9]{10}$/D', $profile)) {
            throw new RuntimeException('Enter a 10-digit JAMB profile ID.', 400);
        }
        return $profile;
    }

    private static function package(array $packages, string $code, string $service): array
    {
        if (!$packages) {
            throw new RuntimeException('This examination has no available packages from the configured exam provider.', 503);
        }
        if ($code === '') {
            $default = ['waec' => 'waecdirect', 'jamb' => 'utme'][$service] ?? $service;
            $code = isset($packages[$default]) ? $default : (count($packages) === 1 ? array_key_first($packages) : '');
        }
        if (!isset($packages[$code])) {
            throw new RuntimeException('Select an available exam package.', 400);
        }
        return $packages[$code];
    }

    public function dispatch(array $user, array $input): array
    {
        $action = $input['action'] ?? 'purchase';
        if (in_array($action, ['purchase', 'catalog', 'verify'], true)
            && isset($input['provider']) && strtolower(self::field($input, 'provider')) !== 'vtpass') {
            throw new RuntimeException('This exam provider is unavailable.', 503);
        }
        return match ($action) {
            'purchase' => $this->purchase($user, $input),
            'catalog' => $this->catalog($input),
            'verify' => $this->verify($input),
            'status' => $this->status($user, self::field($input, 'request_id')),
            'history' => $this->history($user),
            default => throw new RuntimeException('Select purchase, catalog, verify, status or history.', 400),
        };
    }

    private function catalog(array $input): array
    {
        if (!isset($input['service']) && !isset($input['exam_type'])) {
            return ['success' => true, 'services' => ExamVtpass::SERVICES];
        }
        $service = self::service($input);
        [$provider] = $this->provider();
        $packages = [];
        foreach ($provider->catalog($service) as $package) {
            $packages[] = ['id' => $package['id'], 'name' => $package['name'], 'price' => self::money($package['price_cents'])];
        }
        return ['success' => true, 'service' => $service, 'packages' => $packages];
    }

    private function verify(array $input): array
    {
        if (self::service($input) !== 'jamb') {
            throw new RuntimeException('Profile verification applies to JAMB.', 400);
        }
        $profile = self::profileId($input);
        [$provider] = $this->provider();
        $package = self::package($provider->catalog('jamb'), self::field($input, 'package'), 'jamb');
        return ['success' => true, 'name' => $provider->verifyJamb($profile, $package['id'])];
    }

    private function wallet(array $order, bool $lock = false): array
    {
        $params = [$order['email']];
        $sql = 'SELECT id,balance FROM wallet_tbl WHERE user_id=?';
        if (isset($order['wallet_id'])) {
            $sql .= ' AND id=?';
            $params[] = $order['wallet_id'];
        }
        $rows = $this->query($sql . ($lock ? ' FOR UPDATE' : ''), $params)->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || ExamVtpass::cents($rows[0]['balance']) === null) {
            throw new RuntimeException('An active wallet is needed for exam purchases.', 503);
        }
        return $rows[0];
    }

    private function purchase(array $user, array $input): array
    {
        $service = self::service($input);
        $profile = $service === 'jamb' ? self::profileId($input) : '';
        $package = self::field($input, 'package') ?: (self::field($input, 'variation_code') ?: self::field($input, 'exam_plan'));
        $quantity = self::field($input, 'quantity') ?: (self::field($input, 'qty') ?: '1');
        if (!preg_match('/^(?:[1-9]|10)$/D', $quantity) || ($service === 'jamb' && $quantity !== '1')) {
            throw new RuntimeException('Select 1 to 10 tokens. JAMB requires one token per profile.', 400);
        }
        $phone = preg_replace('/[\s()-]+/', '', self::field($input, 'number') ?: (self::field($input, 'phone') ?: $user['phone']));
        $phone = preg_replace('/^\+?234(\d{10})$/D', '0$1', $phone);
        if (!preg_match('/^0\d{10}$/D', $phone)) {
            throw new RuntimeException('Enter a valid Nigerian phone number.', 400);
        }
        $pin = self::field($input, 'pin');
        $account = $this->query('SELECT * FROM users_tbl WHERE id=? AND email=? AND status=1', [$user['id'], $user['email']])->fetch(PDO::FETCH_ASSOC);
        $fingerprint = ($this->options['allow_fingerprint'] ?? false) && $pin === 'fingerprint'
            && $account && in_array(strtolower((string) $account['finger']), ['1','true'], true);
        $savedPin = (string) ($account['pin'] ?? '');
        $hasPin = $savedPin !== '' && ($savedPin !== md5('0000') || (string) ($account['has_pin'] ?? '') === '1');
        if (!$account || (!$fingerprint && (!$hasPin || !preg_match('/^\d{4}$/D', $pin) || !hash_equals($savedPin, md5($pin))))) {
            throw new RuntimeException('Invalid transaction PIN.', 400);
        }
        $key = self::field($input, 'idempotency_key') ?: self::field($input, 'request_id');
        if ($key !== '' && !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $key)) {
            throw new RuntimeException('Use a valid request_id or Idempotency-Key.', 400);
        }
        $fingerprint = hash('sha256', json_encode([$service, $package, $quantity, $phone, $profile], JSON_THROW_ON_ERROR));
        $this->prepare();
        [$order, $provider] = $this->locked('purchase|' . $user['id'] . '|' . ($key ?: $fingerprint), function () use ($user, $input, $service, $package, $profile, $phone, $quantity, $key, $fingerprint) {
            $existing = $key !== ''
                ? $this->query('SELECT * FROM exam_token_orders WHERE user_id=? AND client_key=?', [$user['id'], $key])->fetch(PDO::FETCH_ASSOC)
                : $this->query("SELECT * FROM exam_token_orders WHERE user_id=? AND payload_hash=? AND
                    (status IN ('reserved','submitted','pending') OR created_at>=NOW()-INTERVAL 1 MINUTE) ORDER BY id DESC LIMIT 1", [$user['id'], $fingerprint])->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ($existing['payload_hash'] !== $fingerprint) {
                    throw new RuntimeException('This request_id was already used for a different exam purchase.', 409);
                }
                return [$existing, null];
            }
            [$provider, $providerId] = $this->provider();
            $provider->requireMerchantKeys();
            $plan = self::package($provider->catalog($service), $package, $service);
            $amount = $plan['price_cents'] * (int) $quantity;
            $quote = array_key_exists('quoted_amount', $input)
                ? ExamVtpass::cents($input['quoted_amount'])
                : (self::LEGACY_PRICES[$service] ?? 0) * (int) $quantity;
            $confirmed = array_key_exists('quoted_amount', $input) ? $quote === $amount : $quote >= $amount;
            if (!$confirmed) {
                throw new RuntimeException('Confirm the current exam package total of NGN ' . self::money($amount) . ' before buying.', 409);
            }
            if ($service === 'jamb') {
                $provider->verifyJamb($profile, $plan['id']);
            }
            $reference = (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->format('YmdHi') . bin2hex(random_bytes(8));
            $order = $this->atomic(function () use ($user, $service, $plan, $profile, $phone, $quantity, $key, $fingerprint, $amount, $providerId, $provider, $reference) {
                $wallet = $this->wallet($user, true);
                $balance = ExamVtpass::cents($wallet['balance']);
                $price = self::money($amount);
                if ($balance < $amount || $this->query('UPDATE wallet_tbl SET balance=balance-? WHERE id=? AND user_id=? AND balance>=?', [$price, $wallet['id'], $user['email'], $price])->rowCount() !== 1) {
                    throw new RuntimeException('Insufficient wallet balance.', 400);
                }
                $receipt = json_encode(['exam_state' => 'pending', 'service' => $service, 'package' => $plan['id'], 'quantity' => (int) $quantity], JSON_THROW_ON_ERROR);
                $title = strtoupper($service) . ' PIN';
                $this->query("INSERT INTO transactions_tbl(unique_element,amount,real_amount,email,phone,transaction_id,request_id,product_name,response_description,status,is_bill,our_commission)
                    VALUES(?,?,?,?,?,'',?,?,?,0,1,0)", [$profile ?: $phone, $price, self::money($plan['base_cents'] * (int) $quantity), $user['email'], $phone, $reference, $title, $receipt]);
                $transactionId = $this->db->lastInsertId();
                $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'debit',1)",
                    [$reference, $user['email'], $price, self::money($balance - $amount)]);
                $debitId = $this->db->lastInsertId();
                $this->query('INSERT INTO exam_token_orders(user_id,email,client_key,payload_hash,request_id,wallet_id,transaction_row_id,debit_history_id,service,package,quantity,phone,profile_id,amount,provider_api_id,provider_url)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$user['id'], $user['email'], $key ?: 'legacy-' . bin2hex(random_bytes(12)), $fingerprint, $reference, $wallet['id'], $transactionId, $debitId, $service, $plan['id'], $quantity, $phone, $profile, $price, $providerId, $provider->url()]);
                return $this->row((int) $this->db->lastInsertId());
            });
            return [$order, $provider];
        });
        if ($provider === null) {
            return $this->result($this->row((int) $order['id']), true);
        }
        if ($this->query("UPDATE exam_token_orders SET status='submitted', submitted_at=NOW() WHERE id=? AND status='reserved'", [$order['id']])->rowCount() === 1) {
            try {
                $this->settle($order, $provider->buy($order));
            } catch (Throwable $error) {
                error_log('Exam settlement queued for reference ' . $order['request_id']);
            }
        }
        return $this->result($this->row((int) $order['id']));
    }

    private function row(int $id): array
    {
        return $this->query('SELECT * FROM exam_token_orders WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
    }

    private static function outcome(array $order, ?array $reply): array
    {
        $decision = ['state' => 'pending', 'pins' => [], 'reference' => '', 'code' => ''];
        if ($reply === null) {
            return $decision;
        }
        $reference = $reply['requestId'] ?? $reply['request_id'] ?? $order['request_id'];
        if (!is_scalar($reference) || (string) $reference !== $order['request_id']) {
            return $decision;
        }
        $content = $reply['content'] ?? null;
        $transaction = is_array($content) && is_array($content['transactions'] ?? null) ? $content['transactions'] : [];
        $decision['reference'] = substr(self::field($transaction, 'transactionId'), 0, 120);
        $decision['code'] = substr(self::field($reply, 'code'), 0, 12);
        $status = strtolower(self::field($transaction, 'status') ?: self::field($reply, 'status'));
        $failed = in_array($status, ['failed','failure','cancelled','canceled','refunded','reversed','declined'], true);
        $success = in_array($status, ['delivered','successful','success','completed'], true) && $decision['code'] === '000';
        $unfinished = in_array($status, ['pending','processing','initiated','submitted'], true);
        $pins = $success ? ExamVtpass::pins($reply) : [];
        if ($success && count($pins) === (int) $order['quantity']) {
            $decision['state'] = 'successful';
            $decision['pins'] = $pins;
        } elseif (!$success && !$unfinished && ($failed || in_array($decision['code'], ['010','011','012','013','016','017','018','021','022','023','024','025','026','027','028','030','031','032','034','035','040','085','087','091'], true))) {
            $decision['state'] = 'refunded';
        }
        return $decision;
    }

    private function settle(array $order, ?array $reply, bool $expiredReservation = false, bool $requery = false): void
    {
        $decision = self::outcome($order, $reply);
        $this->atomic(function () use ($order, $decision, $expiredReservation, $requery) {
            $current = $this->query('SELECT * FROM exam_token_orders WHERE id=? FOR UPDATE', [$order['id']])->fetch(PDO::FETCH_ASSOC);
            if (in_array($current['status'], ['successful','refunded'], true) || ($expiredReservation && $current['status'] !== 'reserved')) {
                return;
            }
            $status = $expiredReservation ? 'refunded' : $decision['state'];
            $notFound = $requery && $decision['code'] === '015' ? (int) $current['not_found_count'] + 1 : 0;
            if ($notFound >= 2 && $this->query('SELECT created_at<=NOW()-INTERVAL 2 MINUTE FROM exam_token_orders WHERE id=?', [$current['id']])->fetchColumn()) {
                $status = 'refunded';
            }
            if ($status !== 'pending') {
                $debit = $this->query("SELECT trans_amount FROM wallet_history_tbl WHERE id=? AND trans_id=? AND email=? AND wallet_status='debit' AND status=1 FOR UPDATE",
                    [$current['debit_history_id'], $current['request_id'], $current['email']])->fetchColumn();
                $transaction = $this->query('SELECT amount FROM transactions_tbl WHERE id=? AND email=? AND request_id=? FOR UPDATE',
                    [$current['transaction_row_id'], $current['email'], $current['request_id']])->fetchColumn();
                if ((string) $debit !== $current['amount'] || (string) $transaction !== $current['amount']) {
                    throw new RuntimeException('The original exam charge is needed to settle this purchase.', 503);
                }
            }
            if ($status === 'refunded') {
                $wallet = $this->wallet($current, true);
                $balance = ExamVtpass::cents($wallet['balance']) + ExamVtpass::cents($current['amount']);
                $this->query('UPDATE wallet_tbl SET balance=balance+? WHERE id=? AND user_id=?', [$current['amount'], $current['wallet_id'], $current['email']]);
                $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'Refund',1)",
                    ['EXAM_REFUND_' . $current['request_id'], $current['email'], $current['amount'], self::money($balance)]);
            } elseif ($status === 'successful') {
                foreach ($decision['pins'] as $pin) {
                    $this->query('INSERT INTO save_pin_and_token_buy(pin,serial_no,email,trans_id) VALUES(?,?,?,?)',
                        [$pin['Pin'], $pin['Serial'], $current['email'], $current['request_id']]);
                }
            }
            $receipt = json_encode(['exam_state' => $status, 'service' => $current['service'], 'package' => $current['package'],
                'quantity' => (int) $current['quantity'], 'provider_code' => $decision['code']], JSON_THROW_ON_ERROR);
            $this->query('UPDATE transactions_tbl SET transaction_id=?,response_description=?,status=? WHERE id=? AND email=?',
                [$decision['reference'], $receipt, ['pending' => 0, 'successful' => 1, 'refunded' => 2][$status], $current['transaction_row_id'], $current['email']]);
            $this->query('UPDATE exam_token_orders SET status=?,provider_reference=?,provider_code=?,not_found_count=?,last_checked=NOW() WHERE id=?',
                [$status, $decision['reference'], $decision['code'], $notFound, $current['id']]);
        });
    }

    private function savedPins(string $email, string $reference, string $legacyReference = ''): array
    {
        return $this->query("SELECT pin AS Pin,COALESCE(serial_no,'') AS Serial FROM save_pin_and_token_buy
            WHERE email=? AND status=1 AND (trans_id=? OR (trans_id=? AND trans_id<>'')) ORDER BY id",
            [$email, $reference, $legacyReference])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function result(array $order, bool $replayed = false, bool $includeBalance = true): array
    {
        $success = $order['status'] === 'successful';
        $refunded = $order['status'] === 'refunded';
        $pending = !$success && !$refunded;
        $pins = $success ? $this->savedPins($order['email'], $order['request_id']) : [];
        $result = [
            'success' => $success, 'pending' => $pending, 'refunded' => $refunded, 'status' => $pending ? 'pending' : $order['status'],
            'message' => $success ? 'Exam tokens are ready.' : ($refunded ? 'Exam purchase failed. Your wallet was refunded.' : 'Awaiting exam confirmation. Check this purchase before trying again.'),
            'request_id' => $order['request_id'], 'transaction_id' => $order['provider_reference'], 'provider_code' => $order['provider_code'],
            'service' => $order['service'], 'package' => $order['package'], 'quantity' => (int) $order['quantity'],
            'amount' => (float) $order['amount'], 'pins' => $pins, 'replayed' => $replayed, 'date' => $order['created_at'],
        ];
        if ($includeBalance) {
            $result['balance'] = (float) $this->wallet($order)['balance'];
            $result['api_response'] = [
                'code' => $order['provider_code'], 'requestId' => $order['request_id'], 'cards' => $pins,
                'content' => ['transactions' => ['transactionId' => $order['provider_reference'],
                    'status' => $success ? 'delivered' : ($pending ? 'pending' : 'failed'), 'cards' => $pins]],
            ];
        }
        return $result;
    }

    private function status(array $user, string $reference): array
    {
        if ($reference === '' || strlen($reference) > 255) {
            throw new RuntimeException('A valid exam request_id is required.', 400);
        }
        $this->prepare();
        $order = $this->query('SELECT * FROM exam_token_orders WHERE user_id=? AND email=? AND request_id=?',
            [$user['id'], $user['email'], $reference])->fetch(PDO::FETCH_ASSOC);
        if ($order) {
            $this->resolve((int) $order['id']);
            return $this->result($this->row((int) $order['id']), true);
        }
        $legacy = $this->legacy($user['email'], $reference);
        if (!$legacy) {
            throw new RuntimeException('Exam purchase not found.', 404);
        }
        return $legacy[0];
    }

    private function history(array $user): array
    {
        $this->prepare();
        $orders = $this->query('SELECT * FROM exam_token_orders WHERE user_id=? AND email=? ORDER BY id DESC LIMIT 50',
            [$user['id'], $user['email']])->fetchAll(PDO::FETCH_ASSOC);
        $results = array_map(fn(array $order) => $this->result($order, false, false), $orders);
        $results = array_merge($results, $this->legacy($user['email']));
        usort($results, fn(array $a, array $b) => strcmp($b['date'], $a['date']));
        return ['success' => true, 'purchases' => array_slice($results, 0, 50)];
    }

    private function legacy(string $email, ?string $reference = null): array
    {
        $titles = implode(',', array_fill(0, count(self::LEGACY_TITLES), '?'));
        $sql = "SELECT t.* FROM transactions_tbl t LEFT JOIN exam_token_orders e ON e.transaction_row_id=t.id
            WHERE t.email=? AND t.status=1 AND t.product_name IN ($titles) AND e.id IS NULL";
        $params = [$email, ...self::LEGACY_TITLES];
        if ($reference !== null) {
            $sql .= ' AND (t.request_id=? OR t.transaction_id=?)';
            array_push($params, $reference, $reference);
        }
        $results = [];
        foreach ($this->query($sql . ' ORDER BY t.id DESC LIMIT ' . ($reference === null ? '50' : '1'), $params)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pins = $this->savedPins($email, $row['request_id'], $row['transaction_id'] ?? '');
            if (!$pins) {
                $receipt = json_decode($row['response_description'] ?? '', true);
                $pins = is_array($receipt) ? ExamVtpass::pins($receipt) : [];
            }
            if ($pins) {
                $results[] = ['success' => true, 'pending' => false, 'refunded' => false, 'status' => 'successful',
                    'message' => 'Exam tokens are ready.', 'title' => $row['product_name'], 'request_id' => $row['request_id'],
                    'pins' => $pins, 'amount' => (float) $row['amount'], 'date' => $row['transaction_date']];
            }
        }
        return $results;
    }

    private function resolve(int $id): void
    {
        $this->locked('resolve|' . $id, function () use ($id) {
            $order = $this->row($id);
            if (in_array($order['status'], ['successful','refunded'], true)) {
                return;
            }
            if ($order['status'] === 'reserved') {
                if ($this->query('SELECT created_at<=NOW()-INTERVAL 2 MINUTE FROM exam_token_orders WHERE id=?', [$id])->fetchColumn()) {
                    $this->settle($order, null, true);
                }
                return;
            }
            $seconds = max(10, (int) ($this->options['timeout'] ?? 20) + 5);
            if (!$this->query('SELECT COALESCE(last_checked,submitted_at)<=TIMESTAMPADD(SECOND,?,NOW()) FROM exam_token_orders WHERE id=?', [-$seconds, $id])->fetchColumn()) {
                return;
            }
            [$provider] = $this->provider($order);
            $this->settle($order, $provider->requery($order['request_id']), false, true);
        });
    }

    public function reconcile(int $limit): array
    {
        $this->prepare();
        $limit = max(1, min(100, $limit));
        $ids = $this->query("SELECT id FROM exam_token_orders WHERE status IN ('reserved','submitted','pending')
            ORDER BY COALESCE(last_checked, submitted_at, created_at) LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
        $summary = ['successful' => 0, 'refunded' => 0, 'pending' => 0, 'errors' => 0];
        foreach ($ids as $id) {
            try {
                $this->resolve((int) $id);
                $state = $this->row((int) $id)['status'];
                $summary[array_key_exists($state, $summary) ? $state : 'pending']++;
            } catch (Throwable $error) {
                $summary['errors']++;
                error_log('Exam requery queued for order ' . (int) $id);
            }
        }
        return $summary;
    }
}
