<?php

namespace Adildata;

use RuntimeException;

require_once __DIR__ . '/VtpassClient.php';

final class ExamVtpass
{
    public const SERVICES = [
        'waec' => 'WAEC Result Checker',
        'waec-registration' => 'WAEC Registration',
        'jamb' => 'JAMB',
        'neco' => 'NECO Result Checker',
        'nabteb' => 'NABTEB Result Checker',
        'nbais' => 'NBAIS Result Checker',
    ];

    private VtpassClient $client;

    public function __construct(array $settings, array $options)
    {
        $this->client = new VtpassClient($settings, $options);
    }

    public function url(): string
    {
        return $this->client->url();
    }

    public function requireMerchantKeys(): void
    {
        $this->client->requireMerchantKeys();
    }

    public function catalog(string $service): array
    {
        $reply = $this->client->catalog($service, true);
        if (VtpassClient::code($reply) === '011') {
            return [];
        }
        $content = $reply['content'] ?? [];
        $fee = trim((string) ($content['convinience_fee'] ?? $content['convenience_fee'] ?? '0'));
        $packages = [];
        foreach (($content['variations'] ?? []) as $row) {
            if (!is_array($row) || !preg_match('/^[a-zA-Z0-9_-]{1,60}$/D', (string) ($row['variation_code'] ?? ''))) {
                continue;
            }
            $price = self::cents($row['variation_amount'] ?? null);
            if ($price === null || $price <= 0) {
                continue;
            }
            $code = (string) $row['variation_code'];
            if (preg_match('/^(\d+(?:\.\d{1,2})?)\s*%$/D', $fee, $match)) {
                $rate = self::cents($match[1]);
                if ($rate === null || $rate > 10000) {
                    throw new RuntimeException('The exam package fee is unavailable.', 503);
                }
                $surcharge = intdiv($price * $rate + 5000, 10000);
            } else {
                $surcharge = self::cents(trim(preg_replace('/^(?:NGN|N|₦)\s*/iu', '', $fee)));
                if ($surcharge === null) {
                    throw new RuntimeException('The exam package fee is unavailable.', 503);
                }
            }
            $packages[$code] = [
                'id' => $code, 'name' => (string) ($row['name'] ?? $code),
                'base_cents' => $price, 'price_cents' => $price + $surcharge,
            ];
        }
        return $packages;
    }

    public function verifyJamb(string $profileId, string $package): string
    {
        $reply = $this->client->verify(['billersCode' => $profileId, 'serviceID' => 'jamb', 'type' => $package]);
        $name = $reply['content']['Customer_Name'] ?? null;
        if (VtpassClient::code($reply) !== '000' || !is_string($name) || trim($name) === '') {
            throw new RuntimeException('VTpass could not verify that JAMB profile ID.', 422);
        }
        return trim($name);
    }

    public function buy(array $order): ?array
    {
        $payload = [
            'request_id' => $order['request_id'], 'serviceID' => $order['service'],
            'variation_code' => $order['package'], 'phone' => $order['phone'],
        ];
        if ($order['service'] === 'jamb') {
            $payload['billersCode'] = $order['profile_id'];
        } else {
            $payload['quantity'] = (int) $order['quantity'];
        }
        return $this->request('pay', $payload);
    }

    public function requery(string $reference): ?array
    {
        return $this->request('requery', ['request_id' => $reference]);
    }

    private function request(string $path, array $payload): ?array
    {
        $result = $this->client->post($path, $payload);
        return $result['error'] === null && $result['http_code'] >= 200 && $result['http_code'] < 300
            ? $result['response'] : null;
    }

    public static function cents($value): ?int
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/D', (string) $value, $match)) {
            return null;
        }
        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }

    public static function pins(array $reply): array
    {
        $transaction = $reply['content']['transactions'] ?? [];
        foreach ([$reply['cards'] ?? null, $reply['tokens'] ?? null, $transaction['cards'] ?? null, $transaction['tokens'] ?? null] as $list) {
            if (!is_array($list) || !$list || !array_is_list($list)) {
                continue;
            }
            $pins = [];
            foreach ($list as $card) {
                $pin = self::pinValue(is_array($card) ? ($card['Pin'] ?? $card['pin'] ?? $card['token'] ?? null) : $card);
                $serial = is_array($card) ? self::pinValue($card['Serial'] ?? $card['serial'] ?? $card['serial_no'] ?? null) : '';
                if ($pin !== '') {
                    $pins[$pin . '|' . $serial] = ['Pin' => $pin, 'Serial' => $serial];
                }
            }
            if ($pins) {
                return array_values($pins);
            }
        }
        foreach ([$reply['purchased_code'] ?? null, $reply['Pin'] ?? null, $transaction['purchased_code'] ?? null] as $value) {
            if (!is_string($value) && !is_int($value)) {
                continue;
            }
            $raw = trim((string) $value);
            if (preg_match('/^Serial\s*(?:No\.?|Number)\s*:\s*([^,;]+)[,;]\s*PIN\s*:\s*(.+)$/iD', $raw, $match)) {
                $pin = self::pinValue($match[2]);
                $serial = self::pinValue($match[1]);
            } else {
                $pin = self::pinValue(preg_replace('/^PIN\s*:\s*/i', '', $raw));
                $serial = '';
            }
            if ($pin !== '') {
                return [['Pin' => $pin, 'Serial' => $serial]];
            }
        }
        return [];
    }

    private static function pinValue($value): string
    {
        $value = is_string($value) || is_int($value) ? trim((string) $value) : '';
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9 -]{3,159}$/D', $value) ? $value : '';
    }
}
