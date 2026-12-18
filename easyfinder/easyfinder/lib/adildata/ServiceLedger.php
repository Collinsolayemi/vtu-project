<?php

namespace Adildata;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/ReferralManager.php';

final class ServiceLedger
{
    private bool $ready = false;

    public function __construct(private object $db)
    {
    }

    public function query(string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    public function atomic(callable $work)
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

    public function prepare(): void
    {
        if ($this->ready) {
            return;
        }
        foreach (['users_tbl'=>[], 'wallet_tbl'=>['balance'], 'wallet_history_tbl'=>['trans_amount','available_balance'],
            'transactions_tbl'=>['amount','real_amount']] as $table => $columns) {
            $engine = $this->query('SELECT ENGINE FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table])->fetchColumn();
            if (strtolower((string) $engine) !== 'innodb') {
                throw new RuntimeException('The wallet ledger requires InnoDB tables.', 503);
            }
            foreach ($columns as $column) {
                $type = $this->query('SELECT COLUMN_TYPE FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', [$table,$column])->fetchColumn();
                if (!preg_match('/^decimal\((?:14|15|16|17|18|19|20),2\)$/iD', (string) $type)) {
                    throw new RuntimeException('Apply the decimal wallet migration before enabling these services.', 503);
                }
            }
        }
        $this->ready = true;
    }

    public static function text($value, string $field, int $limit, bool $required = true): string
    {
        if (!is_string($value) || !preg_match('//u', $value) || strlen(trim($value)) > $limit || ($required && trim($value) === '')) {
            throw new RuntimeException("Enter a valid $field.", 400);
        }
        return trim($value);
    }

    public static function number($value, int $min, int $max, string $field): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^\d{1,10}$/D', (string) $value)
            || (int) $value < $min || (int) $value > $max) {
            throw new RuntimeException("Enter a valid $field.", 400);
        }
        return (int) $value;
    }

    public static function amount($value, int $min = 1, int $max = 10000000000): int
    {
        $amount = ReferralManager::cents($value);
        if ($amount < $min || $amount > $max) {
            throw new RuntimeException('The amount is outside the supported range.', 400);
        }
        return $amount;
    }

    public static function money(int $amount): string
    {
        return ReferralManager::money($amount);
    }

    public static function phone($value): string
    {
        $number = preg_replace('/[ ()-]+/', '', self::text($value, 'phone number', 25));
        $number = preg_replace('/^\+?234(\d{10})$/D', '0$1', $number);
        if (!preg_match('/^0\d{10}$/D', $number)) {
            throw new RuntimeException('Enter a Nigerian phone number.', 400);
        }
        return $number;
    }

