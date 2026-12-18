<?php

namespace Adildata;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/FlutterwaveTransfers.php';
require_once __DIR__ . '/NinePsbTransfers.php';

final class BankTransferService
{
    private bool $ready = false;
    private array $providers = [];

    public function __construct(private ServiceLedger $db, private array $options)
    {
    }

    private static function providerName(array $input): string
    {
        $name = $input['provider'] ?? 'flutterwave';
        if (!in_array($name, ['flutterwave','9psb'], true)) {
            throw new RuntimeException('Select a supported transfer provider.', 400);
        }
        return $name;
    }

    private function provider(string $name): BankTransferProvider
    {
        return $this->providers[$name] ??= match ($name) {
            'flutterwave' => new FlutterwaveTransfers($this->options),
            '9psb' => new NinePsbTransfers($this->options['9psb'] ?? []),
            default => throw new RuntimeException('This transfer provider is unavailable.', 503),
        };
    }

    public function availableProviders(): array
    {
        $result = [];
        foreach (['flutterwave'=>'Flutterwave','9psb'=>'9PSB sandbox'] as $key=>$name) {
            try {
                $this->provider($key);
                $result[] = ['code'=>$key,'name'=>$name,'sandbox'=>$key==='9psb'||($this->options['local'] ?? false)];
            } catch (RuntimeException $error) {
                // A provider with incomplete configuration is not selectable.
            }
        }
        return ['default'=>'flutterwave','providers'=>$result];
    }

