<?php
namespace Adildata;

use PDO;
use RuntimeException;

require_once __DIR__ . '/ServiceLedger.php';
require_once __DIR__ . '/StorePricing.php';

final class StoreExperience
{
    private bool $ready = false;

    public function __construct(private ServiceLedger $db) {}

    public function prepare(): void
    {
        if ($this->ready) return;
        foreach ([
            "CREATE TABLE IF NOT EXISTS store_locations (
             id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(120) NOT NULL,description VARCHAR(500) NOT NULL,
             image_url VARCHAR(512) NOT NULL,city VARCHAR(80) NOT NULL,latitude DECIMAL(9,6) NULL,longitude DECIMAL(9,6) NULL,
             prep_minutes SMALLINT UNSIGNED NOT NULL,base_fee DECIMAL(14,2) NOT NULL,per_km DECIMAL(14,2) NOT NULL,
             max_km DECIMAL(7,2) NOT NULL,active TINYINT NOT NULL,INDEX store_active(active,id))",
            "CREATE TABLE IF NOT EXISTS store_menu_details (
             product_id INT UNSIGNED PRIMARY KEY,location_id INT UNSIGNED NOT NULL,category VARCHAR(80) NOT NULL,
             image_url VARCHAR(512) NOT NULL,INDEX store_location_menu(location_id,product_id))",
            "CREATE TABLE IF NOT EXISTS store_carts (
             user_id INT PRIMARY KEY,items JSON NOT NULL,promo_code VARCHAR(64) NOT NULL,revision INT UNSIGNED NOT NULL,
             updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS store_saved_addresses (
             id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,label VARCHAR(60) NOT NULL,details JSON NOT NULL,
             INDEX addresses_owner(user_id,id))",
            "CREATE TABLE IF NOT EXISTS store_order_ratings (
             reference VARCHAR(64) CHARACTER SET ascii PRIMARY KEY,user_id INT NOT NULL,location_id INT UNSIGNED NOT NULL,
             stars TINYINT UNSIGNED NOT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX location_ratings(location_id))",
        ] as $sql) $this->db->query($sql . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->ready = true;
    }

    private static function image($value): string
    {
        $url = ServiceLedger::text($value,'image URL',512,false);
        if ($url !== '' && (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME) !== 'https'
            || parse_url($url,PHP_URL_USER) !== null)) throw new RuntimeException('Use an HTTPS image URL.',400);
        return $url;
    }

    public static function coordinates(array $data): ?array
    {
        if (!isset($data['latitude']) && !isset($data['longitude'])) return null;
        $valid = [];
        foreach (['latitude'=>90,'longitude'=>180] as $key=>$max) {
            $value = $data[$key] ?? null;
            if ((!is_string($value)&&!is_int($value)&&!is_float($value)) || !is_numeric($value) || !is_finite((float)$value) || abs((float)$value)>$max) {
                throw new RuntimeException('Enter valid location coordinates.',400);
            }
            $valid[$key] = round((float)$value,6);
        }
        return $valid;
    }

    public static function address($address): array
    {
        if (!is_array($address)) throw new RuntimeException('Enter the delivery address.',400);
        return ['name'=>ServiceLedger::text($address['name'] ?? null,'contact name',120),
            'phone'=>ServiceLedger::phone($address['phone'] ?? null),'address'=>ServiceLedger::text($address['address'] ?? null,'street address',255),
            'city'=>ServiceLedger::text($address['city'] ?? null,'city',80),'state'=>ServiceLedger::text($address['state'] ?? null,'state',80)]
            + (self::coordinates($address) ?? [])
            + (isset($address['location_proof'])?['location_proof'=>ServiceLedger::text($address['location_proof'],'location proof',64)]:[]);
    }

    public static function delivery(array $input): array
    {
        $type=$input['delivery_for'] ?? 'self';
        if (!in_array($type,['self','gift'],true)) throw new RuntimeException('Choose self or gift delivery.',400);
        if (isset($input['notify_recipient']) && !is_bool($input['notify_recipient'])) throw new RuntimeException('Use true or false for recipient SMS.',400);
        return ['delivery_for'=>$type,'rider_note'=>ServiceLedger::text($input['rider_note'] ?? '','rider note',255,false),
            'gift_note'=>$type==='gift'?ServiceLedger::text($input['gift_note'] ?? '','gift note',255,false):'',
            'notify_recipient'=>$type==='gift'&&($input['notify_recipient'] ?? false)];
    }

    public function saveLocation(int $actor,array $input): array
    {
        $this->db->admin($actor);
        $this->prepare();
        $coords=self::coordinates($input);
        $active=filter_var($input['active'] ?? true,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        if ($active===null) throw new RuntimeException('Choose a valid storefront status.',400);
        $values=[ServiceLedger::text($input['name'] ?? null,'store name',120),ServiceLedger::text($input['description'] ?? '','description',500,false),
            self::image($input['image_url'] ?? ''),ServiceLedger::text($input['city'] ?? null,'city',80),$coords['latitude'] ?? null,$coords['longitude'] ?? null,
            ServiceLedger::number($input['prep_minutes'] ?? 0,0,300,'preparation minutes'),
            ServiceLedger::money(ServiceLedger::amount($input['base_fee'] ?? '0',0)),
            ServiceLedger::money(ServiceLedger::amount($input['per_km'] ?? '0',0)),
            ServiceLedger::money(ServiceLedger::amount($input['max_km'] ?? '0',0,9999999)),(int)$active];
        if ($coords===null && ((float)$values[8]>0 || (float)$values[9]>0)) throw new RuntimeException('Set storefront coordinates for distance-based delivery.',400);
        if (isset($input['id'])) {
            $id=ServiceLedger::number($input['id'],1,4294967295,'storefront ID');
            $this->location($id,true);
            $this->db->query('UPDATE store_locations SET name=?,description=?,image_url=?,city=?,latitude=?,longitude=?,prep_minutes=?,base_fee=?,per_km=?,max_km=?,active=? WHERE id=?',[...$values,$id]);
        } else {
            $this->db->query('INSERT INTO store_locations(name,description,image_url,city,latitude,longitude,prep_minutes,base_fee,per_km,max_km,active) VALUES(?,?,?,?,?,?,?,?,?,?,?)',$values);
            $id=(int)$this->db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
        }
        return $this->location($id,true);
    }

    public function location(int $id,bool $hidden=false,bool $lock=false): array
    {
        $this->prepare();
        $row=$this->db->query('SELECT * FROM store_locations WHERE id=?'.($hidden?'':' AND active=1').($lock?' FOR UPDATE':''),[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Storefront not found.',404);
        return $row;
    }

    public function saveMenu(int $actor,array $input): array
    {
        $this->db->admin($actor);
        $this->prepare();
        $product=ServiceLedger::number($input['product_id'] ?? null,1,4294967295,'product ID');
        $location=ServiceLedger::number($input['location_id'] ?? null,1,4294967295,'storefront ID');
        $category=ServiceLedger::text($input['category'] ?? null,'category',80);
        $image=self::image($input['image_url'] ?? '');
        return $this->db->atomic(function () use ($product,$location,$category,$image) {
            if (!$this->db->query('SELECT id FROM service_products WHERE id=? FOR UPDATE',[$product])->fetchColumn()) throw new RuntimeException('Product not found.',404);
            $this->location($location,true,true);
            $this->db->query('INSERT INTO store_menu_details(product_id,location_id,category,image_url) VALUES(?,?,?,?)
                ON DUPLICATE KEY UPDATE location_id=VALUES(location_id),category=VALUES(category),image_url=VALUES(image_url)',[$product,$location,$category,$image]);
            return ['product_id'=>$product,'location_id'=>$location,'category'=>$category,'image_url'=>$image];
        });
    }

    public function discover(array $input,?int $actor=null): array
    {
        if ($actor!==null) $this->db->admin($actor);
        $this->prepare();
        $q=ServiceLedger::text($input['q'] ?? '','search query',80,false);
        $coords=self::coordinates($input);
        $sort=$input['sort'] ?? 'default';
        if (!in_array($sort,['default','top_rated','nearby'],true) || ($sort==='nearby' && !$coords)) throw new RuntimeException('Choose a valid sort and supply coordinates for nearby search.',400);
        $distance=$coords ? 'CASE WHEN l.latitude IS NULL THEN NULL ELSE 6371*ACOS(LEAST(1,GREATEST(-1,COS(RADIANS(?))*COS(RADIANS(l.latitude))*COS(RADIANS(l.longitude)-RADIANS(?))+SIN(RADIANS(?))*SIN(RADIANS(l.latitude))))) END' : 'NULL';
        $values=$coords?[$coords['latitude'],$coords['longitude'],$coords['latitude']]:[];
        $where=$actor===null?'WHERE l.active=1':'WHERE 1=1';
        if ($q!=='') {
            $where.=' AND (LOCATE(?,l.name)>0 OR LOCATE(?,l.description)>0 OR EXISTS(SELECT 1 FROM store_menu_details m JOIN service_products p ON p.id=m.product_id AND p.active=1 WHERE m.location_id=l.id AND (LOCATE(?,p.name)>0 OR LOCATE(?,m.category)>0)))';
            array_push($values,$q,$q,$q,$q);
        }
        $order=match($sort){'top_rated'=>'rating DESC,rating_count DESC', 'nearby'=>'distance_km IS NULL,distance_km', default=>'l.name'};
        $offset=ServiceLedger::number($input['offset'] ?? 0,0,100000,'page offset');
        $rows=$this->db->query("SELECT l.*,COALESCE(r.rating,0) rating,COALESCE(r.rating_count,0) rating_count,$distance distance_km
            FROM store_locations l LEFT JOIN (SELECT location_id,ROUND(AVG(stars),1) rating,COUNT(*) rating_count FROM store_order_ratings GROUP BY location_id) r ON r.location_id=l.id
            $where ORDER BY $order,l.id LIMIT 51 OFFSET $offset",$values)->fetchAll(PDO::FETCH_ASSOC);
        return ['stores'=>array_slice($rows,0,50),'next_offset'=>count($rows)>50?$offset+50:null];
    }

    public function menu(array $input): array
    {
        $id=ServiceLedger::number($input['location_id'] ?? null,1,4294967295,'storefront ID');
        $location=$this->location($id);
        $after=ServiceLedger::number($input['after_id'] ?? 0,0,4294967295,'menu cursor');
        $q=ServiceLedger::text($input['q'] ?? '','search query',80,false);
        $category=ServiceLedger::text($input['category'] ?? '','category',80,false);
        $rows=$this->db->query('SELECT p.*,m.category,m.image_url FROM store_menu_details m JOIN service_products p ON p.id=m.product_id
            WHERE m.location_id=? AND p.active=1 AND m.product_id>? AND (?=\'\' OR LOCATE(?,p.name)>0) AND (?=\'\' OR m.category=?)
            ORDER BY m.product_id LIMIT 101',[$id,$after,$q,$q,$category,$category])->fetchAll(PDO::FETCH_ASSOC);
        $categories=$this->db->query('SELECT DISTINCT m.category FROM store_menu_details m JOIN service_products p ON p.id=m.product_id AND p.active=1 WHERE m.location_id=? ORDER BY m.category',[$id])->fetchAll(PDO::FETCH_COLUMN);
        $stats=$this->db->query('SELECT COALESCE(ROUND(AVG(stars),1),0) rating,COUNT(*) rating_count FROM store_order_ratings WHERE location_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        return ['store'=>$location+$stats,'products'=>array_slice($rows,0,100),'categories'=>$categories,'next_after_id'=>count($rows)>100?(int)$rows[99]['id']:null];
    }

    public function rate(int $user,array $input): array
    {
        $this->prepare();
        $reference=ServiceLedger::text($input['reference'] ?? null,'order reference',64);
        $stars=ServiceLedger::number($input['stars'] ?? null,1,5,'star rating');
        $row=$this->db->query("SELECT details FROM service_fulfilments WHERE kind='store' AND user_id=? AND reference=? AND status='delivered'",[$user,$reference])->fetchColumn();
        $id=$row?(json_decode($row,true)['location_id'] ?? 0):0;
        if (!$id) throw new RuntimeException('A delivered storefront order is required.',404);
        $this->db->query('INSERT INTO store_order_ratings(reference,user_id,location_id,stars) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE stars=VALUES(stars)',[$reference,$user,$id,$stars]);
        return ['reference'=>$reference,'stars'=>$stars];
    }

    public function cart(int $user): array
    {
        $this->prepare();
        $row=$this->db->query('SELECT items,promo_code,revision FROM store_carts WHERE user_id=?',[$user])->fetch(PDO::FETCH_ASSOC);
        return $row ? ['items'=>json_decode($row['items'],true),'promo_code'=>$row['promo_code'],'revision'=>(int)$row['revision']] : ['items'=>[],'promo_code'=>'','revision'=>0];
    }

    public function saveCart(int $user,array $input): array
    {
        $this->prepare();
        $old=ServiceLedger::number($input['revision'] ?? null,0,4294967294,'cart revision');
        $items=$input['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items)>25) throw new RuntimeException('Choose up to 25 cart lines.',400);
        $seen=[];
        $lines=[];
        foreach ($items as $line) {
            if (!is_array($line)) throw new RuntimeException('Use a valid cart item.',400);
            $id=ServiceLedger::number($line['product_id'] ?? null,1,4294967295,'product ID');
            if (isset($seen[$id])) throw new RuntimeException('Combine quantities for identical products.',400);
            $seen[$id]=true;
            $lines[]=['product_id'=>$id,'quantity'=>ServiceLedger::number($line['quantity'] ?? null,1,100,'quantity')];
        }
        $code=$lines?StorePricing::code($input['promo_code'] ?? ''):'';
        return $this->db->atomic(function () use ($user,$old,$lines,$code) {
            $this->db->query("INSERT IGNORE INTO store_carts(user_id,items,promo_code,revision) VALUES(?,'[]','',0)",[$user]);
            $updated=$this->db->query('UPDATE store_carts SET items=?,promo_code=?,revision=revision+1 WHERE user_id=? AND revision=?',[json_encode($lines,JSON_THROW_ON_ERROR),$code,$user,$old]);
            if ($updated->rowCount()!==1) throw new RuntimeException('The cart changed. Reload it and try again.',409);
            return ['items'=>$lines,'promo_code'=>$code,'revision'=>$old+1];
        });
    }

    public function addresses(int $user): array
    {
        $this->prepare();
        $rows=$this->db->query('SELECT id,label,details FROM store_saved_addresses WHERE user_id=? ORDER BY id LIMIT 30',[$user])->fetchAll(PDO::FETCH_ASSOC);
        return ['addresses'=>array_map(fn($row)=>['id'=>(int)$row['id'],'label'=>$row['label']]+json_decode($row['details'],true),$rows)];
    }

    public function addressFor(int $user,$id): array
    {
        $this->prepare();
        $id=ServiceLedger::number($id,1,4294967295,'address ID');
        $details=$this->db->query('SELECT details FROM store_saved_addresses WHERE id=? AND user_id=?',[$id,$user])->fetchColumn();
        if (!$details) throw new RuntimeException('Address not found.',404);
        return json_decode($details,true,512,JSON_THROW_ON_ERROR);
    }

    public function saveAddress(int $user,array $input,bool $remove=false,?StoreProviders $provider=null): array
    {
        $this->prepare();
        $id=isset($input['id'])?ServiceLedger::number($input['id'],1,4294967295,'address ID'):0;
        return $this->db->atomic(function () use ($user,$input,$remove,$id,$provider) {
            $this->db->query('SELECT id FROM users_tbl WHERE id=? FOR UPDATE',[$user]);
            if (($id||$remove) && !$this->db->query('SELECT id FROM store_saved_addresses WHERE id=? AND user_id=?',[$id,$user])->fetchColumn()) throw new RuntimeException('Address not found.',404);
            if ($remove) {
                $this->db->query('DELETE FROM store_saved_addresses WHERE id=? AND user_id=?',[$id,$user]);
                return ['removed'=>true];
            }
            $label=ServiceLedger::text($input['label'] ?? null,'address label',60);
            $details=self::address($input);
            if (self::coordinates($details)!==null) {
                if (!$provider) throw new RuntimeException('Address lookup is unavailable.',503);
                $provider->confirmAddress($details);
            }
            $json=json_encode($details,JSON_THROW_ON_ERROR);
            if ($id) $this->db->query('UPDATE store_saved_addresses SET label=?,details=? WHERE id=? AND user_id=?',[$label,$json,$id,$user]);
            else {
                if ((int)$this->db->query('SELECT COUNT(*) FROM store_saved_addresses WHERE user_id=?',[$user])->fetchColumn()>=30) throw new RuntimeException('Remove an address before adding another.',409);
                $this->db->query('INSERT INTO store_saved_addresses(user_id,label,details) VALUES(?,?,?)',[$user,$label,$json]);
                $id=(int)$this->db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
            }
            return ['id'=>$id,'label'=>$label]+$details;
        });
    }
}
