<?php

use Adildata\ServiceLedger;

require_once __DIR__ . '/vtpass.inc.php';
require_once __DIR__ . '/bardetech-catalog.inc.php';

function adildata_cable_active_vtu(): ?array
{
    try {
        $stmt = \EduTech\DB\Conn::instance()->query(
            "SELECT * FROM api_settings WHERE is_active = 1 ORDER BY FIELD(LOWER(TRIM(api_name)), 'bardetech', 'datastation', 'husmodata', 'vtpass'), id ASC LIMIT 1"
        );
        $row = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : null;
        if ($row && strtolower(trim((string) ($row['api_name'] ?? ''))) !== 'vtpass') {
            return $row;
        }
    } catch (\Throwable $e) {
    }
    return null;
}

function adildata_cable_provider(string $operation, array $payload): array
{
    $vtu = adildata_cable_active_vtu();
    if ($vtu && strtolower((string) ($payload['serviceID'] ?? '')) !== 'showmax') {
        $apiUrl = trim((string) ($vtu['api_url'] ?? ''));
        $apiKey = trim((string) ($vtu['api_key'] ?? ''));
        if ($operation === 'merchant-verify') {
            $url = (preg_match('~/api/data/?$~i', $apiUrl)
                ? preg_replace('~/api/data/?$~i', '/api/validateiuc/', $apiUrl)
                : rtrim($apiUrl, '/') . '/api/validateiuc/')
                . '?' . http_build_query([
                    'smart_card_number' => $payload['billersCode'] ?? '',
                    'cablename' => strtoupper((string) ($payload['serviceID'] ?? '')),
                ]);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Token ' . $apiKey],
            ]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $name = $decoded['name'] ?? $decoded['Customer_Name'] ?? $decoded['customer_name'] ?? '';
            if ($code >= 200 && $code < 300 && is_array($decoded) && is_string($name) && trim($name) !== '' && empty($decoded['invalid'])) {
                return ['code' => '000', 'content' => ['Customer_Name' => trim($name)]];
            }
            return ['code' => '999', 'content' => ['error' => $decoded['name'] ?? 'Invalid IUC/Smartcard']];
        }
        if ($operation === 'pay') {
            $cableMap = ['gotv' => 1, 'dstv' => 2, 'startimes' => 3];
            $sid = strtolower(trim((string) ($payload['serviceID'] ?? '')));
            $cableUrl = preg_match('~/api/data/?$~i', $apiUrl)
                ? preg_replace('~/api/data/?$~i', '/api/cablesub/', $apiUrl)
                : rtrim($apiUrl, '/') . '/api/cablesub/';
            $body = [
                'cablename' => $cableMap[$sid] ?? 1,
                'cableplan' => ctype_digit((string) ($payload['variation_code'] ?? '')) ? (int) $payload['variation_code'] : ($payload['variation_code'] ?? ''),
                'smart_card_number' => $payload['billersCode'] ?? '',
            ];
            $ch = curl_init($cableUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($body),
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Token ' . $apiKey],
            ]);
            $raw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            if (function_exists('adildata_server_log')) {
                adildata_server_log('VTU_CABLE_TV', 'Provider response', ['url' => $cableUrl, 'http' => $httpCode, 'err' => $curlErr, 'response' => (string) $raw]);
            }
            if ($curlErr !== '' || $httpCode < 200 || $httpCode >= 300) {
                throw new RuntimeException('The cable TV provider did not respond.', 502);
            }
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($decoded)) {
                throw new RuntimeException('The cable TV provider did not respond.', 502);
            }
            $ok = isset($decoded['Status']) && in_array(strtolower((string) $decoded['Status']), ['successful', 'success'], true);
            return [
                'code' => $ok ? '000' : '999',
                'requestId' => $payload['request_id'] ?? '',
                'content' => ['transactions' => ['status' => $ok ? 'delivered' : 'failed']],
            ];
        }
        return ['code' => '000', 'requestId' => $payload['request_id'] ?? '', 'content' => ['transactions' => ['status' => 'pending']]];
    }

    $provider = adildata_web_vtpass();
    if ($operation === 'merchant-verify') {
        return $provider->verify($payload);
    }
    $result = $provider->post($operation, $payload);
    if ($result['error'] !== null || $result['http_code'] < 200 || $result['http_code'] >= 300 || $result['response'] === null) {
        throw new RuntimeException('The cable TV provider did not respond.', 502);
    }
    return $result['response'];
}

function adildata_cable_plans(string $service): array
{
    $vtu = adildata_cable_active_vtu();
    if ($vtu && strtolower(trim($service)) !== 'showmax') {
        $plans = adildata_bardetech_cable_plans((string) ($vtu['api_url'] ?? ''), (string) ($vtu['api_key'] ?? ''), $service);
        if (!empty($plans)) {
            return $plans;
        }
    }
    return adildata_web_vtpass_priced_catalog($service);
}

