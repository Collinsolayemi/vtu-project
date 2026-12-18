<?php

namespace Adildata;

use RuntimeException;

final class VtpassClient
{
    public const SETTINGS_QUERY = "SELECT * FROM api_settings WHERE LOWER(TRIM(api_name))='vtpass' ORDER BY is_active DESC, id LIMIT 1";
    public const TV_SERVICES = ['dstv', 'gotv', 'startimes', 'showmax'];
    public const ELECTRICITY_SERVICES = ['ikeja-electric', 'eko-electric', 'kano-electric', 'abuja-electric',
        'jos-electric', 'ibadan-electric', 'kaduna-electric', 'portharcourt-electric', 'benin-electric', 'enugu-electric',
        'aba-electric', 'yola-electric'];

    private string $base;

    public function __construct(private array $settings, private array $options = [])
    {
        $url = trim((string) ($settings['api_url'] ?? 'https://vtpass.com'));
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $scheme = strtolower($parts['scheme'] ?? '');
        $local = ($options['local'] ?? false) && in_array($host, ['localhost', '127.0.0.1'], true);
        $port = $parts['port'] ?? null;
        $path = rtrim($parts['path'] ?? '', '/');
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !preg_match('~^(?:/api(?:/(?:pay|requery|merchant-verify|service-variations|services|balance))?)?$~iD', $path)
            || ($local ? !in_array($scheme, ['http', 'https'], true)
                : ($scheme !== 'https' || !in_array($host, ['vtpass.com', 'www.vtpass.com', 'sandbox.vtpass.com'], true)
                    || ($port !== null && $port !== 443)))) {
            throw new RuntimeException('The VTPass endpoint is not configured correctly.', 503);
        }
        $this->base = $scheme . '://' . $host . ($local && $port !== null ? ':' . $port : '');
    }

    public function url(): string
    {
        return $this->base;
    }

    public function requireMerchantKeys(): void
    {
        foreach (['api_key', 'secret'] as $key) {
            $value = trim((string) ($this->settings[$key] ?? ''));
            if ($value === '' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new RuntimeException('The VTPass merchant keys are not configured.', 503);
            }
        }
    }

    public static function code(array $response): string
    {
        foreach (['code', 'response_code', 'response_description'] as $field) {
            $value = $response[$field] ?? null;
            if ((is_string($value) || is_int($value)) && preg_match('/^[0-9]{1,3}$/D', trim((string) $value))) {
                return str_pad(trim((string) $value), 3, '0', STR_PAD_LEFT);
            }
        }
        return '';
    }

    public function catalog(string $service, bool $allowUnavailable = false): array
    {
        if (!preg_match('/^[a-z0-9-]{1,60}$/D', $service)) {
            throw new RuntimeException('Select a valid VTPass service.', 400);
        }
        $response = $this->json($this->request('service-variations?' . http_build_query(['serviceID' => $service])));
        $code = self::code($response);
        if ($allowUnavailable && $code === '011') {
            return $response;
        }
        if ($code !== '000' || !is_array($response['content']['variations'] ?? null)) {
            throw new RuntimeException('VTPass could not provide the plans for this service.', 502);
        }
        $response['response_description'] = '000';
        return $response;
    }

    public function services(string $category): array
    {
        if (!in_array($category, ['airtime', 'data', 'tv-subscription', 'electricity-bill'], true)) {
            throw new RuntimeException('Select a valid VTPass service category.', 400);
        }
        $response = $this->json($this->request('services?' . http_build_query(['identifier' => $category])));
        if (self::code($response) !== '000' || !is_array($response['content'] ?? null)) {
            throw new RuntimeException('VTPass could not provide the services for this category.', 502);
        }
        return $response;
    }

    public function verify(array $payload): array
    {
        return $this->json($this->post('merchant-verify', $payload));
    }

    public function post(string $operation, array $payload): array
    {
        if (!in_array($operation, ['merchant-verify', 'pay', 'requery'], true)) {
            throw new RuntimeException('Unsupported VTPass operation.', 400);
        }
        $this->requireMerchantKeys();
        return $this->request($operation, $payload);
    }

    private function json(array $result): array
    {
        if (in_array($result['http_code'], [401, 403], true)) {
            throw new RuntimeException('VTPass denied access. Check the merchant keys and product access.', 502);
        }
        if ($result['error'] !== null || $result['http_code'] < 200 || $result['http_code'] >= 300
            || !is_array($result['response'])) {
            throw new RuntimeException('VTPass did not return a usable response. Please try again.', 502);
        }
        return $result['response'];
    }

    private function request(string $path, ?array $payload = null): array
    {
        // VTPass publishes service and variation lists without merchant credentials.
        $headers = ['Accept: application/json'];
        $timeout = max(1, min(60, (int) ($this->options['timeout'] ?? 20)));
        $handle = curl_init($this->base . '/api/' . $path);
        $options = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout), CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'api-key: ' . trim($this->settings['api_key']);
            $headers[] = 'secret-key: ' . trim($this->settings['secret']);
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        if (!empty($this->options['ca_file'])) {
            $options[CURLOPT_CAINFO] = $this->options['ca_file'];
        }
        curl_setopt_array($handle, $options);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $errno = curl_errno($handle);
        curl_close($handle);
        $response = is_string($raw) ? json_decode($raw, true) : null;
        return ['http_code' => $status, 'error' => $errno ? 'transport_' . $errno : null,
            'response' => is_array($response) ? $response : null];
    }
}