    private function prepare(): void
    {
        if ($this->ready) return;
        $this->db->query("CREATE TABLE IF NOT EXISTS service_bank_transfers (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,email VARCHAR(255) NOT NULL,
            client_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            payload_hash CHAR(64) CHARACTER SET ascii NOT NULL,
            reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            bank_code VARCHAR(9) NOT NULL,account_number CHAR(10) NOT NULL,account_name VARCHAR(150) NOT NULL,
            narration VARCHAR(100) NOT NULL,principal DECIMAL(14,2) NOT NULL,fee DECIMAL(14,2) NOT NULL,amount DECIMAL(14,2) NOT NULL,
            status ENUM('reserved','submitted','pending','successful','refunded') NOT NULL DEFAULT 'reserved',
            provider VARCHAR(20) NOT NULL DEFAULT 'flutterwave',provider_account VARCHAR(10) NOT NULL DEFAULT '',
            provider_id VARCHAR(64) NOT NULL DEFAULT '',transaction_row_id INT NOT NULL,wallet_id INT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,submitted_at DATETIME NULL,checked_at DATETIME NULL,
            UNIQUE KEY transfer_client_key(user_id,client_key),INDEX transfer_pending(status,checked_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach (['provider'=>"VARCHAR(20) NOT NULL DEFAULT 'flutterwave'",'provider_account'=>"VARCHAR(10) NOT NULL DEFAULT ''"] as $column=>$definition) {
            if ($this->db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
                AND table_name='service_bank_transfers' AND column_name=?",[$column])->fetchColumn()) continue;
            try {
                $this->db->query("ALTER TABLE service_bank_transfers ADD COLUMN $column $definition");
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) !== 1060) throw $error;
            }
        }
        $this->ready = true;
    }

    private static function destination(array $input): array
    {
        $bank = is_string($input['bank_code'] ?? null) ? $input['bank_code'] : '';
        $account = is_string($input['account_number'] ?? null) ? $input['account_number'] : '';
        if (!preg_match('/^\d{3,9}$/D',$bank) || !preg_match('/^\d{10}$/D',$account)) {
            throw new RuntimeException('Enter a bank code and a 10-digit account number.',400);
        }
        return [$bank,$account];
    }

    public function banks(array $input = []): array
    {
        $name = self::providerName($input);
        return ['provider'=>$name,'banks'=>$this->provider($name)->banks()];
    }

    public function quote(array $input): array
    {
        [$bank,$account] = self::destination($input);
        $amount = ServiceLedger::amount($input['amount'] ?? null, 100);
        $name = self::providerName($input);
        $provider = $this->provider($name);
        $recipient = $provider->resolve($bank,$account);
        $fee = $provider->fee($amount);
        return ['provider'=>$name,'bank_code'=>$bank,'account_number'=>$account,'account_name'=>$recipient,'currency'=>'NGN',
            'amount'=>ServiceLedger::money($amount),'fee'=>ServiceLedger::money($fee),'total'=>ServiceLedger::money($amount+$fee)];
    }

    private function find(string $reference, ?int $owner = null, bool $lock = false): array
    {
        $values = [$reference];
        if ($owner !== null) $values[] = $owner;
        $row = $this->db->query('SELECT * FROM service_bank_transfers WHERE reference=?' . ($owner===null?'':' AND user_id=?')
            . ($lock?' FOR UPDATE':''),$values)->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Transfer not found.',404);
        return $row;
    }

    private static function output(array $row): array
    {
        $status = in_array($row['status'],['reserved','submitted'],true) ? 'pending' : $row['status'];
        return ['reference'=>$row['reference'],'provider'=>$row['provider'],'currency'=>'NGN','amount'=>$row['principal'],'fee'=>$row['fee'],'total'=>$row['amount'],
            'bank_code'=>$row['bank_code'],'account_ending'=>substr($row['account_number'],-4),'account_name'=>$row['account_name'],
            'status'=>$status,'provider_id'=>$row['provider_id'],'created_at'=>$row['created_at']];
    }

    public function send(array $user, array $input): array
    {
        $this->prepare();
        $this->db->prepare();
        $providerName = self::providerName($input);
        [$bank,$account] = self::destination($input);
        $amount = ServiceLedger::amount($input['amount'] ?? null,100);
        $total = ServiceLedger::amount($input['quoted_amount'] ?? null,100,20000000000);
        $narration = ServiceLedger::text($input['narration'] ?? 'Adildata wallet transfer','narration',100);
        $key = ServiceLedger::key($input['request_id'] ?? null);
        $payload = [$bank,$account,$amount,$total,$narration];
        if ($providerName !== 'flutterwave') $payload[] = $providerName;
        $hash = hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));
        $pin = $input['pin'] ?? null;
        $this->db->purchaser($user,$pin);
        if ($existing = $this->existing((int) $user['id'],$key,$hash)) return self::output($existing) + ['replayed'=>true];
        $provider = $this->provider($providerName);
        $providerAccount = $provider instanceof NinePsbTransfers ? $provider->sourceAccount() : '';
        $quote = $this->quote($input);
        if ($quote['total'] !== ServiceLedger::money($total)) throw new RuntimeException('Transfer fees changed. Refresh the quote before sending.',409);
        $confirmedName = ServiceLedger::text($input['quoted_account_name'] ?? null,'confirmed recipient name',150);
        if ($confirmedName !== $quote['account_name']) throw new RuntimeException('Recipient details changed. Refresh the quote before sending.',409);
        [$row,$replay] = $this->db->atomic(function () use ($user,$pin,$bank,$account,$amount,$key,$hash,$narration,$quote,$total,$providerName,$providerAccount) {
            $this->db->purchaser($user,$pin,true);
            if ($existing = $this->existing((int) $user['id'],$key,$hash)) return [$existing,true];
            $reference = $providerName==='9psb' ? 'ADL9' . bin2hex(random_bytes(10)) : 'ADL-TR-' . bin2hex(random_bytes(12));
            $payment = $this->db->debit($user,$total,$reference,'Bank transfer','pending');
            $this->db->query('INSERT INTO service_bank_transfers(user_id,email,client_key,payload_hash,reference,bank_code,account_number,account_name,narration,principal,fee,amount,transaction_row_id,wallet_id,provider,provider_account)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$user['id'],$user['email'],$key,$hash,$reference,$bank,$account,$quote['account_name'],$narration,
                    ServiceLedger::money($amount),$quote['fee'],$quote['total'],$payment['id'],$payment['wallet_id'],$providerName,$providerAccount]);
            return [$this->find($reference,(int) $user['id']),false];
        });
        if ($replay) return self::output($row) + ['replayed'=>true];
        if ($this->db->query("UPDATE service_bank_transfers SET status='submitted',submitted_at=NOW() WHERE id=? AND status='reserved'",[$row['id']])->rowCount()===1) {
            try {
                $this->settle($row['reference'],$provider->send($row));
            } catch (Throwable $e) {
                error_log('Bank transfer settlement queued for ' . $row['reference']);
            }
        }
        return self::output($this->find($row['reference'],(int) $user['id']));
    }

    private function existing(int $user, string $key, string $hash): ?array
    {
        $row = $this->db->query('SELECT * FROM service_bank_transfers WHERE user_id=? AND client_key=?',[$user,$key])->fetch(PDO::FETCH_ASSOC);
        if ($row && !hash_equals($row['payload_hash'],$hash)) throw new RuntimeException('This request_id was already used for another transfer.',409);
        return $row ?: null;
    }

    private function settle(string $reference, ?array $data, bool $expired = false): void
    {
        $this->db->atomic(function () use ($reference,$data,$expired) {
            $row = $this->find($reference,null,true);
            if ($row['status'] === 'refunded' || ($expired && $row['status'] !== 'reserved')) return;
            $state = 'pending';
            $providerId = $row['provider_id'];
            $id = $data['id'] ?? null;
            if ($expired) {
                $state = 'refunded';
            } elseif ($data && (is_string($id)||is_int($id))
                && preg_match($row['provider']==='flutterwave'?'/^\d{1,20}$/D':'/^[A-Za-z0-9._-]{1,64}$/D',(string) $id)
                && ($data['reference'] ?? '') === $reference && ($providerId==='' || $providerId===(string) $id)
                && ($data['currency'] ?? '') === 'NGN' && (string) ($data['bank_code'] ?? '') === $row['bank_code']
                && ($data['account_number'] ?? '') === $row['account_number']) {
                try { $matchesAmount = ServiceLedger::money(ServiceLedger::amount($data['amount'] ?? null)) === $row['principal']; }
                catch (RuntimeException $e) { $matchesAmount = false; }
                if ($matchesAmount) {
                    $providerId = (string) $id;
                    $status = is_string($data['status'] ?? null) ? strtoupper($data['status']) : '';
                    $state = match ($status) {
                        'SUCCESSFUL' => 'successful',
                        'FAILED','CANCELLED','CANCELED','REVERSED' => 'refunded',
                        default => 'pending',
                    };
                }
            }
            if ($row['status'] === 'successful') {
                if ($state === 'refunded' && strtoupper((string) ($data['status'] ?? '')) === 'REVERSED') {
                    $this->db->refund($row,'refunded');
                    $this->db->query("UPDATE service_bank_transfers SET status='refunded',checked_at=NOW() WHERE id=?",[$row['id']]);
                }
                return;
            }
            if ($state === 'refunded') $this->db->refund($row,$state);
            elseif ($state === 'successful') $this->db->updateTransaction($row,$state,$providerId);
            $this->db->query('UPDATE service_bank_transfers SET status=?,provider_id=?,checked_at=NOW() WHERE id=?',[$state,$providerId,$row['id']]);
        });
    }

    private function reconcileRow(array $row): void
    {
        $reference = $row['reference'];
        if ($row['status']==='reserved') {
            if ($this->db->query('SELECT created_at<NOW()-INTERVAL 2 MINUTE FROM service_bank_transfers WHERE id=?',[$row['id']])->fetchColumn()) {
                $this->settle($reference,null,true);
            }
            return;
        }
        if (!in_array($row['status'],['submitted','pending'],true)) return;
        $ready = $this->db->query('UPDATE service_bank_transfers SET checked_at=NOW() WHERE id=? AND status IN (\'submitted\',\'pending\')
            AND submitted_at<NOW()-INTERVAL 15 SECOND AND (checked_at IS NULL OR checked_at<NOW()-INTERVAL 20 SECOND)',[$row['id']]);
        if ($ready->rowCount()!==1) return;
        $this->settle($reference,$this->provider($row['provider'])->check($row));
    }

    public function listing(int $user, array $input): array
    {
        $this->prepare();
        if (isset($input['reference'])) {
            $reference = ServiceLedger::text($input['reference'],'transfer reference',64);
            $row = $this->find($reference,$user);
            if (in_array($row['status'],['reserved','submitted','pending'],true)) $this->db->prepare();
            try {
                $this->reconcileRow($row);
            } catch (Throwable $error) {
                error_log('Bank transfer status remains pending for ' . $reference);
            }
            return ['transfer'=>self::output($this->find($reference,$user))];
        }
        $rows = $this->db->query('SELECT * FROM service_bank_transfers WHERE user_id=? ORDER BY id DESC LIMIT 50',[$user])->fetchAll(PDO::FETCH_ASSOC);
        return ['transfers'=>array_map(self::output(...),$rows)];
    }

    public function reconcile(int $limit): array
    {
        $this->prepare();
        $this->db->prepare();
        $limit = max(1,min(30,$limit));
        $rows = $this->db->query("SELECT * FROM service_bank_transfers WHERE
            (status='reserved' AND created_at<NOW()-INTERVAL 2 MINUTE)
            OR (status IN ('submitted','pending') AND submitted_at<NOW()-INTERVAL 15 SECOND
                AND (checked_at IS NULL OR checked_at<NOW()-INTERVAL 20 SECOND))
            ORDER BY COALESCE(checked_at,created_at) LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        $errors = 0;
        foreach ($rows as $row) {
            try { $this->reconcileRow($row); }
            catch (Throwable $error) { $errors++; error_log('Bank transfer requery failed for ' . $row['reference']); }
        }
        return ['checked'=>count($rows),'errors'=>$errors];
    }

    public function recheckSuccessful(string $reference): array
    {
        $this->prepare();
        $this->db->prepare();
        $row = $this->find(ServiceLedger::text($reference,'transfer reference',64));
        if ($row['status'] === 'successful') $this->settle($row['reference'],$this->provider($row['provider'])->check($row));
        return self::output($this->find($row['reference']));
    }
}
