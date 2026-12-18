<?php

namespace Adildata;

use RuntimeException;

require_once __DIR__ . '/ServiceLedger.php';
require_once __DIR__ . '/BankTransferProvider.php';

final class FlutterwaveTransfers implements BankTransferProvider
{
    private string $url;
    private string $key;

    public function __construct(private array $options)
    {
        $this->key = trim($options['key'] ?? '');
        $this->url = rtrim($options['url'] ?? 'https://api.flutterwave.com', '/');
        $url = parse_url($this->url);
        $loopback = ($options['local'] ?? false) && in_array($url['host'] ?? '', ['127.0.0.1','localhost'], true)
            && in_array($url['scheme'] ?? '', ['http','https'], true);
        if (!$loopback && ($this->url !== 'https://api.flutterwave.com' || (($options['local'] ?? false) && !str_starts_with($this->key,'FLWSECK_TEST')))) {
            throw new RuntimeException('Configure the transfer provider for this environment.',503);
        }
        if ($this->key === '' || preg_match('/\s/', $this->key)) throw new RuntimeException('Flutterwave transfers are unavailable.',503);
    }

    private function request(string $path, ?array $payload = null): ?array
    {
        $curl = curl_init($this->url . '/v3/' . $path);
        $options = [CURLOPT_HTTPHEADER=>['Authorization: Bearer ' . $this->key,'Content-Type: application/json','Accept: application/json'],
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
        if (!empty($this->options['ca'])) $options[CURLOPT_CAINFO] = $this->options['ca'];
        if ($payload !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload,JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($curl,$options);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl,CURLINFO_HTTP_CODE);
        curl_close($curl);
        $reply = is_string($raw) ? json_decode($raw,true) : null;
        return $status >= 200 && $status < 300 && ($reply['status'] ?? null) === 'success' && is_array($reply['data'] ?? null)
            ? $reply['data'] : null;
    }

    public function banks(): array
    {
        $data = $this->request('banks/NG');
        if ($data === null || !array_is_list($data)) throw new RuntimeException('The Nigerian bank list is unavailable.',503);
        return array_values(array_filter($data,fn($item)=>is_array($item)&&is_string($item['name'] ?? null)
            && preg_match('/^\d{3,9}$/D',(string) ($item['code'] ?? ''))));
    }

    public function resolve(string $bank, string $account): string
    {
        $data = $this->request('accounts/resolve',['account_number'=>$account,'account_bank'=>$bank]);
        $name = $data['account_name'] ?? '';
        if (!is_string($name) || trim($name)==='' || (string) ($data['account_number'] ?? '') !== $account) {
            throw new RuntimeException('The recipient account could not be verified.',422);
        }
        return ServiceLedger::text($name,'recipient account name',150);
    }

    public function fee(int $amount): int
    {
        $data = $this->request('transfers/fee?' . http_build_query(['currency'=>'NGN','amount'=>ServiceLedger::money($amount)]));
        foreach ($data ?? [] as $item) {
            if (($item['currency'] ?? null) !== 'NGN' || ($item['fee_type'] ?? 'value') !== 'value') continue;
            $value = $item['fee'] ?? null;
            if ((is_int($value) || is_float($value) || is_string($value)) && preg_match('/^(\d{1,8})(?:\.(\d{1,8}))?$/D',(string) $value,$parts)) {
                $fraction = str_pad($parts[2] ?? '', 2, '0');
                return (int) $parts[1]*100 + (int) substr($fraction,0,2) + (int) (trim(substr($fraction,2),'0') !== '');
            }
        }
        throw new RuntimeException('The transfer fee is unavailable.',503);
    }

    public function send(array $row): ?array
    {
        return $this->request('transfers',[
            'account_bank'=>$row['bank_code'],'account_number'=>$row['account_number'],'amount'=>(float) $row['principal'],
            'narration'=>$row['narration'],'currency'=>'NGN','debit_currency'=>'NGN','reference'=>$row['reference'],
        ]);
    }

    public function check(array $row): ?array
    {
        if ($row['provider_id'] !== '') return $this->request('transfers/' . rawurlencode($row['provider_id']));
        $data = $this->request('transfers?' . http_build_query(['reference'=>$row['reference']]));
        if ($data === null) return null;
        $matches = array_values(array_filter($data,fn($item)=>is_array($item)&&($item['reference'] ?? '')===$row['reference']));
        return count($matches)===1 ? $matches[0] : null;
    }
}
