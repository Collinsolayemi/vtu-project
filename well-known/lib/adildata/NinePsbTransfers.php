<?php

namespace Adildata;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

require_once __DIR__ . '/BankTransferProvider.php';
require_once __DIR__ . '/ServiceLedger.php';

final class NinePsbTransfers implements BankTransferProvider
{
    private string $url;
    private string $source;
    private string $sourceName;
    private int $fee;
    private ?string $token = null;

    public function __construct(private array $options)
    {
        $this->url = rtrim(trim($options['url'] ?? ''), '/');
        $url = parse_url($this->url);
        $host = strtolower($url['host'] ?? '');
        $fixture = !empty($options['local']) && in_array($host, ['127.0.0.1','localhost'], true)
            && in_array($url['scheme'] ?? '', ['http','https'], true);
        $sandbox = !empty($options['local']) && ($url['scheme'] ?? '') === 'https'
            && str_ends_with($host, '.9psb.com.ng') && preg_match('/(?:^|[.-])(?:sandbox|uat|test|staging)(?:[.-]|$)/', $host);
        if (($options['mode'] ?? '') !== 'sandbox' || (!$fixture && !$sandbox)
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new RuntimeException('9PSB sandbox transfers are unavailable.', 503);
        }
        foreach (['username','password','clientId','clientSecret'] as $key) {
            if (!is_string($options[$key] ?? null) || trim($options[$key]) === '') {
                throw new RuntimeException('9PSB sandbox credentials are incomplete.', 503);
            }
        }
        $this->source = trim($options['source'] ?? '');
        $this->sourceName = trim($options['source_name'] ?? '');
        $fee = trim($options['fee'] ?? '');
        if (!preg_match('/^[0-9]{10}$/D', $this->source) || $this->sourceName === ''
            || !preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,2})?$/D', $fee)) {
            throw new RuntimeException('Configure the 9PSB sandbox funding wallet and fee.', 503);
        }
        $this->fee = ServiceLedger::amount($fee, 0);
    }

    public function sourceAccount(): string
    {
        return $this->source;
    }

    private function request(string $path, ?array $payload = null, ?string $token = null): ?array
    {
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
        $curl = curl_init($this->url . '/' . $path);
        $opts = [CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
        if (!empty($this->options['ca'])) $opts[CURLOPT_CAINFO] = $this->options['ca'];
        if ($payload !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($curl, $opts);
        $raw = curl_exec($curl);
        $http = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        return $http >= 200 && $http < 300 && is_array($json) ? $json : null;
    }

    private function token(): string
    {
        if ($this->token !== null) return $this->token;
        $response = $this->request('authenticate', array_intersect_key($this->options,
            array_flip(['username','password','clientId','clientSecret'])));
        $token = $response['accessToken'] ?? '';
        if (!is_string($token) || strlen($token) > 8192 || !preg_match('/^[!-~]+$/D', $token)) {
            throw new RuntimeException('9PSB sandbox authentication is unavailable.', 503);
        }
        return $this->token = $token;
    }

    private function data(string $path, ?array $payload = null): ?array
    {
        $response = $this->request($path, $payload, $this->token());
        return ($response['status'] ?? '') === 'SUCCESS' && is_array($response['data'] ?? null) ? $response['data'] : null;
    }

    public function banks(): array
    {
        $rows = $this->data('get_banks');
        if ($rows === null || !array_is_list($rows)) throw new RuntimeException('The 9PSB bank list is unavailable.', 503);
        $banks = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $code = (string) ($row['bankCode'] ?? $row['nibssBankCode'] ?? '');
            $name = $row['bankName'] ?? '';
            if (preg_match('/^[0-9]{3,9}$/D', $code) && is_string($name) && trim($name) !== '') {
                $banks[$code] = ['code'=>$code,'name'=>trim($name)];
            }
        }
        return array_values($banks);
    }

    public function resolve(string $bank, string $account): string
    {
        $data = $this->data('other_banks_enquiry', ['customer'=>['account'=>['number'=>$account],'bank'=>$bank]]);
        $returned = $data['customer']['account'] ?? [];
        $name = $data['accountName'] ?? $returned['name'] ?? '';
        if (!is_string($name) || trim($name) === ''
            || (string) ($data['accountNumber'] ?? $returned['number'] ?? $account) !== $account
            || (string) ($data['bankCode'] ?? $returned['bank'] ?? $bank) !== $bank) {
            throw new RuntimeException('The 9PSB recipient could not be verified.', 422);
        }
        return ServiceLedger::text($name, 'recipient account name', 150);
    }

    public function fee(int $amount): int
    {
        return $this->fee;
    }

    public function send(array $row): ?array
    {
        if ($row['provider_account'] !== $this->source) return null;
        $this->request('wallet_other_banks', [
            'transaction'=>['reference'=>$row['reference']],
            'order'=>['amount'=>$row['principal'],'currency'=>'NGN','description'=>$row['narration'],'country'=>'NG'],
            'customer'=>['account'=>['number'=>$row['account_number'],'bank'=>$row['bank_code'],'name'=>$row['account_name'],
                'senderaccountnumber'=>$row['provider_account'],'sendername'=>$this->sourceName]],
            'merchant'=>['isFee'=>false,'merchantFeeAccount'=>'0000000000','merchantFeeAmount'=>'0'],
            'transactionType'=>'INTRA_BANK','narration'=>$row['narration'],'merchantBearsFee'=>false,
        ], $this->token());
        // The submission envelope is not a verified transfer outcome.
        return null;
    }

    public function check(array $row): ?array
    {
        $date = new DateTimeImmutable($row['submitted_at'] ?? $row['created_at'], new DateTimeZone('Africa/Lagos'));
        $data = $this->data('wallet_requery', ['transactionId'=>$row['reference'],'amount'=>(float) $row['principal'],
            'transactionType'=>'INTRA_BANK','transactionDate'=>$date->format('Y-m-d'),'accountNo'=>$row['provider_account']]);
        if (!$data) return null;
        $status = match (strtoupper((string) ($data['transactionStatus'] ?? $data['status'] ?? ''))) {
            'SUCCESS', 'SUCCESSFUL' => 'SUCCESSFUL',
            'FAILED', 'REJECTED' => 'FAILED',
            'REVERSED' => 'REVERSED',
            default => 'PENDING',
        };
        if (isset($data['accountNo']) && (string) $data['accountNo'] !== $row['provider_account']) return null;
        return [
            'id'=>$row['reference'],
            'reference'=>$data['transactionId'] ?? $data['reference'] ?? null,
            'amount'=>$data['amount'] ?? null, 'currency'=>$data['currency'] ?? 'NGN',
            'bank_code'=>$data['destinationBankCode'] ?? $row['bank_code'],
            'account_number'=>$data['destinationAccountNumber'] ?? $row['account_number'],
            'status'=>$status,
        ];
    }
}
