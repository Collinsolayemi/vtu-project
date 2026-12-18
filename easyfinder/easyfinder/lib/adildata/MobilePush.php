<?php

namespace Adildata;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/MobilePushTransport.php';

final class MobilePush
{
    private bool $ready = false;

    public function __construct(private object $db, private MobilePushTransport $transport)
    {
    }

    private function query(string $sql, array $values = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    private function lock(string $key, int $wait, callable $work)
    {
        $name = 'app_push_' . substr(hash('sha256', $this->query('SELECT DATABASE()')->fetchColumn() . '|' . $key), 0, 48);
        if ((int) $this->query('SELECT GET_LOCK(?,?)', [$name, $wait])->fetchColumn() !== 1) {
            return null;
        }
        try {
            return $work();
        } finally {
            $this->query('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    private function prepare(): void
    {
        if ($this->ready) {
            return;
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS device_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,email VARCHAR(255) NOT NULL,
            fcm_token TEXT NOT NULL,platform ENUM('android','ios') DEFAULT 'android',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_email(email),INDEX idx_user_id(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->exec("CREATE TABLE IF NOT EXISTS app_push_disabled (
            token_hash CHAR(64) CHARACTER SET ascii PRIMARY KEY,disabled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->exec("CREATE TABLE IF NOT EXISTS app_push_jobs (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,title VARCHAR(120) NOT NULL,
            body VARCHAR(520) NOT NULL,extra LONGTEXT NOT NULL,actor_id INT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->exec("CREATE TABLE IF NOT EXISTS app_push_deliveries (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            job_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            device_id INT NOT NULL,user_id INT NOT NULL,token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
            provider ENUM('expo','fcm') NOT NULL,status ENUM('queued','sending','accepted','provider_confirmed','device_confirmed','failed','unknown') NOT NULL DEFAULT 'queued',
            receipt VARCHAR(255) NULL,error_code VARCHAR(70) NOT NULL DEFAULT '',
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,checked_at DATETIME NULL,
            UNIQUE KEY push_job_token(job_id,token_hash),INDEX push_job_status(job_id,status),INDEX push_pending(status,checked_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->ready = true;
    }

    public function register(array $user, array $input): array
    {
        $token = $input['fcm_token'] ?? '';
        $platform = $input['platform'] ?? 'android';
        if (!is_string($token) || !in_array($platform, ['android','ios'], true)) {
            throw new RuntimeException('A valid device token and platform are required.', 400);
        }
        $token = trim($token);
        $provider = MobilePushTransport::provider($token);
        if ($provider !== 'expo' && !preg_match('/^[A-Za-z0-9:_-]{22,1024}$/D', $token)) {
            throw new RuntimeException('A valid Expo or Firebase device token is required.', 400);
        }
        $hash = hash('sha256', $token);
        $this->prepare();
        $updated = $this->lock('register|' . $hash, 5, function () use ($user, $token, $platform, $hash) {
            $this->db->beginTransaction();
            try {
                $matched = $this->query('SELECT id FROM device_tokens WHERE BINARY fcm_token=? ORDER BY updated_at DESC,id DESC LIMIT 1', [$token])->fetchColumn();
                if ($matched) {
                    $this->query('UPDATE device_tokens SET user_id=?,email=?,platform=?,updated_at=NOW() WHERE id=?',
                        [$user['id'], $user['email'], $platform, $matched]);
                } else {
                    $this->query('INSERT INTO device_tokens(user_id,email,fcm_token,platform) VALUES(?,?,?,?)',
                        [$user['id'], $user['email'], $token, $platform]);
                }
                $this->query('DELETE FROM app_push_disabled WHERE token_hash=?', [$hash]);
                $this->db->commit();
                return true;
            } catch (Throwable $error) {
                $this->db->rollBack();
                throw $error;
            }
        });
        if (!$updated) {
            throw new RuntimeException('Device registration is busy. Try again shortly.', 503);
        }
        return ['success' => true, 'message' => 'Device token saved', 'provider' => $provider];
    }

    private static function targetList($input, bool $emails): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 1000) {
            throw new RuntimeException('Use a list of up to 1,000 recipients.', 400);
        }
        $targets = [];
        foreach ($input as $target) {
            if ($emails ? (!is_string($target) || !filter_var($target, FILTER_VALIDATE_EMAIL) || strlen($target) > 255)
                : ((!is_int($target) && !is_string($target)) || !preg_match('/^[1-9]\d{0,9}$/D', (string) $target) || (int) $target > 2147483647)) {
                throw new RuntimeException('Invalid notification recipient.', 400);
            }
            $targets[] = $emails ? $target : (int) $target;
        }
        return array_values(array_unique($targets));
    }

    private function recipients(array $input, bool $allowAll): array
    {
        $platform = $input['platform'] ?? 'all';
        if (!in_array($platform, ['all','android','ios'], true)) {
            throw new RuntimeException('Choose all, Android or iOS.', 400);
        }
        $ids = self::targetList(array_key_exists('user_ids', $input) ? $input['user_ids'] : (array_key_exists('user_id', $input) ? [$input['user_id']] : []), false);
        $emails = self::targetList(array_key_exists('emails', $input) ? $input['emails'] : (array_key_exists('email', $input) ? [$input['email']] : []), true);
        $filters = [];
        $values = [];
        foreach (['u.id' => $ids, 'u.email' => $emails] as $column => $targets) {
            if ($targets) {
                $filters[] = $column . ' IN (' . implode(',', array_fill(0, count($targets), '?')) . ')';
                array_push($values, ...$targets);
            }
        }
        if (!$filters && (!$allowAll || array_intersect(['user_id','user_ids','email','emails'], array_keys($input)))) {
            throw new RuntimeException('Select at least one notification recipient.', 400);
        }
        $sql = "SELECT d.id,d.user_id,d.fcm_token FROM device_tokens d JOIN users_tbl u ON u.id=d.user_id AND u.status=1
            WHERE d.fcm_token<>''
            AND NOT EXISTS (SELECT 1 FROM app_push_disabled x WHERE x.token_hash=CONVERT(SHA2(d.fcm_token,256) USING ascii))
            AND NOT EXISTS (SELECT 1 FROM device_tokens newer WHERE BINARY newer.fcm_token=BINARY d.fcm_token
                AND (COALESCE(newer.updated_at,newer.created_at,'1970-01-01')>COALESCE(d.updated_at,d.created_at,'1970-01-01')
                    OR (COALESCE(newer.updated_at,newer.created_at,'1970-01-01')=COALESCE(d.updated_at,d.created_at,'1970-01-01') AND newer.id>d.id)))";
        if ($filters) {
            $sql .= ' AND (' . implode(' OR ', $filters) . ')';
        }
        if ($platform !== 'all') {
            $sql .= ' AND d.platform=?';
            $values[] = $platform;
        }
        return $this->query($sql . ' ORDER BY d.id', $values)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function create(?int $actor, array $input, bool $allowAll = false): array
    {
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        if ($title === '' || $body === '' || strlen($title) > 120 || strlen($body) > 520 || !preg_match('//u', $title . $body)) {
            throw new RuntimeException('Enter a title up to 120 bytes and a message up to 520 bytes.', 400);
        }
        $extra = $input['data'] ?? [];
        if (!is_array($extra)) {
            throw new RuntimeException('Push data must contain named scalar values.', 400);
        }
        foreach ($extra as $key => $value) {
            if (!is_string($key) || !preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,50}$/D', $key)
                || !is_scalar($value) || preg_match('/^(google\.|gcm\.|from$|message_type$|collapse_key$|push_delivery_id$)/i', $key)) {
                throw new RuntimeException('Push data contains an unsupported field.', 400);
            }
        }
        $json = json_encode(array_map(fn($value) => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, $extra), JSON_THROW_ON_ERROR);
        if (strlen($json) > 2000) {
            throw new RuntimeException('Push data is too large.', 400);
        }
        $this->prepare();
        $recipients = $this->recipients($input, $allowAll);
        if (!$recipients) {
            return ['success' => false, 'message' => 'No registered devices matched.', 'total_devices' => 0];
        }
        $id = bin2hex(random_bytes(16));
        $this->db->beginTransaction();
        try {
            $this->query('INSERT INTO app_push_jobs(id,title,body,extra,actor_id) VALUES(?,?,?,?,?)', [$id, $title, $body, $json, $actor]);
            $insert = $this->db->prepare('INSERT INTO app_push_deliveries(id,job_id,device_id,user_id,token_hash,provider) VALUES(?,?,?,?,?,?)');
            foreach ($recipients as $recipient) {
                $token = $recipient['fcm_token'];
                $insert->execute([bin2hex(random_bytes(16)), $id, $recipient['id'], $recipient['user_id'], hash('sha256', $token), MobilePushTransport::provider($token)]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        try {
            $this->deliver($id, 5);
        } catch (Throwable $error) {
            error_log('Mobile push queued for ' . $id);
        }
        return $this->summary($id);
    }

    private function finish(array $entry, array $result): void
    {
        $this->query("UPDATE app_push_deliveries SET status=?,error_code=?,receipt=COALESCE(?,receipt),checked_at=NOW()
            WHERE id=? AND status IN ('sending','accepted')", [$result['status'], $result['error'], $result['receipt'], $entry['id']]);
        if (in_array($result['error'], ['DeviceNotRegistered','UNREGISTERED'], true)) {
            $this->query('INSERT IGNORE INTO app_push_disabled(token_hash) VALUES(?)', [$entry['token_hash']]);
        }
    }

    private function deliver(string $id, int $batch): void
    {
        $this->lock('job|' . $id, 0, function () use ($id, $batch) {
            $job = $this->query('SELECT title,body,extra FROM app_push_jobs WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
            if (!$job) {
                return;
            }
            $this->query("UPDATE app_push_deliveries SET status='unknown',error_code='SEND_INTERRUPTED' WHERE job_id=? AND status='sending' AND updated_at<NOW()-INTERVAL 5 MINUTE", [$id]);
            $entries = $this->query("SELECT x.*,d.fcm_token,u.id AS active_user
                FROM app_push_deliveries x LEFT JOIN device_tokens d ON d.id=x.device_id AND d.user_id=x.user_id
                AND CONVERT(SHA2(d.fcm_token,256) USING ascii)=x.token_hash LEFT JOIN users_tbl u ON u.id=d.user_id AND u.status=1
                WHERE x.job_id=? AND x.status='queued' ORDER BY x.id LIMIT $batch", [$id])->fetchAll(PDO::FETCH_ASSOC);
            $expo = [];
            $expoEntries = [];
            foreach ($entries as $entry) {
                $this->query("UPDATE app_push_deliveries SET status='sending',updated_at=NOW() WHERE id=? AND status='queued'", [$entry['id']]);
                if (!$entry['active_user']) {
                    $this->finish($entry, ['status'=>'failed','error'=>'DEVICE_NO_LONGER_ASSIGNED','receipt'=>null]);
                    continue;
                }
                $data = (json_decode($job['extra'], true) ?: []) + ['push_delivery_id' => $entry['id']];
                if ($entry['provider'] === 'expo') {
                    $expo[$entry['id']] = ['to'=>$entry['fcm_token'],'title'=>$job['title'],'body'=>$job['body'],'sound'=>'default','priority'=>'high','channelId'=>'default','data'=>$data];
                    $expoEntries[$entry['id']] = $entry;
                    continue;
                }
                $result = $this->transport->fcm(['token'=>$entry['fcm_token'],
                    'notification'=>['title'=>$job['title'],'body'=>$job['body']], 'data'=>$data,
                    'android'=>['priority'=>'HIGH','notification'=>['channel_id'=>'default','sound'=>'default']],
                    'apns'=>['payload'=>['aps'=>['sound'=>'default']]]]);
                $this->finish($entry, $result);
            }
            if ($expo) {
                foreach ($this->transport->expo($expo) as $delivery => $result) {
                    $this->finish($expoEntries[$delivery], $result);
                }
            }
        });
    }

    private function refreshReceipts(string $id, bool $force = false): void
    {
        $this->lock('job|' . $id, 0, function () use ($id, $force) {
            $sql = "SELECT id,token_hash,receipt FROM app_push_deliveries WHERE job_id=? AND status='accepted' AND provider='expo' AND receipt IS NOT NULL";
            if (!$force) {
                $sql .= ' AND (checked_at IS NULL OR checked_at<=NOW()-INTERVAL 2 MINUTE)';
            }
            $rows = $this->query($sql . ' ORDER BY checked_at LIMIT 100', [$id])->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                return;
            }
            $results = $this->transport->expoReceipts(array_column($rows, 'receipt'));
            foreach ($rows as $row) {
                $result = $results[$row['receipt']] ?? null;
                if ($result) {
                    $this->finish($row, $result);
                } else {
                    $this->query('UPDATE app_push_deliveries SET checked_at=NOW(),updated_at=updated_at WHERE id=?', [$row['id']]);
                }
            }
            $this->query("UPDATE app_push_deliveries d JOIN app_push_jobs j ON j.id=d.job_id
                SET d.status='unknown',d.error_code='EXPO_RECEIPT_EXPIRED' WHERE d.job_id=? AND d.status='accepted' AND j.created_at<NOW()-INTERVAL 1 DAY", [$id]);
        });
    }

    private static function reference($id): string
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new RuntimeException('A valid push reference is required.', 400);
        }
        return $id;
    }

    public function status($id): array
    {
        $this->prepare();
        $id = self::reference($id);
        if (!$this->query('SELECT 1 FROM app_push_jobs WHERE id=?', [$id])->fetchColumn()) {
            throw new RuntimeException('Push job not found.', 404);
        }
        try {
            $this->refreshReceipts($id, true);
        } catch (RuntimeException $error) {
            return $this->summary($id) + ['receipts_unavailable' => true];
        }
        return $this->summary($id);
    }

    public function recent(): array
    {
        $this->prepare();
        return $this->query('SELECT id,title,created_at FROM app_push_jobs ORDER BY created_at DESC,id DESC LIMIT 25')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function summary(string $id): array
    {
        $counts = array_fill_keys(['queued','sending','accepted','provider_confirmed','device_confirmed','failed','unknown'], 0);
        $errors = [];
        foreach ($this->query('SELECT status,provider,error_code,COUNT(*) AS total FROM app_push_deliveries WHERE job_id=? GROUP BY status,provider,error_code', [$id])->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $n = (int) $row['total'];
            $counts[$row['status']] += $n;
            if ($row['error_code'] !== '') {
                $errors[] = ['provider' => $row['provider'], 'code' => $row['error_code'], 'count' => $n];
            }
        }
        $sent = $counts['accepted'] + $counts['provider_confirmed'] + $counts['device_confirmed'];
        return ['success' => $sent + $counts['queued'] + $counts['sending'] > 0, 'push_id' => $id, 'sent' => $sent,
            'failed' => $counts['failed'], 'total_devices' => array_sum($counts), 'counts' => $counts, 'errors' => $errors];
    }

    public function acknowledge(int $userId, $deliveryId): array
    {
        $this->prepare();
        $id = self::reference($deliveryId);
        $this->query("UPDATE app_push_deliveries SET status='device_confirmed',error_code='' WHERE id=? AND user_id=?
            AND status IN ('sending','accepted','provider_confirmed','unknown')", [$id, $userId]);
        if (!$this->query("SELECT 1 FROM app_push_deliveries WHERE id=? AND user_id=? AND status='device_confirmed'", [$id, $userId])->fetchColumn()) {
            throw new RuntimeException('Push delivery not found.', 404);
        }
        return ['success' => true];
    }

    public function process(int $limit): array
    {
        $this->prepare();
        $limit = max(1, min(25, $limit));
        $jobs = $this->query("SELECT job_id FROM app_push_deliveries WHERE status='queued'
            OR (status='sending' AND updated_at<NOW()-INTERVAL 5 MINUTE)
            OR (status='accepted' AND (checked_at IS NULL OR checked_at<=NOW()-INTERVAL 2 MINUTE))
            GROUP BY job_id ORDER BY MIN(updated_at) LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
        $result = ['jobs' => count($jobs), 'errors' => 0];
        foreach ($jobs as $job) {
            try {
                $this->deliver($job, 10);
                $this->refreshReceipts($job);
            } catch (Throwable $error) {
                $result['errors']++;
                error_log('Mobile push work remains for ' . $job);
            }
        }
        return $result;
    }
}
