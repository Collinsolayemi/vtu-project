<?php

use Adildata\ServiceLedger;

function adildata_cable_provider(string $path, ?array $payload = null): array
{
    $base = rtrim(VTPASS_LINK, '/');
    $url = parse_url($base);
    if (($url['scheme'] ?? '') !== 'https' || !in_array($url['host'] ?? '', ['vtpass.com','www.vtpass.com','sandbox.vtpass.com'],true)
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
        throw new RuntimeException('Cable TV provider settings are unavailable.',503);
    }
    $curl = curl_init(preg_replace('~/api$~','',$base) . '/api/' . $path);
    $options = [CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','Authorization: Basic '.VTPASS_AUTH]];
    if ($payload !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload,JSON_THROW_ON_ERROR);
    }
    curl_setopt_array($curl,$options);
    $raw = curl_exec($curl);
    $http = (int) curl_getinfo($curl,CURLINFO_HTTP_CODE);
    curl_close($curl);
    $body = is_string($raw) ? json_decode($raw,true) : null;
    if ($http<200 || $http>=300 || !is_array($body)) throw new RuntimeException('The cable TV provider did not respond.',503);
    return $body;
}

function adildata_cable_plans(string $service): array
{
    require_once dirname(__DIR__) . '/lib/adildata/ServiceLedger.php';
    $reply = adildata_cable_provider('service-variations?serviceID=' . rawurlencode($service));
    $catalog = $reply['content'] ?? [];
    if (!is_array($catalog['variations'] ?? null)) throw new RuntimeException('Cable TV plans are unavailable.',503);
    $plans = [];
    $fee = trim((string) ($catalog['convinience_fee'] ?? $catalog['convenience_fee'] ?? '0'));
    foreach ($catalog['variations'] as $row) {
        $id = $row['variation_code'] ?? '';
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$id)) continue;
        $principal = ServiceLedger::amount($row['variation_amount'] ?? null);
        if (preg_match('/^([0-9]+(?:\.[0-9]{1,2})?)\s*%$/D',$fee,$parts)) {
            $extra = intdiv($principal * ServiceLedger::amount($parts[1],0,10000) + 9999,10000);
        } else {
            $extra = ServiceLedger::amount(trim(preg_replace('/^(?:NGN|N|₦)\s*/iu','',$fee)),0);
        }
        $plans[$id] = ['id'=>$id,'name'=>(string) ($row['name'] ?? $id),'amount'=>ServiceLedger::money($principal+$extra),
            'principal'=>ServiceLedger::money($principal)];
    }
    return $plans;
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
