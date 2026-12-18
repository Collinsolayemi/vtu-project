<?php

namespace Adildata;

use RuntimeException;

final class MobilePushTransport
{
    private ?string $fcmAccess = null;
    private ?string $fcmProject = null;
    private bool $fcmAttempted = false;

    public function __construct(private array $options = [])
    {
    }

    public static function provider(string $token): string
    {
        return preg_match('/^(?:ExponentPushToken|ExpoPushToken)\[[A-Za-z0-9_-]{5,300}\]$/D', $token) ? 'expo' : 'fcm';
    }

    private function endpoint(string $kind, string $default): string
    {
        $url = $this->options[$kind] ?? '';
        $parts = parse_url($url);
        if (($this->options['local'] ?? false) && !empty($url)
            && in_array($parts['host'] ?? '', ['127.0.0.1','localhost'], true)
            && in_array($parts['scheme'] ?? '', ['http','https'], true)
            && !isset($parts['user']) && !isset($parts['pass'])) {
            return $url;
        }
        return $default;
    }

    private function post(string $url, array $body, ?string $token = null, bool $form = false): array
    {
        $headers = ['Accept: application/json', 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json')];
        if ($token !== null && $token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $curl = curl_init($url);
        $options = [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $form ? http_build_query($body) : json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (!empty($this->options['ca_file'])) {
            $options[CURLOPT_CAINFO] = $this->options['ca_file'];
        }
        curl_setopt_array($curl, $options);
        $raw = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        return [$code, is_array($json) ? $json : []];
    }

    private static function errorCode($value, string $fallback): string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_.-]{1,70}$/D', $value) ? $value : $fallback;
    }

    private static function result(string $status, string $error = '', ?string $receipt = null): array
    {
        return ['status' => $status, 'error' => $error, 'receipt' => $receipt];
    }

    public function expo(array $messages): array
    {
        $url = $this->endpoint('expo_send', 'https://exp.host/--/api/v2/push/send');
        [$code, $body] = $this->post($url, array_values($messages), $this->options['expo_access'] ?? null);
        if ($code < 200 || $code >= 300) {
            $error = self::errorCode($body['errors'][0]['code'] ?? null, $code ? 'HTTP_' . $code : 'PUSH_TRANSPORT_UNAVAILABLE');
            return array_map(fn() => self::result($code && $code < 500 && $code !== 429 ? 'failed' : 'unknown', $error), $messages);
        }
        $tickets = $body['data'] ?? [];
        $out = [];
        foreach ($messages as $index => $message) {
            $ticket = $tickets[count($out)] ?? null;
            if (($ticket['status'] ?? '') === 'ok' && is_string($ticket['id'] ?? null) && strlen($ticket['id']) <= 255) {
                $out[$index] = self::result('accepted', '', $ticket['id']);
            } elseif (($ticket['status'] ?? '') === 'error') {
                $out[$index] = self::result('failed', self::errorCode($ticket['details']['error'] ?? null, 'EXPO_SEND_FAILED'));
            } else {
                $out[$index] = self::result('unknown', 'EXPO_TICKET_MISSING');
            }
        }
        return $out;
    }

    public function expoReceipts(array $tickets): array
    {
        $url = $this->endpoint('expo_receipts', 'https://exp.host/--/api/v2/push/getReceipts');
        [$code, $body] = $this->post($url, ['ids' => array_values($tickets)], $this->options['expo_access'] ?? null);
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('Expo push receipts are temporarily unavailable.', 503);
        }
        $out = [];
        foreach ($tickets as $ticket) {
            $receipt = $body['data'][$ticket] ?? null;
            if (($receipt['status'] ?? '') === 'ok') {
                $out[$ticket] = self::result('provider_confirmed');
            } elseif (($receipt['status'] ?? '') === 'error') {
                $out[$ticket] = self::result('failed', self::errorCode($receipt['details']['error'] ?? null, 'EXPO_RECEIPT_FAILED'));
            }
        }
        return $out;
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function fcmAccess(): ?string
    {
        if ($this->fcmAttempted) {
            return $this->fcmAccess;
        }
        $this->fcmAttempted = true;
        $file = $this->options['firebase_service_account'] ?? '';
        if (!$file || !is_readable($file)) {
            return null;
        }
        $account = json_decode(file_get_contents($file), true);
        $project = ($this->options['firebase_project'] ?? '') ?: ($account['project_id'] ?? '');
        if (!is_array($account) || !is_string($account['client_email'] ?? null) || !is_string($account['private_key'] ?? null)
            || !is_string($project) || !preg_match('/^[a-z][a-z0-9-]{4,62}$/D', $project)) {
            return null;
        }
        $now = time();
        $audience = 'https://oauth2.googleapis.com/token';
        $jwt = self::base64Url('{"alg":"RS256","typ":"JWT"}') . '.' . self::base64Url(json_encode([
            'iss' => $account['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $audience, 'iat' => $now, 'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $key = @openssl_pkey_get_private($account['private_key']);
        if (!$key || !openssl_sign($jwt, $signature, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        [$status, $token] = $this->post($this->endpoint('fcm_oauth', $audience),
            ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt . '.' . self::base64Url($signature)], null, true);
        if ($status !== 200 || !is_string($token['access_token'] ?? null) || $token['access_token'] === '') {
            return null;
        }
        $this->fcmProject = $project;
        return $this->fcmAccess = $token['access_token'];
    }

    public function fcm(array $message): array
    {
        $token = $this->fcmAccess();
        if ($token === null) {
            return self::result('failed', 'FIREBASE_AUTH_UNAVAILABLE');
        }
        $url = $this->endpoint('fcm_send', 'https://fcm.googleapis.com/v1/projects/' . $this->fcmProject . '/messages:send');
        [$code, $body] = $this->post($url, ['message' => $message], $token);
        if ($code === 200 && is_string($body['name'] ?? null) && strlen($body['name']) <= 255) {
            return self::result('provider_confirmed', '', $body['name']);
        }
        $error = self::errorCode($body['error']['status'] ?? null, $code ? 'HTTP_' . $code : 'FCM_TRANSPORT_UNAVAILABLE');
        foreach (($body['error']['details'] ?? []) as $detail) {
            if (($detail['@type'] ?? '') === 'type.googleapis.com/google.firebase.fcm.v1.FcmError') {
                $error = self::errorCode($detail['errorCode'] ?? null, $error);
                break;
            }
        }
        return self::result(!$code || $code >= 500 || $code === 429 ? 'unknown' : 'failed', $error);
    }
}
