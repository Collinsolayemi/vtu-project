<?php
namespace Adildata;

use PDO;
use RuntimeException;
use Throwable;

final class AdminWalletManager {
    private object $db;
    private bool $ready = false;
    public function __construct(object $db) { $this->db = $db; }
    private function query(string $sql, array $values = []) {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement;
    }
    public function assertAdmin(int $actor): void {
        $user = $this->query('SELECT admin_role,status FROM users_tbl WHERE id=?', [$actor])->fetch(PDO::FETCH_ASSOC);
        if (!$user || (int)$user['status'] !== 1 || !in_array('1', array_map('trim', explode(',', (string)$user['admin_role'])), true)) {
            throw new RuntimeException('Administrator access required.', 403);
        }
    }
    public function prepare(): void {
        if ($this->ready) return;
        if ($this->db->inTransaction()) throw new RuntimeException('Prepare wallet administration before a transaction.', 503);
        $this->db->exec("CREATE TABLE IF NOT EXISTS admin_wallet_adjustments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,email VARCHAR(255) NOT NULL,actor_id INT NOT NULL,
            request_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            action ENUM('credit','debit') NOT NULL,amount DECIMAL(14,2) NOT NULL,
            balance_before DECIMAL(14,2) NOT NULL,balance_after DECIMAL(14,2) NOT NULL,
            reason VARCHAR(255) NOT NULL,history_id BIGINT UNSIGNED NULL UNIQUE,
            status ENUM('posted','reversed') NOT NULL DEFAULT 'posted',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            reversal_reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
            reversal_reason VARCHAR(255) NULL,reversed_by INT NULL,reversed_at DATETIME NULL,
            reversal_history_id BIGINT UNSIGNED NULL UNIQUE,
            reversal_balance_before DECIMAL(14,2) NULL,reversal_balance_after DECIMAL(14,2) NULL,
            UNIQUE KEY idx_admin_wallet_request(actor_id,request_key),INDEX idx_admin_wallet_user(user_id,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach (['wallet_tbl'=>['balance'], 'wallet_history_tbl'=>['trans_amount','available_balance']] as $table=>$fields) {
            $engine = $this->query('SELECT ENGINE FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table])->fetchColumn();
            if (strtolower((string)$engine) !== 'innodb') throw new RuntimeException('Wallet tables must use InnoDB for atomic adjustments.', 503);
            foreach ($fields as $field) {
                $type = $this->query('SELECT COLUMN_TYPE FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', [$table,$field])->fetchColumn();
                if (!$type) throw new RuntimeException('Wallet storage is unavailable.', 503);
                if (!preg_match('/^decimal\((?:14|15|16|17|18|19|20),2\)$/iD', $type)) {
                    $this->db->exec("ALTER TABLE $table MODIFY $field DECIMAL(14,2) NOT NULL DEFAULT 0.00");
                }
            }
        }
        $this->ready = true;
    }
    private static function reason($value): string {
        if (!is_string($value)) throw new RuntimeException('Enter a reason for this wallet action.', 400);
        $value = trim($value);
        if ($value === '' || preg_match('//u',$value)!==1 || (function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value)) > 255) {
            throw new RuntimeException('Enter a reason of 1 to 255 characters.', 400);
        }
        return $value;
    }
    private function existing(int $actor, string $key, int $user, string $action, string $amount, string $reason): ?array {
        $row = $this->query('SELECT * FROM admin_wallet_adjustments WHERE actor_id=? AND request_key=?', [$actor,$key])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if ((int)$row['user_id'] !== $user || $row['action'] !== $action || $row['amount'] !== $amount || $row['reason'] !== $reason) {
            throw new RuntimeException('This request was already used for a different wallet adjustment. Reload the page.', 409);
        }
        $row['replayed'] = true;
        return $row;
    }
    private function wallet(string $email, bool $create): array {
        $rows = $this->query('SELECT id,balance,status FROM wallet_tbl WHERE user_id=? ORDER BY id FOR UPDATE', [$email])->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows && $create) {
            $this->query('INSERT INTO wallet_tbl(user_id,balance,status) VALUES(?,0.00,1)', [$email]);
            $rows = $this->query('SELECT id,balance,status FROM wallet_tbl WHERE user_id=? ORDER BY id FOR UPDATE', [$email])->fetchAll(PDO::FETCH_ASSOC);
        }
        if (count($rows) !== 1) throw new RuntimeException($rows ? 'This user has duplicate wallet records. Resolve them before adjusting the balance.' : 'This user has no funded wallet to debit.', 409);
        if ((int)$rows[0]['status'] !== 1) throw new RuntimeException('This wallet is inactive.', 409);
        return $rows[0];
    }
    private function historyEntry(string $reference, string $email, string $amount, string $balance, string $action): int {
        $this->query('INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,?,1)', [$reference,$email,$amount,$balance,$action]);
        return (int)$this->db->lastInsertId();
    }
    public function adjust(int $actor, int $userId, string $action, $amount, $reason, $requestKey): array {
        $this->assertAdmin($actor);
        if ($userId < 1 || !in_array($action, ['credit','debit'], true)) throw new RuntimeException('Select a user and either Credit or Debit.', 400);
        if (is_string($amount)) $amount = trim($amount);
        $cents = ReferralManager::cents($amount);
        if ($cents <= 0) throw new RuntimeException('Amount must be greater than zero.', 400);
        $amount = ReferralManager::money($cents);
        $reason = self::reason($reason);
        if (!is_string($requestKey) || !preg_match('/^[A-Za-z0-9_-]{16,80}$/D', $requestKey)) throw new RuntimeException('Reload the page before making an adjustment.', 400);
        $this->prepare();
        if ($existing = $this->existing($actor,$requestKey,$userId,$action,$amount,$reason)) return $existing;
        $this->db->beginTransaction();
        try {
            $user = $this->query('SELECT id,email,status FROM users_tbl WHERE id=? FOR UPDATE', [$userId])->fetch(PDO::FETCH_ASSOC);
            if (!$user || (int)$user['status'] !== 1) throw new RuntimeException('Select an active user.', 409);
            $this->assertAdmin($actor);
            // Locking the user also serializes first-time wallet creation and repeated submissions.
            if ($existing = $this->existing($actor,$requestKey,$userId,$action,$amount,$reason)) { $this->db->commit(); return $existing; }
            $wallet = $this->wallet($user['email'], $action === 'credit');
            $before = ReferralManager::cents((string)$wallet['balance']);
            if ($action === 'debit' && $cents > $before) throw new RuntimeException('Insufficient wallet balance for this debit.', 409);
            $after = $action === 'credit' ? $before + $cents : $before - $cents;
            if ($after > 99999999999999) throw new RuntimeException('This credit exceeds the wallet balance limit.', 400);
            $reference = 'ADJ_' . bin2hex(random_bytes(12));
            $this->query('INSERT INTO admin_wallet_adjustments(user_id,email,actor_id,request_key,reference,action,amount,balance_before,balance_after,reason) VALUES(?,?,?,?,?,?,?,?,?,?)', [$userId,$user['email'],$actor,$requestKey,$reference,$action,$amount,ReferralManager::money($before),ReferralManager::money($after),$reason]);
            $id = (int)$this->db->lastInsertId();
            $this->query('UPDATE wallet_tbl SET balance=?,last_transanction=CURRENT_TIMESTAMP WHERE id=?', [ReferralManager::money($after),$wallet['id']]);
            $history = $this->historyEntry($reference,$user['email'],$amount,ReferralManager::money($after),$action);
            $this->query('UPDATE admin_wallet_adjustments SET history_id=? WHERE id=?', [$history,$id]);
            $this->db->commit();
            return $this->query('SELECT * FROM admin_wallet_adjustments WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            // A concurrent request on another user may have won the unique request key.
            if ($existing = $this->existing($actor,$requestKey,$userId,$action,$amount,$reason)) return $existing;
            throw $error;
        }
    }
    public function reverse(int $actor, int $id, $reason): array {
        $this->assertAdmin($actor); $reason = self::reason($reason); $this->prepare();
        $this->db->beginTransaction();
        try {
            $entry = $this->query('SELECT * FROM admin_wallet_adjustments WHERE id=? FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC);
            if (!$entry) throw new RuntimeException('Wallet adjustment not found.', 404);
            if ($entry['status'] === 'reversed') { $this->db->commit(); $entry['replayed'] = true; return $entry; }
            $user=$this->query('SELECT id,email FROM users_tbl WHERE id=? FOR UPDATE',[$entry['user_id']])->fetch(PDO::FETCH_ASSOC);
            if(!$user||$user['email']!==$entry['email'])throw new RuntimeException('The original user account has changed. Review this adjustment before reversing it.',409);
            $wallet = $this->wallet($entry['email'], false);
            $this->assertAdmin($actor);
            $before = ReferralManager::cents((string)$wallet['balance']);
            $amount = ReferralManager::cents((string)$entry['amount']);
            $action = $entry['action'] === 'credit' ? 'debit' : 'credit';
            if ($action === 'debit' && $amount > $before) throw new RuntimeException('The wallet does not have enough balance to reverse this credit.', 409);
            $after = $action === 'credit' ? $before + $amount : $before - $amount;
            if ($after > 99999999999999) throw new RuntimeException('This reversal exceeds the wallet balance limit.', 400);
            $reference = 'REV_' . bin2hex(random_bytes(12));
            $this->query('UPDATE wallet_tbl SET balance=?,last_transanction=CURRENT_TIMESTAMP WHERE id=?', [ReferralManager::money($after),$wallet['id']]);
            $history = $this->historyEntry($reference,$entry['email'],$entry['amount'],ReferralManager::money($after),$action);
            $this->query("UPDATE admin_wallet_adjustments SET status='reversed',reversal_reference=?,reversal_reason=?,reversed_by=?,reversed_at=CURRENT_TIMESTAMP,reversal_history_id=?,reversal_balance_before=?,reversal_balance_after=? WHERE id=?", [$reference,$reason,$actor,$history,ReferralManager::money($before),ReferralManager::money($after),$id]);
            $this->db->commit();
            return $this->query('SELECT * FROM admin_wallet_adjustments WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $error) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $error; }
    }
    private function userSql(): string {
        return 'SELECT u.id,u.sname,u.oname,u.email,u.phone,u.status,u.date_join,COUNT(w.id) AS wallet_count,COALESCE(SUM(w.balance),0.00) AS balance,MIN(w.status) AS wallet_status,MAX(w.last_transanction) AS last_activity FROM users_tbl u LEFT JOIN wallet_tbl w ON w.user_id=u.email';
    }
    public function user(int $actor, int $userId): ?array {
        $this->assertAdmin($actor);
        return $this->query($this->userSql().' WHERE u.id=? GROUP BY u.id,u.sname,u.oname,u.email,u.phone,u.status,u.date_join', [$userId])->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function users(int $actor, string $search = '', int $page = 1): array {
        $this->assertAdmin($actor); $search = substr(trim($search),0,120); $page = max(1,min(10000,$page));
        $where = $search !== '' ? ' WHERE u.email LIKE ? OR u.sname LIKE ? OR u.oname LIKE ? OR u.phone LIKE ?' : '';
        $values = $search !== '' ? array_fill(0,4,'%'.$search.'%') : [];
        $total = (int)$this->query('SELECT COUNT(*) FROM users_tbl u'.$where,$values)->fetchColumn();
        $rows = $this->query($this->userSql().$where.' GROUP BY u.id,u.sname,u.oname,u.email,u.phone,u.status,u.date_join ORDER BY u.id DESC LIMIT 50 OFFSET '.(($page-1)*50),$values)->fetchAll(PDO::FETCH_ASSOC);
        return ['users'=>$rows,'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/50))];
    }
    private function historySql(): string {
        return "SELECT h.*,u.id AS user_id,u.sname,u.oname,
            CASE WHEN LOWER(h.wallet_status)='refund' THEN 'refund'
                 WHEN LOWER(h.wallet_status) IN ('debit','transfered','transferred','cashout') OR LOWER(h.wallet_status) LIKE '%debited%' THEN 'debit'
                 WHEN LOWER(h.wallet_status) IN ('credit','recieved','received') OR LOWER(h.wallet_status) LIKE '%credited%' THEN 'credit' ELSE 'other' END AS direction,
            a.id AS adjustment_id,a.status AS adjustment_status,rv.id AS reversal_of,
            COALESCE(a.reason,rv.reversal_reason) AS reason,
            COALESCE(a.balance_before,rv.reversal_balance_before) AS balance_before,
            COALESCE(a.balance_after,rv.reversal_balance_after) AS balance_after,
            COALESCE(a.actor_id,rv.reversed_by) AS actor_id,actor.email AS actor_email,
            a.reversal_reason,a.reversed_at,reverser.email AS reversed_by_email
            FROM wallet_history_tbl h LEFT JOIN users_tbl u ON u.email=h.email
            LEFT JOIN admin_wallet_adjustments a ON a.history_id=h.id
            LEFT JOIN admin_wallet_adjustments rv ON rv.reversal_history_id=h.id
            LEFT JOIN users_tbl actor ON actor.id=COALESCE(a.actor_id,rv.reversed_by)
            LEFT JOIN users_tbl reverser ON reverser.id=a.reversed_by";
    }
    public function history(int $actor, ?int $userId, array $filters = [], int $page = 1): array {
        $this->assertAdmin($actor); $this->prepare(); $where = []; $values = [];
        if ($userId) { $where[]='u.id=?'; $values[]=$userId; }
        foreach (['from','to'] as $key) if (($filters[$key]??'') !== '') {
            $date = $filters[$key];
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))) throw new RuntimeException('Enter a valid date.',400);
            $where[] = $key === 'from' ? 'h.trans_date>=?' : 'h.trans_date<DATE_ADD(?,INTERVAL 1 DAY)'; $values[]=$date;
        }
        if (!empty($filters['from']) && !empty($filters['to']) && $filters['from']>$filters['to']) throw new RuntimeException('Start date must not be after end date.',400);
        $status = $filters['status']??'';
        if ($status !== '') {
            if (!is_string($status) || !in_array($status,['0','1','3','failed'],true)) throw new RuntimeException('Invalid transaction status.',400);
            if ($status==='failed') $where[]='h.status NOT IN (0,1,3)'; else { $where[]='h.status=?'; $values[]=$status; }
        }
        $search = $filters['search']??'';
        if (!is_string($search)) throw new RuntimeException('Invalid transaction search.',400);
        if ($search !== '') { $where[]='(h.trans_id LIKE ? OR h.email LIKE ? OR a.reason LIKE ? OR rv.reversal_reason LIKE ?)'; array_push($values,...array_fill(0,4,'%'.substr(trim($search),0,120).'%')); }
        $type = $filters['type']??'';
        if ($type !== '' && !in_array($type,['credit','debit','refund','other'],true)) throw new RuntimeException('Invalid transaction type.',400);
        $base = $this->historySql().($where ? ' WHERE '.implode(' AND ',$where) : '');
        $tail = $type !== '' ? ' WHERE ledger.direction=?' : ''; $outerValues=$values; if ($type !== '') $outerValues[]=$type;
        $total = (int)$this->query('SELECT COUNT(*) FROM ('.$base.') ledger'.$tail,$outerValues)->fetchColumn();
        $page = max(1,min(10000,$page));
        $rows = $this->query('SELECT * FROM ('.$base.') ledger'.$tail.' ORDER BY ledger.id DESC LIMIT 50 OFFSET '.(($page-1)*50),$outerValues)->fetchAll(PDO::FETCH_ASSOC);
        return ['transactions'=>$rows,'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/50))];
    }
    public function transaction(int $actor, int $id): ?array {
        $this->assertAdmin($actor); $this->prepare();
        return $this->query($this->historySql().' WHERE h.id=?',[$id])->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
