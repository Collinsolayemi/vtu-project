<?php
namespace Adildata;

use PDO;
use RuntimeException;

final class StoreRewards
{
    private bool $ready=false;
    public function __construct(private ServiceLedger $db) {}

    public function prepare(): void
    {
        if ($this->ready) return;
        $this->db->query("CREATE TABLE IF NOT EXISTS store_reward_settings (
            id TINYINT PRIMARY KEY,loyalty_enabled TINYINT NOT NULL DEFAULT 0,stamp_target TINYINT NOT NULL DEFAULT 4,
            loyalty_discount DECIMAL(14,2) NOT NULL DEFAULT 0,spin_enabled TINYINT NOT NULL DEFAULT 0,
            spin_chance TINYINT NOT NULL DEFAULT 0,spin_discount DECIMAL(14,2) NOT NULL DEFAULT 0,loyalty_since DATETIME NULL
        ) ENGINE=InnoDB");
        $this->db->query('INSERT IGNORE INTO store_reward_settings(id) VALUES(1)');
        $this->db->query("CREATE TABLE IF NOT EXISTS store_reward_claims (
            user_id INT NOT NULL,kind ENUM('spin','loyalty') NOT NULL,period VARCHAR(32) CHARACTER SET ascii NOT NULL,
            code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,discount DECIMAL(14,2) NOT NULL,
            used_by VARCHAR(64) CHARACTER SET ascii NULL,expires_at DATETIME NOT NULL,
            PRIMARY KEY(user_id,kind,period),INDEX store_reward_owner(user_id,used_by)
        ) ENGINE=InnoDB");
        $this->ready=true;
    }

