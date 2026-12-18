<?php

namespace Adildata;

use PDO;
use RuntimeException;

require_once __DIR__ . '/ServiceLedger.php';
require_once __DIR__ . '/StoreRewards.php';

final class StorePricing
{
    private bool $ready = false;

    public function __construct(private ServiceLedger $db)
    {
    }

    public function prepare(): void
    {
        if ($this->ready) return;
        $this->db->query("CREATE TABLE IF NOT EXISTS store_checkout_settings (
            id TINYINT PRIMARY KEY,delivery_fee DECIMAL(14,2) NOT NULL,service_fee DECIMAL(14,2) NOT NULL,
            vat_rate DECIMAL(5,2) NOT NULL,updated_by INT NULL,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("INSERT IGNORE INTO store_checkout_settings(id,delivery_fee,service_fee,vat_rate) VALUES(1,0,0,0)");
        $this->db->query("CREATE TABLE IF NOT EXISTS store_promotions (
            code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,title VARCHAR(120) NOT NULL,
            discount DECIMAL(14,2) NOT NULL,minimum_subtotal DECIMAL(14,2) NOT NULL,
            active TINYINT NOT NULL,updated_by INT NOT NULL,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS store_promotion_options (
            code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,location_id INT UNSIGNED NULL,
            auto_apply TINYINT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB");
        $this->ready = true;
    }

    private function fees(bool $lock = false): array
    {
        return $this->db->query('SELECT delivery_fee,service_fee,vat_rate FROM store_checkout_settings WHERE id=1' . ($lock?' FOR UPDATE':''))->fetch(PDO::FETCH_ASSOC);
    }

    public static function code($value): string
    {
        $code = strtoupper(ServiceLedger::text($value,'promo code',32,false));
        if ($code !== '' && !preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/D',$code)) throw new RuntimeException('Enter a valid promo code.',400);
        return $code;
    }

    public function total(array $quote, string $code, bool $lock,?int $user=null,bool $auto=false): array
    {
        $this->prepare();
        $fees = $this->fees($lock);
        $subtotal = ServiceLedger::amount($quote['amount']);
        $delivery = $quote['delivery_fee_cents'] ?? ServiceLedger::amount($fees['delivery_fee'],0);
        $service = ServiceLedger::amount($fees['service_fee'],0);
        $rate = ServiceLedger::amount($fees['vat_rate'],0,10000);
        // The VAT setting applies to the service fee. Product prices and delivery are tax-inclusive.
        $vat = intdiv($service*$rate+5000,10000);
        $discount = 0;
        $promo = null;
        $location=$quote['location_id'] ?? 0;
        if ($code !== '' || $auto) {
            if (str_starts_with($code,'RWD-') && $user!==null) {
                $promo=(new StoreRewards($this->db))->offer($user,$code,$lock);
            } else {
                $sql='SELECT p.code,p.title,p.discount,p.minimum_subtotal FROM store_promotions p
                    LEFT JOIN store_promotion_options o ON o.code=p.code WHERE p.active=1 AND (o.location_id IS NULL OR o.location_id=?)';
                $args=[$location];
                if ($code!=='') { $sql.=' AND p.code=?'; $args[]=$code; }
                else { $sql.=' AND o.auto_apply=1 AND p.minimum_subtotal<=? ORDER BY p.discount DESC,p.code LIMIT 1'; $args[]=ServiceLedger::money($subtotal); }
                $promo=$this->db->query($sql.($lock?' FOR UPDATE':''),$args)->fetch(PDO::FETCH_ASSOC);
            }
            if (($code!==''&&!$promo) || ($promo&&$subtotal < ServiceLedger::amount($promo['minimum_subtotal'],0))) {
                throw new RuntimeException('This promo code is unavailable for this cart.',409);
            }
            if ($promo) $discount = min($subtotal,ServiceLedger::amount($promo['discount']));
        }
        $total = $subtotal+$delivery+$service+$vat-$discount;
        if ($total > 10000000000) throw new RuntimeException('The checkout total exceeds the supported range.',400);
        $amount = ServiceLedger::money($total);
        return ['items'=>$quote['items'],'item_subtotal'=>ServiceLedger::money($subtotal),'delivery_fee'=>ServiceLedger::money($delivery),
            'service_fee'=>ServiceLedger::money($service),'vat'=>ServiceLedger::money($vat),'discount'=>ServiceLedger::money($discount),
            'promotion'=>$promo ? ['code'=>$promo['code'],'title'=>$promo['title']] : null,'amount'=>$amount,'total'=>$amount]
            + array_intersect_key($quote,array_flip(['location_id','distance_meters','estimated_arrival_minutes']));
    }

    public function offers(array $quote,int $user): array
    {
        $this->prepare();
        $rewards=new StoreRewards($this->db);
        $rewards->prepare();
        $promotions=$this->db->query('SELECT p.code,p.title,p.discount,p.minimum_subtotal,COALESCE(o.auto_apply,0) auto_apply FROM store_promotions p
            JOIN store_promotion_options o ON o.code=p.code AND o.auto_apply=1 WHERE p.active=1 AND p.minimum_subtotal<=? AND (o.location_id IS NULL OR o.location_id=?)
            ORDER BY p.discount DESC,p.code LIMIT 50',[$quote['item_subtotal'],$quote['location_id'] ?? 0])->fetchAll(PDO::FETCH_ASSOC);
        return ['offers'=>array_merge($promotions,$rewards->offers($user))];
    }

    public function settings(int $actor): array
    {
        $this->db->admin($actor);
        $this->prepare();
        return ['fees'=>$this->fees(),'promotions'=>$this->db->query('SELECT p.*,o.location_id,COALESCE(o.auto_apply,0) auto_apply FROM store_promotions p LEFT JOIN store_promotion_options o ON o.code=p.code ORDER BY p.code LIMIT 100')->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function save(int $actor,array $input): array
    {
        $this->db->admin($actor);
        $this->prepare();
        if (($input['type'] ?? '') === 'fees') {
            $delivery = ServiceLedger::money(ServiceLedger::amount($input['delivery_fee'] ?? null,0));
            $service = ServiceLedger::money(ServiceLedger::amount($input['service_fee'] ?? null,0));
            $vat = ServiceLedger::money(ServiceLedger::amount($input['vat_rate'] ?? null,0,10000));
            $this->db->query('UPDATE store_checkout_settings SET delivery_fee=?,service_fee=?,vat_rate=?,updated_by=? WHERE id=1',[$delivery,$service,$vat,$actor]);
            return $this->settings($actor);
        }
        if (($input['type'] ?? '') !== 'promotion') throw new RuntimeException('Select fees or promotion.',400);
        $code = self::code($input['code'] ?? '');
        $active = filter_var($input['active'] ?? true,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        if ($code === '' || str_starts_with($code,'RWD-') || $active === null) throw new RuntimeException('Enter a valid promotion code and active status.',400);
        $title = ServiceLedger::text($input['title'] ?? null,'promotion title',120);
        $discount = ServiceLedger::money(ServiceLedger::amount($input['discount'] ?? null));
        $minimum = ServiceLedger::money(ServiceLedger::amount($input['minimum_subtotal'] ?? null,0));
        $auto=filter_var($input['auto_apply'] ?? false,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        if ($auto===null) throw new RuntimeException('Choose a valid automatic offer setting.',400);
        $location=isset($input['location_id'])&&$input['location_id']!==''?ServiceLedger::number($input['location_id'],1,4294967295,'storefront ID'):null;
        if ($location!==null) {
            require_once __DIR__ . '/StoreExperience.php';
            (new StoreExperience($this->db))->location($location,true);
        }
        $this->db->atomic(function () use ($code,$title,$discount,$minimum,$active,$actor,$auto,$location,$input) {
            $this->db->query('INSERT INTO store_promotions(code,title,discount,minimum_subtotal,active,updated_by) VALUES(?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE title=VALUES(title),discount=VALUES(discount),minimum_subtotal=VALUES(minimum_subtotal),active=VALUES(active),updated_by=VALUES(updated_by)',
            [$code,$title,$discount,$minimum,(int) $active,$actor]);
            if (array_key_exists('auto_apply',$input)||array_key_exists('location_id',$input)) $this->db->query(
                'INSERT INTO store_promotion_options(code,location_id,auto_apply) VALUES(?,?,?)
                ON DUPLICATE KEY UPDATE location_id=VALUES(location_id),auto_apply=VALUES(auto_apply)',[$code,$location,(int)$auto]);
        });
        return $this->settings($actor);
    }

}
