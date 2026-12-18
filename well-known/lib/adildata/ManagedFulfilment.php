<?php

namespace Adildata;

use PDO;
use RuntimeException;

require_once __DIR__ . '/ServiceLedger.php';
require_once __DIR__ . '/StorePricing.php';
require_once __DIR__ . '/StoreExperience.php';
require_once __DIR__ . '/StoreProviders.php';

final class ManagedFulfilment
{
    private bool $ready = false;
    private StorePricing $pricing;
    private StoreExperience $experience;
    private StoreRewards $rewards;
    private const FLOW = [
        'requested' => ['quoted','cancelled'], 'quoted' => ['quoted','cancelled'],
        'paid' => ['processing','cancelled'], 'processing' => ['dispatched','cancelled'],
        'dispatched' => ['delivered'], 'delivered' => [], 'cancelled' => [],
    ];

    public function __construct(private ServiceLedger $db,private ?StoreProviders $providers=null)
    {
        $this->pricing = new StorePricing($db);
        $this->experience = new StoreExperience($db);
        $this->rewards = new StoreRewards($db);
    }

    public function prepare(): void
    {
        if ($this->ready) return;
        $this->db->query("CREATE TABLE IF NOT EXISTS service_products (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,sku VARCHAR(50) NOT NULL UNIQUE,name VARCHAR(120) NOT NULL,
            description TEXT NOT NULL,price DECIMAL(14,2) NOT NULL,stock INT UNSIGNED NOT NULL,
            active TINYINT NOT NULL DEFAULT 1,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS service_fulfilments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,email VARCHAR(255) NOT NULL,
            kind ENUM('store','parcel') NOT NULL,reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            client_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,payload_hash CHAR(64) CHARACTER SET ascii NOT NULL,
            details JSON NOT NULL,amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            status ENUM('requested','quoted','paid','processing','dispatched','delivered','cancelled') NOT NULL,
            transaction_row_id INT NULL,wallet_id INT NULL,tracking VARCHAR(120) NOT NULL DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY fulfilment_idempotency(user_id,kind,client_key),INDEX fulfilment_status(kind,status,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS service_fulfilment_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNSIGNED NOT NULL,actor INT NOT NULL,
            status VARCHAR(20) NOT NULL,note VARCHAR(255) NOT NULL DEFAULT '',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX fulfilment_events(order_id,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->ready = true;
    }

    public function catalog(?int $admin = null, int $after = 0): array
    {
        if ($admin !== null) $this->db->admin($admin);
        $this->prepare();
        $this->experience->prepare();
        $query = 'SELECT p.*,m.location_id,m.category,m.image_url FROM service_products p LEFT JOIN store_menu_details m ON m.product_id=p.id
            LEFT JOIN store_locations l ON l.id=m.location_id WHERE p.id>?' . ($admin === null ? ' AND p.active=1 AND (m.location_id IS NULL OR l.active=1)' : '') . ' ORDER BY p.id LIMIT 100';
        return ['products'=>$this->db->query($query, [$after])->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function saveProduct(int $actor, array $input): array
    {
        $this->db->admin($actor);
        $this->prepare();
        $id = isset($input['id']) && $input['id'] !== '' ? ServiceLedger::number($input['id'], 1, 4294967295, 'product ID') : null;
        $sku = strtoupper(ServiceLedger::text($input['sku'] ?? null, 'SKU', 50));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,49}$/D', $sku)) throw new RuntimeException('Use a valid SKU.', 400);
        $active = filter_var($input['active'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($active === null) throw new RuntimeException('Use a valid active status.', 400);
        $fields = [$sku,ServiceLedger::text($input['name'] ?? null,'product name',120),
            ServiceLedger::text($input['description'] ?? '', 'description', 4000, false),
            ServiceLedger::money(ServiceLedger::amount($input['price'] ?? null)),
            ServiceLedger::number($input['stock'] ?? null, 0, 1000000, 'stock'),(int) $active];
        $expectedStock = $id === null ? null : ServiceLedger::number($input['expected_stock'] ?? null,0,1000000,'original stock');
        return $this->db->atomic(function () use ($id,$fields,$expectedStock) {
            if ($id !== null) {
                $current = $this->db->query('SELECT stock FROM service_products WHERE id=? FOR UPDATE', [$id])->fetchColumn();
                if ($current === false) throw new RuntimeException('Product not found.',404);
                if ((int) $current !== $expectedStock) throw new RuntimeException('Stock changed while you were editing the product. Reload and try again.',409);
            }
            if ($this->db->query('SELECT id FROM service_products WHERE sku=? AND id<>?', [$fields[0],$id ?? 0])->fetchColumn()) {
                throw new RuntimeException('This SKU is already assigned.', 409);
            }
            try {
                if ($id === null) {
                    $this->db->query('INSERT INTO service_products(sku,name,description,price,stock,active) VALUES(?,?,?,?,?,?)', $fields);
                    $id = (int) $this->db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
                } else {
                    $this->db->query('UPDATE service_products SET sku=?,name=?,description=?,price=?,stock=?,active=? WHERE id=?', [...$fields,$id]);
                }
            } catch (\PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1062) throw new RuntimeException('This SKU is already assigned.',409);
                throw $error;
            }
            return $this->db->query('SELECT * FROM service_products WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        });
    }

    private static function address($address): array
    {
        if (!is_array($address)) throw new RuntimeException('Enter the delivery address.', 400);
        return ['name'=>ServiceLedger::text($address['name'] ?? null,'contact name',120),
            'phone'=>ServiceLedger::phone($address['phone'] ?? null),
            'address'=>ServiceLedger::text($address['address'] ?? null,'street address',255),
            'city'=>ServiceLedger::text($address['city'] ?? null,'city',80),
            'state'=>ServiceLedger::text($address['state'] ?? null,'state',80)];
    }

    private static function lines($items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items)<1 || count($items)>25) {
            throw new RuntimeException('Choose 1 to 25 product lines.', 400);
        }
        $lines = [];
        foreach ($items as $line) {
            if (!is_array($line)) throw new RuntimeException('Enter a valid product line.', 400);
            $id = ServiceLedger::number($line['product_id'] ?? null,1,4294967295,'product ID');
            $quantity = ServiceLedger::number($line['quantity'] ?? null,1,100,'quantity');
            if (isset($lines[$id])) throw new RuntimeException('Combine quantities for identical products.', 400);
            $lines[$id] = $quantity;
        }
        ksort($lines,SORT_NUMERIC);
        return $lines;
    }

    private function products(array $lines, bool $lock,?array $delivery=null): array
    {
        $result = [];
        $total = 0;
        $locationIds = [];
        foreach ($lines as $id => $quantity) {
            $product = $this->db->query('SELECT * FROM service_products WHERE id=? AND active=1' . ($lock?' FOR UPDATE':''), [$id])->fetch(PDO::FETCH_ASSOC);
            if (!$product || (int) $product['stock'] < $quantity) throw new RuntimeException('One or more items are unavailable in the requested quantity.', 409);
            $locationIds[]=(int)$this->db->query('SELECT location_id FROM store_menu_details WHERE product_id=?'.($lock?' FOR UPDATE':''),[$id])->fetchColumn();
            $subtotal = ServiceLedger::amount($product['price'])*$quantity;
            $total += $subtotal;
            $result[] = ['product_id'=>$id,'sku'=>$product['sku'],'name'=>$product['name'],'quantity'=>$quantity,
                'unit_price'=>$product['price'],'subtotal'=>ServiceLedger::money($subtotal)];
        }
        if ($total > 10000000000) throw new RuntimeException('The checkout total exceeds the supported range.', 400);
        $locationIds=array_unique($locationIds);
        if (count($locationIds)>1) throw new RuntimeException('Check out one storefront at a time.',409);
        $quote=['items'=>$result,'amount'=>ServiceLedger::money($total)];
        if (!$locationIds[0]) return $quote;
        $place=$this->experience->location($locationIds[0],false,$lock);
        $quote['location_id']=(int)$place['id'];
        $points=$delivery ? StoreExperience::coordinates($delivery) : null;
        if ((float)$place['per_km']>0 || (float)$place['max_km']>0) {
            if (!$points || !$this->providers) throw new RuntimeException('Select a delivery location to calculate the price.',422);
        }
        $quote['delivery_fee_cents']=ServiceLedger::amount($place['base_fee'],0);
        if ($points && $place['latitude']!==null && $this->providers?->mapsEnabled()) {
            $this->providers->confirmAddress($delivery);
            $route=$this->providers->route(StoreExperience::coordinates($place),$points);
            $meters=$route['distance_meters'];
            $maximum=ServiceLedger::amount($place['max_km'],0)*10;
            if ($maximum && $meters>$maximum) throw new RuntimeException('This address is outside the storefront delivery area.',422);
            $quote['delivery_fee_cents']+=intdiv(ServiceLedger::amount($place['per_km'],0)*$meters+500,1000);
            $quote['distance_meters']=$meters;
            $quote['estimated_arrival_minutes']=(int)$place['prep_minutes']+$route['travel_minutes'];
        } elseif ((float)$place['per_km']>0 || (float)$place['max_km']>0) {
            throw new RuntimeException('Road routing is not configured.',503);
        }
        return $quote;
    }

    private function deliveryAddress(array $input,?int $user): ?array
    {
        if (isset($input['address_id'])) return $this->experience->addressFor($user ?? 0,$input['address_id']);
        return isset($input['delivery']) ? StoreExperience::address($input['delivery']) : null;
    }

    public function storeQuote(array $input,?int $user=null,bool $offers=false): array
    {
        $this->prepare();
        $this->experience->prepare();
        $this->rewards->prepare();
        $products=$this->products(self::lines($input['items'] ?? null),false,$this->deliveryAddress($input,$user));
        $quote=$this->pricing->total($products,StorePricing::code($offers?'':($input['promo_code'] ?? '')),false,$user,!$offers&&($input['auto_apply_offer'] ?? false)===true);
        return $offers?$this->pricing->offers($quote,$user):$quote;
    }

    private function event(int $order, int $actor, string $status, string $note = ''): void
    {
        $this->db->query('INSERT INTO service_fulfilment_events(order_id,actor,status,note) VALUES(?,?,?,?)', [$order,$actor,$status,$note]);
    }

    private function existing(array $user, string $kind, string $key, string $hash): ?array
    {
        $row = $this->db->query('SELECT * FROM service_fulfilments WHERE user_id=? AND kind=? AND client_key=?', [$user['id'],$kind,$key])->fetch(PDO::FETCH_ASSOC);
        if ($row && !hash_equals($row['payload_hash'],$hash)) throw new RuntimeException('This request_id was already used for a different request.', 409);
        return $row ?: null;
    }

    private function insert(array $user, string $kind, string $key, string $hash, array $details, string $status, int $amount = 0): array
    {
        $reference = strtoupper($kind) . '-' . bin2hex(random_bytes(12));
        $payment = $amount && $status==='paid' ? $this->db->debit($user,$amount,$reference,'Store order',$status,$details['delivery']['phone']) : ['id'=>null,'wallet_id'=>null];
        $this->db->query('INSERT INTO service_fulfilments(user_id,email,kind,reference,client_key,payload_hash,details,status,amount,transaction_row_id,wallet_id)
            VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            [$user['id'],$user['email'],$kind,$reference,$key,$hash,json_encode($details,JSON_THROW_ON_ERROR),$status,
                ServiceLedger::money($amount),$payment['id'],$payment['wallet_id']]);
        $row = $this->db->query('SELECT * FROM service_fulfilments WHERE reference=?', [$reference])->fetch(PDO::FETCH_ASSOC);
        $this->event((int) $row['id'],(int) $user['id'],$status);
        return $row;
    }

    private static function output(array $row): array
    {
        $details=json_decode($row['details'],true,512,JSON_THROW_ON_ERROR);
        $status=$row['kind']==='store'&&$row['status']==='quoted'?'awaiting_payment':$row['status'];
        return ['reference'=>$row['reference'],'kind'=>$row['kind'],'user_id'=>(int) $row['user_id'],'status'=>$status,
            'amount'=>$row['amount'],'tracking'=>$row['tracking'],'details'=>$details,
            'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at']];
    }

    public function checkout(array $user, array $input,string $method='wallet'): array
    {
        $this->prepare();
        $this->db->prepare();
        $this->pricing->prepare();
        $this->experience->prepare();
        $this->rewards->prepare();
        $lines = self::lines($input['items'] ?? null);
        $delivery = $this->deliveryAddress($input,(int)$user['id']);
        if (!$delivery) throw new RuntimeException('Enter the delivery address.',400);
        $options=StoreExperience::delivery($input);
        $auto=($input['auto_apply_offer'] ?? false)===true;
        $amount = ServiceLedger::amount($input['quoted_amount'] ?? null,0);
        $code = StorePricing::code($input['promo_code'] ?? '');
        $key = ServiceLedger::key($input['request_id'] ?? null);
        $payload=[$lines,$delivery,$amount,$code];
        if ($options!==StoreExperience::delivery([])||$method!=='wallet'||$auto) $payload[]=[$options,$method,$auto];
        $hash = hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR));
        return $this->db->atomic(function () use ($user,$input,$lines,$delivery,$options,$amount,$key,$hash,$code,$method,$auto) {
            if ($method==='wallet') $this->db->purchaser($user,$input['pin'] ?? null,true);
            elseif (!$this->db->query('SELECT id FROM users_tbl WHERE id=? AND status=1 FOR UPDATE',[$user['id']])->fetchColumn()) throw new RuntimeException('Active account required.',401);
            if ($existing = $this->existing($user,'store',$key,$hash)) return self::output($existing) + ['replayed'=>true];
            if ($method!=='wallet' && $amount===0) throw new RuntimeException('Use wallet checkout for a free order.',400);
            $quote = $this->pricing->total($this->products($lines,true,$delivery),$code,true,(int)$user['id'],$auto);
            if ($quote['amount'] !== ServiceLedger::money($amount)) throw new RuntimeException('Prices changed. Refresh the store quote before checking out.', 409);
            foreach ($lines as $id => $quantity) $this->db->query('UPDATE service_products SET stock=stock-? WHERE id=?', [$quantity,$id]);
            $items = $quote['items'];
            unset($quote['items']);
            $details=['delivery'=>$delivery,'items'=>$items,'pricing'=>$quote,'location_id'=>$quote['location_id'] ?? null,'payment_method'=>$method]+$options;
            if ($method!=='wallet') $details['payment_expires_at']=gmdate('Y-m-d H:i:s',time()+1800);
            $order=$this->insert($user,'store',$key,$hash,$details,$method==='wallet'?'paid':'quoted',$amount);
            $this->rewards->consume((int)$user['id'],$quote['promotion']['code'] ?? '',$order['reference']);
            return self::output($order);
        });
    }

    public function requestParcel(array $user, array $input): array
    {
        $this->prepare();
        $details = ['pickup'=>self::address($input['pickup'] ?? null),'dropoff'=>self::address($input['dropoff'] ?? null),
            'contents'=>ServiceLedger::text($input['contents'] ?? null,'parcel description',240),
            'weight_grams'=>ServiceLedger::number($input['weight_grams'] ?? null,1,100000,'parcel weight in grams')];
        $key = ServiceLedger::key($input['request_id'] ?? null);
        $hash = hash('sha256',json_encode($details,JSON_THROW_ON_ERROR));
        return $this->db->atomic(function () use ($user,$details,$key,$hash) {
            if (!$this->db->query('SELECT id FROM users_tbl WHERE id=? AND status=1 FOR UPDATE', [$user['id']])->fetchColumn()) {
                throw new RuntimeException('Active account required.',401);
            }
            if ($existing = $this->existing($user,'parcel',$key,$hash)) return self::output($existing) + ['replayed'=>true];
            return self::output($this->insert($user,'parcel',$key,$hash,$details,'requested'));
        });
    }

    private function row(string $kind, string $reference, ?int $owner, bool $lock = false): array
    {
        $values = [$kind,$reference];
        if ($owner !== null) $values[] = $owner;
        $row = $this->db->query('SELECT * FROM service_fulfilments WHERE kind=? AND reference=?' . ($owner===null?'':' AND user_id=?')
            . ($lock?' FOR UPDATE':''),$values)->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Order not found.',404);
        return $row;
    }

    public function listing(string $kind, ?int $owner, ?int $admin, array $input): array
    {
        if ($admin !== null) $this->db->admin($admin);
        $this->prepare();
        $reference = $input['reference'] ?? '';
        if ($reference !== '') {
            $row = $this->row($kind,ServiceLedger::text($reference,'reference',64),$owner);
            $events = $this->db->query('SELECT status,created_at' . ($admin===null?'':',actor,note') . ' FROM service_fulfilment_events WHERE order_id=? ORDER BY id',
                    [$row['id']])->fetchAll(PDO::FETCH_ASSOC);
            if ($kind==='store') foreach ($events as &$event) if ($event['status']==='quoted') $event['status']='awaiting_payment';
            unset($event);
            return ['order'=>self::output($row),'events'=>$events];
        }
        $status = $input['status'] ?? '';
        if ($kind==='store'&&$status==='awaiting_payment') $status='quoted';
        if ($status !== '' && (!is_string($status) || !array_key_exists($status,self::FLOW))) throw new RuntimeException('Select a valid status.',400);
        $sql = 'SELECT * FROM service_fulfilments WHERE kind=? AND id<?';
        $before = isset($input['before_id']) ? ServiceLedger::number($input['before_id'],1,4294967295,'page cursor') : PHP_INT_MAX;
        $values = [$kind,$before];
        if ($owner !== null) { $sql .= ' AND user_id=?'; $values[] = $owner; }
        if ($status !== '') { $sql .= ' AND status=?'; $values[] = $status; }
        $rows = $this->db->query($sql.' ORDER BY id DESC LIMIT 50',$values)->fetchAll(PDO::FETCH_ASSOC);
        return ['orders'=>array_map(self::output(...),$rows),'next_before_id'=>count($rows)===50?(int) $rows[49]['id']:null];
    }

    public function payParcel(array $user, array $input): array
    {
        $this->prepare();
        $this->db->prepare();
        $reference = ServiceLedger::text($input['reference'] ?? null,'parcel reference',64);
        $amount = ServiceLedger::money(ServiceLedger::amount($input['quoted_amount'] ?? null));
        return $this->db->atomic(function () use ($user,$input,$reference,$amount) {
            $this->db->purchaser($user,$input['pin'] ?? null,true);
            $row = $this->row('parcel',$reference,(int) $user['id'],true);
            if ($row['amount'] !== $amount) throw new RuntimeException('Confirm the current parcel quote before paying.',409);
            if ($row['transaction_row_id'] && $row['status'] !== 'cancelled') return self::output($row) + ['replayed'=>true];
            if ($row['status'] !== 'quoted') throw new RuntimeException('This parcel is not awaiting payment.',409);
            $phone = self::output($row)['details']['pickup']['phone'];
            $payment = $this->db->debit($user,ServiceLedger::amount($amount),$reference,'Parcel delivery','paid',$phone);
            $this->db->query("UPDATE service_fulfilments SET status='paid',transaction_row_id=?,wallet_id=? WHERE id=?",[$payment['id'],$payment['wallet_id'],$row['id']]);
            $this->event((int) $row['id'],(int) $user['id'],'paid');
            return self::output($this->row('parcel',$reference,(int) $user['id']));
        });
    }

    public function settleOnline(string $reference,string $providerId,string $amount,?bool $withinWindow): string
    {
        $this->prepare();
        $this->db->prepare();
        $this->rewards->prepare();
        return $this->db->atomic(function () use ($reference,$providerId,$amount,$withinWindow) {
            $order=$this->row('store',$reference,null,true);
            $payment=$this->db->query('SELECT settled_id FROM store_checkout_payments WHERE reference=? FOR UPDATE',[$reference])->fetch(PDO::FETCH_ASSOC);
            if (!$payment) throw new RuntimeException('Order payment not found.',404);
            if ($payment['settled_id']===$providerId) return 'processed';
            if ($payment['settled_id']!==null) {
                $this->db->query('INSERT IGNORE INTO store_checkout_exceptions(provider_id,reference,amount,reason) VALUES(?,?,?,?)',[$providerId,$reference,$amount,'extra_payment']);
                return 'review';
            }
            if ($amount!==$order['amount'] || $withinWindow===null) {
                $this->db->query('INSERT IGNORE INTO store_checkout_exceptions(provider_id,reference,amount,reason) VALUES(?,?,?,?)',
                    [$providerId,$reference,$amount,$amount!==$order['amount']?'amount_mismatch':'missing_payment_time']);
                return 'review';
            }
            if ($order['status']==='cancelled' || !$withinWindow) {
                if ($order['status']==='quoted') {
                    $details=self::output($order)['details'];
                    foreach ($details['items'] as $item) $this->db->query('UPDATE service_products SET stock=stock+? WHERE id=?',[$item['quantity'],$item['product_id']]);
                    $this->rewards->release($reference);
                    $this->db->query("UPDATE service_fulfilments SET status='cancelled' WHERE id=?",[$order['id']]);
                    $this->event((int)$order['id'],0,'cancelled','Payment window elapsed');
                }
                $this->db->credit($order['email'],ServiceLedger::amount($amount),'LATE_'.$reference);
                $state='wallet_credited';
            } elseif ($order['status']==='quoted') {
                $this->db->query("UPDATE service_fulfilments SET status='paid' WHERE id=?",[$order['id']]);
                $this->event((int)$order['id'],0,'paid','Verified Flutterwave payment');
                $state='paid';
            } else throw new RuntimeException('Order payment requires review.',409);
            $this->db->query('UPDATE store_checkout_payments SET settled_id=?,settled_state=? WHERE reference=?',[$providerId,$state,$reference]);
            return $state;
        });
    }

    public function change(string $kind, int $actor, array $input, bool $admin): array
    {
        if ($admin) $this->db->admin($actor);
        $this->prepare();
        if ($kind==='store') $this->rewards->prepare();
        $reference = ServiceLedger::text($input['reference'] ?? null,'order reference',64);
        $status = $admin ? ($input['status'] ?? '') : 'cancelled';
        if (!is_string($status)) throw new RuntimeException('Select a valid status.',400);
        $note = $admin ? ServiceLedger::text($input['note'] ?? '', 'note',255,false) : '';
        return $this->db->atomic(function () use ($kind,$actor,$input,$admin,$reference,$status,$note) {
            $row = $this->row($kind,$reference,$admin?null:$actor,true);
            $old = $row['status'];
            if (($input['unpaid_only'] ?? false)===true&&$old!=='quoted'&&$old!=='cancelled') throw new RuntimeException('The order has already been paid.',409);
            if ($status === $old && $status !== 'quoted') return self::output($row) + ['replayed'=>true];
            if (!in_array($status,self::FLOW[$old],true) || ($status==='quoted' && $kind!=='parcel')
                || (!$admin && !in_array($old,['requested','quoted','paid'],true))) {
                throw new RuntimeException('This order cannot move to that status.',409);
            }
            $amount = $status === 'quoted' ? ServiceLedger::money(ServiceLedger::amount($input['amount'] ?? null)) : $row['amount'];
            $tracking = isset($input['tracking']) && $admin ? ServiceLedger::text($input['tracking'],'tracking reference',120,false) : $row['tracking'];
            if ($status === 'cancelled' && $kind === 'store') {
                foreach (self::output($row)['details']['items'] as $item) {
                    $this->db->query('UPDATE service_products SET stock=stock+? WHERE id=?',[$item['quantity'],$item['product_id']]);
                }
                $this->rewards->release($reference);
                $details=self::output($row)['details'];
                if ($old!=='quoted' && in_array($details['payment_method'] ?? '', ['card','bank_transfer'],true)) {
                    $this->db->prepare();
                    $this->db->credit($row['email'],ServiceLedger::amount($row['amount']),'REFUND_'.$reference);
                }
            }
            if ($row['transaction_row_id']) {
                $this->db->prepare();
                if ($status === 'cancelled') $this->db->refund($row,$status);
                else $this->db->updateTransaction($row,$status);
            }
            $this->db->query('UPDATE service_fulfilments SET status=?,amount=?,tracking=? WHERE id=?',[$status,$amount,$tracking,$row['id']]);
            $this->event((int) $row['id'],$actor,$status,$note);
            return self::output($this->row($kind,$reference,$admin?null:$actor));
        });
    }
}