    public function settings(?int $actor=null): array
    {
        if ($actor!==null) $this->db->admin($actor);
        $this->prepare();
        return $this->db->query('SELECT * FROM store_reward_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    }

    public function save(int $actor,array $input): array
    {
        $previous=$this->settings($actor);
        $flag=static function($value): int {
            $enabled=filter_var($value,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
            if ($enabled===null) throw new RuntimeException('Choose a valid rewards status.',400);
            return (int)$enabled;
        };
        $loyalty=$flag($input['loyalty_enabled'] ?? $previous['loyalty_enabled']);
        $spin=$flag($input['spin_enabled'] ?? $previous['spin_enabled']);
        $target=ServiceLedger::number($input['stamp_target'] ?? $previous['stamp_target'],1,50,'stamp target');
        $chance=ServiceLedger::number($input['spin_chance'] ?? $previous['spin_chance'],0,100,'spin win percentage');
        $loyaltyDiscount=ServiceLedger::money(ServiceLedger::amount($input['loyalty_discount'] ?? $previous['loyalty_discount'],$loyalty));
        $spinDiscount=ServiceLedger::money(ServiceLedger::amount($input['spin_discount'] ?? $previous['spin_discount'],$spin));
        $this->db->query('UPDATE store_reward_settings SET loyalty_enabled=?,stamp_target=?,loyalty_discount=?,spin_enabled=?,spin_chance=?,spin_discount=?,
            loyalty_since=IF(loyalty_since IS NULL AND ?=1,UTC_TIMESTAMP(),loyalty_since) WHERE id=1',
            [$loyalty,$target,$loyaltyDiscount,$spin,$chance,$spinDiscount,$loyalty]);
        return $this->settings();
    }

    private function progress(int $user,array $settings): array
    {
        if (!$settings['loyalty_enabled'] || !$settings['loyalty_since']) return [0,0];
        $delivered=(int)$this->db->query("SELECT COUNT(*) FROM service_fulfilments o JOIN service_fulfilment_events e ON e.order_id=o.id AND e.status='delivered'
            WHERE o.user_id=? AND o.kind='store' AND e.created_at>=TIMESTAMPADD(SECOND,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),NOW()),?)",[$user,$settings['loyalty_since']])->fetchColumn();
        $claimed=(int)$this->db->query("SELECT COALESCE(SUM(CAST(SUBSTRING_INDEX(period, ':', -1) AS UNSIGNED)),0) FROM store_reward_claims WHERE user_id=? AND kind='loyalty'",[$user])->fetchColumn();
        return [max(0,$delivered-$claimed),$claimed];
    }

    public function loyalty(int $user): array
    {
        $s=$this->settings();
        [$available]=$this->progress($user,$s);
        return ['enabled'=>(bool)$s['loyalty_enabled'],'stamps'=>$available,'target'=>(int)$s['stamp_target'],
            'claimable'=>(bool)$s['loyalty_enabled']&&$available>=(int)$s['stamp_target'],'spin_enabled'=>(bool)$s['spin_enabled']];
    }

    public function claim(int $user,string $kind,array $input): array
    {
        $s=$this->settings();
        if (!$s[$kind.'_enabled']) throw new RuntimeException('This reward is disabled.',409);
        return $this->db->atomic(function () use ($user,$kind,$input,$s) {
            $this->db->query('SELECT id FROM users_tbl WHERE id=? FOR UPDATE',[$user]);
            $discount=$s[$kind.'_discount'];
            if ($kind==='spin') {
                $cart=$this->db->query('SELECT items FROM store_carts WHERE user_id=?',[$user])->fetchColumn();
                if (!$cart||!json_decode($cart,true)) throw new RuntimeException('Add an item to your saved cart before spinning.',409);
                $period='day:'.gmdate('Y-m-d');
            } else {
                $key=ServiceLedger::key($input['request_id'] ?? null);
                $prefix=substr(hash('sha256',$key),0,24).':';
                $old=$this->db->query("SELECT code,discount,expires_at FROM store_reward_claims WHERE user_id=? AND kind='loyalty' AND period LIKE ?",[$user,$prefix.'%'])->fetch(PDO::FETCH_ASSOC);
                if ($old) return $old+['replayed'=>true];
                [$available]=$this->progress($user,$s);
                if ($available<(int)$s['stamp_target']) throw new RuntimeException('More delivered orders are needed for this reward.',409);
                $period=$prefix.$s['stamp_target'];
            }
            $old=$this->db->query('SELECT code,discount,expires_at FROM store_reward_claims WHERE user_id=? AND kind=? AND period=?',[$user,$kind,$period])->fetch(PDO::FETCH_ASSOC);
            if ($old) return $old+['replayed'=>true];
            $won=$kind==='loyalty'||random_int(1,100)<=(int)$s['spin_chance'];
            $code=$won?'RWD-'.strtoupper(bin2hex(random_bytes(10))):null;
            $expiry=gmdate('Y-m-d H:i:s',time()+($kind==='spin'?86400:30*86400));
            $this->db->query('INSERT INTO store_reward_claims(user_id,kind,period,code,discount,expires_at) VALUES(?,?,?,?,?,?)',
                [$user,$kind,$period,$code,$won?$discount:'0.00',$expiry]);
            return ['code'=>$code,'discount'=>$won?$discount:'0.00','expires_at'=>$expiry];
        });
    }

    public function offer(int $user,string $code,bool $lock=false): ?array
    {
        $result=$this->db->query("SELECT c.code,IF(c.kind='spin','Spin reward','Loyalty reward') title,c.discount,0 minimum_subtotal
            FROM store_reward_claims c JOIN store_reward_settings s ON s.id=1 WHERE c.user_id=? AND c.code=? AND c.used_by IS NULL
            AND c.expires_at>UTC_TIMESTAMP() AND IF(c.kind='spin',s.spin_enabled,s.loyalty_enabled)=1".($lock?' FOR UPDATE':''),[$user,$code])->fetch(PDO::FETCH_ASSOC);
        return $result?:null;
    }

    public function offers(int $user): array
    {
        return $this->db->query("SELECT c.code,IF(c.kind='spin','Spin reward','Loyalty reward') title,c.discount,0 minimum_subtotal
            FROM store_reward_claims c JOIN store_reward_settings s ON s.id=1 WHERE c.user_id=? AND c.code IS NOT NULL AND c.used_by IS NULL
            AND c.expires_at>UTC_TIMESTAMP() AND IF(c.kind='spin',s.spin_enabled,s.loyalty_enabled)=1 ORDER BY discount DESC,code LIMIT 50",[$user])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function consume(int $user,string $code,string $reference): void
    {
        if (str_starts_with($code,'RWD-') && $this->db->query('UPDATE store_reward_claims SET used_by=? WHERE user_id=? AND code=? AND used_by IS NULL',
            [$reference,$user,$code])->rowCount()!==1) throw new RuntimeException('The reward has already been used.',409);
    }

    public function release(string $reference): void
    {
        $this->db->query('UPDATE store_reward_claims SET used_by=NULL WHERE used_by=?',[$reference]);
    }
}