function adildata_cable_reference(): string
{
    return (new DateTimeImmutable('now',new DateTimeZone('Africa/Lagos')))->format('YmdHi') . '-TV-' . bin2hex(random_bytes(10));
}

function adildata_cable_purchase(object $user, string $service, array $input): array
{
    $ledger = adildata_restored_ledger();
    $ledger->prepare();
    $account = ['id'=>(int) $user->id,'email'=>$user->email];
    $number = $input['number'] ?? null;
    $plan = $input['plan'] ?? null;
    $reference = $input['reference'] ?? null;
    if (!is_string($number) || !preg_match('/^[0-9]{6,16}$/D',$number)
        || !is_string($plan) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$plan)
        || !is_string($reference) || !preg_match('/^[0-9]{12}-TV-[a-f0-9]{20}$/D',$reference)) {
        throw new RuntimeException('Enter a valid plan, account number and transfer reference.',400);
    }
    $amount = ServiceLedger::amount($input['amount'] ?? null);
    $fingerprint = hash('sha256',json_encode([$service,$plan,$number,$amount],JSON_THROW_ON_ERROR));
    $pin = $input['pin'] ?? null;
    $ledger->purchaser($account,$pin);
    $find = fn(bool $lock = false) => $ledger->query("SELECT id,amount,status,response_description FROM transactions_tbl
        WHERE request_id=? AND email=? AND product_name='Cable TV subscription'".($lock?' FOR UPDATE':''),
        [$reference,$account['email']])->fetch(PDO::FETCH_ASSOC);
    $row = $find();
    $fresh = false;
    $quoted = null;
    if (!$row) {
        $quoted = adildata_cable_plans($service)[$plan] ?? null;
        if (!$quoted || $quoted['amount'] !== ServiceLedger::money($amount)) {
            throw new RuntimeException('The cable TV price changed. Reload the available plans.',409);
        }
        [$row,$fresh] = $ledger->atomic(function () use ($ledger,$account,$pin,$find,$amount,$reference,$fingerprint,$number) {
            $ledger->purchaser($account,$pin,true);
            $existing = $find(true);
            if ($existing) return [$existing,false];
            $payment = $ledger->debit($account,$amount,$reference,'Cable TV subscription','pending',$number);
            $receipt = ['service_status'=>'pending','request_hash'=>$fingerprint,'wallet_id'=>$payment['wallet_id']];
            $ledger->query('UPDATE transactions_tbl SET response_description=? WHERE id=?',[json_encode($receipt),$payment['id']]);
            return [$find(true),true];
        });
    }
    $details = json_decode($row['response_description'],true);
    if (!hash_equals((string) ($details['request_hash'] ?? ''),$fingerprint)) {
        throw new RuntimeException('This reference already belongs to a different purchase.',409);
    }
    if ((int) $row['status'] === 0) {
        try {
            $payload = ['request_id'=>$reference];
            if ($fresh) {
                $payload += ['serviceID'=>$service,'billersCode'=>$number,'variation_code'=>$plan,'phone'=>(string) $user->phone,
                    'amount'=>$quoted['principal']];
                if ($service!=='showmax') $payload['subscription_type'] = 'change';
            }
            $reply = adildata_cable_provider($fresh?'pay':'requery',$payload);
            $state = strtolower((string) ($reply['content']['transactions']['status'] ?? ''));
            if (($reply['requestId'] ?? '') === $reference &&
                (($state==='delivered' && (string) ($reply['code'] ?? '')==='000') || in_array($state,['failed','reversed'],true))) {
                $ledger->atomic(function () use ($ledger,$find,$reference,$account,$details,$state) {
                    $current = $find(true);
                    if ((int) $current['status']!==0) return;
                    $order = ['reference'=>$reference,'email'=>$account['email'],'amount'=>$current['amount'],
                        'transaction_row_id'=>$current['id'],'wallet_id'=>$details['wallet_id']];
                    $details['service_status'] = $state==='delivered'?'delivered':'refunded';
                    if ($state==='delivered') $ledger->updateTransaction($order,'delivered');
                    else $ledger->refund($order,'refunded');
                    $ledger->query('UPDATE transactions_tbl SET response_description=? WHERE id=?',[json_encode($details),$current['id']]);
                });
            }
        } catch (Throwable $error) {
            error_log('Cable TV status pending for ' . $reference);
        }
    }
    return match ((int) $find()['status']) {
        1 => ['status'=>'success','msg'=>'Cable TV subscription delivered.','next_reference'=>adildata_cable_reference()],
        2 => ['status'=>'failed','msg'=>'The subscription failed and your wallet was refunded.','next_reference'=>adildata_cable_reference()],
        default => ['status'=>'pending','msg'=>'Payment status is pending. Keep this reference to check it again. ' . $reference],
    };
}