    public static function key($value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_.:-]{8,100}$/D', $value)) {
            throw new RuntimeException('Use a request_id of 8 to 100 letters, digits or . _ : -.', 400);
        }
        return $value;
    }

    public function purchaser(array $user, $pin, bool $lock = false): array
    {
        $row = $this->query('SELECT id,email,pin,has_pin FROM users_tbl WHERE id=? AND status=1' . ($lock ? ' FOR UPDATE' : ''), [$user['id']])->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['email'] !== $user['email']) {
            throw new RuntimeException('Active account required.', 401);
        }
        $saved = (string) $row['pin'];
        if (!is_string($pin) || !preg_match('/^\d{4}$/D', $pin) || $saved === ''
            || ($saved === md5('0000') && (string) $row['has_pin'] !== '1') || !hash_equals($saved, md5($pin))) {
            throw new RuntimeException('Invalid transaction PIN.', 400);
        }
        return $row;
    }

    public function admin(int $id): void
    {
        $role = $this->query('SELECT admin_role FROM users_tbl WHERE id=? AND status=1', [$id])->fetchColumn();
        if (!$role || !in_array('1', array_map('trim', explode(',', (string) $role)), true)) {
            throw new RuntimeException('Administrator access required.', 403);
        }
    }

    private function wallet(string $email, ?int $walletId = null, bool $debit = true): array
    {
        $rows = $this->query('SELECT id,balance,status FROM wallet_tbl WHERE user_id=? FOR UPDATE', [$email])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || ($debit && (int) $rows[0]['status'] !== 1) || ($walletId !== null && (int) $rows[0]['id'] !== $walletId)) {
            throw new RuntimeException('The original wallet is unavailable.', 409);
        }
        return $rows[0];
    }

    public function debit(array $user, int $amount, string $reference, string $title, string $status, string $phone = ''): array
    {
        $wallet = $this->wallet($user['email']);
        $balance = ReferralManager::cents($wallet['balance']);
        if ($balance < $amount) {
            throw new RuntimeException('Insufficient wallet balance.', 409);
        }
        $price = self::money($amount);
        $this->query('UPDATE wallet_tbl SET balance=balance-? WHERE id=?', [$price, $wallet['id']]);
        $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'debit',1)",
            [$reference,$user['email'],$price,self::money($balance-$amount)]);
        $this->query("INSERT INTO transactions_tbl(unique_element,amount,real_amount,email,phone,transaction_id,request_id,product_name,response_description,status,is_bill,our_commission)
            VALUES(?,?,?,?,?,NULL,?,?,?,0,0,0)", [$reference,$price,$price,$user['email'],$phone,$reference,$title,self::receipt($status)]);
        return ['id'=>(int) $this->db->lastInsertId(),'wallet_id'=>(int) $wallet['id']];
    }

    public function updateTransaction(array $order, string $status, ?string $providerId = null): void
    {
        $code = in_array($status, ['successful','delivered'], true) ? 1 : (in_array($status, ['refunded','cancelled'], true) ? 2 : 0);
        $row = $this->query('SELECT id,amount FROM transactions_tbl WHERE id=? AND request_id=? AND email=? FOR UPDATE',
            [$order['transaction_row_id'],$order['reference'],$order['email']])->fetch(PDO::FETCH_ASSOC);
        if (!$row || ReferralManager::cents($row['amount']) !== ReferralManager::cents($order['amount'])) {
            throw new RuntimeException('The original service transaction is unavailable.', 503);
        }
        $this->query('UPDATE transactions_tbl SET status=?,response_description=?,transaction_id=COALESCE(?,transaction_id) WHERE id=?',
            [$code,self::receipt($status),$providerId,$row['id']]);
    }

    public function refund(array $order, string $status): void
    {
        $this->updateTransaction($order, $status);
        $debit = $this->query("SELECT trans_amount FROM wallet_history_tbl WHERE trans_id=? AND email=? AND status=1 AND wallet_status='debit' FOR UPDATE",
            [$order['reference'],$order['email']])->fetchAll(PDO::FETCH_COLUMN);
        if (count($debit) !== 1 || ReferralManager::cents($debit[0]) !== ReferralManager::cents($order['amount'])) {
            throw new RuntimeException('The original service debit is unavailable.', 503);
        }
        $wallet = $this->wallet($order['email'], (int) $order['wallet_id'], false);
        $newBalance = ReferralManager::cents($wallet['balance']) + ReferralManager::cents($order['amount']);
        $this->query('UPDATE wallet_tbl SET balance=balance+? WHERE id=?', [$order['amount'],$wallet['id']]);
        $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'Refund',1)",
            ['REFUND_' . $order['reference'],$order['email'],$order['amount'],self::money($newBalance)]);
    }

    public function credit(string $email,int $amount,string $reference): void
    {
        $wallet=$this->wallet($email,null,false);
        if ($this->query('SELECT id FROM wallet_history_tbl WHERE trans_id=? AND email=? LIMIT 1',[$reference,$email])->fetchColumn()) return;
        $money=self::money($amount);
        $after=self::money(ReferralManager::cents($wallet['balance'])+$amount);
        $this->query('UPDATE wallet_tbl SET balance=balance+? WHERE id=?',[$money,$wallet['id']]);
        $this->query('INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,?,1)',
            [$reference,$email,$money,$after,'Refund']);
    }

    private static function receipt(string $status): string
    {
        return json_encode(['service_status'=>$status], JSON_THROW_ON_ERROR);
    }
}
