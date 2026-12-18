<?php
namespace Adildata;
use PDO;
use RuntimeException;
use Throwable;

final class ReferralManager {
    private object $db;
    private bool $ready = false;
    public function __construct(object $db) { $this->db = $db; }
    private function query(string $sql, array $values = []) { $s = $this->db->prepare($sql); $s->execute($values); return $s; }
    public static function cents($value): int {
        if ((!is_string($value) && !is_int($value) && !is_float($value)) || !preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/D', (string) $value, $parts)) throw new RuntimeException('Enter a non-negative amount with at most two decimal places.', 400);
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }
    public static function money(int $cents): string { return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT); }
    public static function link(string $code = ''): string {
        $url = 'https://play.google.com/store/apps/details?id=ng.com.adildatah';
        $code = trim($code);
        if ($code === '' || strlen($code) > 255 || preg_match('/[^\x20-\x7E]/', $code)) return $url;

        $referrer = 'referral_code=' . rawurlencode($code);
        return $url . '&referrer=' . rawurlencode($referrer);
    }
    public function prepare(): void {
        if ($this->ready) return;
        if ($this->db->inTransaction()) throw new RuntimeException('Prepare referral storage before a purchase.', 503);
        if(!$this->query("SHOW COLUMNS FROM transactions_tbl LIKE 'referral_service'")->fetch()){
            try{$this->db->exec('ALTER TABLE transactions_tbl ADD COLUMN referral_service VARCHAR(20) NULL DEFAULT NULL');}
            catch(Throwable $error){if(!$this->query("SHOW COLUMNS FROM transactions_tbl LIKE 'referral_service'")->fetch())throw $error;}
        }
        try { if ($this->query("SELECT value FROM referral_system_state WHERE name='codes_version'")->fetchColumn() === '1') { $this->ready = true; return; } } catch (Throwable $error) {}
        foreach ([
            "CREATE TABLE IF NOT EXISTS referral_system_state(name VARCHAR(64) PRIMARY KEY,value VARCHAR(255) NOT NULL) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS referral_codes(user_id INT PRIMARY KEY,code VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS referral_code_aliases(alias VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,user_id INT NOT NULL,INDEX idx_alias_owner(user_id)) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS referral_commission_rates(user_id INT PRIMARY KEY,rate_type ENUM('fixed','percentage') NOT NULL,rate_value DECIMAL(14,2) NOT NULL DEFAULT 0.00,enabled TINYINT DEFAULT 1,updated_by INT NOT NULL,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS referral_commission_events(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,purchase_id BIGINT UNSIGNED NOT NULL UNIQUE,referrer_id INT NULL,buyer_id INT NULL,reference VARCHAR(100) NOT NULL,purchase_amount DECIMAL(14,2) NOT NULL,rate_type VARCHAR(20) NULL,rate_value DECIMAL(14,2) NULL,earn_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,status ENUM('pending','credited','skipped','reversed') NOT NULL,note VARCHAR(255) NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,reversed_at TIMESTAMP NULL,reversed_by INT NULL,INDEX idx_event_owner(referrer_id,id)) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS referal_tbl(id INT AUTO_INCREMENT PRIMARY KEY,referal VARCHAR(255) NOT NULL,referee VARCHAR(255) NOT NULL,status TINYINT DEFAULT 1,date_refer TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX idx_referal(referal)) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS referal_earn_transaction_tbl(id INT AUTO_INCREMENT PRIMARY KEY,buyer_email VARCHAR(255) NOT NULL,referal_email VARCHAR(255) NOT NULL,earn_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,trans_id VARCHAR(255) NOT NULL,date_trans TIMESTAMP DEFAULT CURRENT_TIMESTAMP,status TINYINT DEFAULT 1) ENGINE=InnoDB",
        ] as $sql) $this->db->exec($sql);
        foreach (['referal_earn_transaction_tbl' => ['earn_amount'], 'wallet_tbl' => ['balance'], 'wallet_history_tbl' => ['trans_amount','available_balance'],'transactions_tbl'=>['amount','real_amount']] as $table => $fields) foreach ($fields as $field) {
            $type=$this->query('SELECT COLUMN_TYPE FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$field])->fetchColumn();
            if ($type && !preg_match('/^decimal\(14,2\)$/i', $type)) $this->db->exec("ALTER TABLE $table MODIFY $field DECIMAL(14,2) NOT NULL DEFAULT 0.00");
        }
        $this->db->beginTransaction();
        try {
            $this->query("INSERT IGNORE INTO referral_system_state(name,value) VALUES('codes_version','0')");
            if ($this->query("SELECT value FROM referral_system_state WHERE name='codes_version' FOR UPDATE")->fetchColumn() !== '1') {
                foreach ($this->query('SELECT id,referal_token FROM users_tbl ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC) as $u) $this->assignCode((int)$u['id'], (string)($u['referal_token'] ?? ''));
                $this->db->exec('UPDATE referal_tbl r JOIN referral_code_aliases a ON a.alias=r.referal JOIN referral_codes c ON c.user_id=a.user_id SET r.referal=c.code');
                $this->db->exec('UPDATE referal_tbl r JOIN referral_code_aliases a ON a.alias=r.referee JOIN referral_codes c ON c.user_id=a.user_id SET r.referee=c.code');
                $this->query("INSERT IGNORE INTO referral_system_state(name,value) SELECT 'commission_start_id',CAST(COALESCE(MAX(id),0) AS CHAR) FROM transactions_tbl");
                $this->query("UPDATE referral_system_state SET value='1' WHERE name='codes_version'");
            }
            $this->db->commit(); $this->ready = true;
        } catch (Throwable $error) { $this->db->rollBack(); throw $error; }
    }
    private function assignCode(int $userId, string $old): string {
        $existing = $this->query('SELECT code FROM referral_codes WHERE user_id=?', [$userId])->fetchColumn();
        $code = $existing ?: 'ADL' . str_pad(strtoupper(base_convert((string)$userId,10,36)),6,'0',STR_PAD_LEFT) . strtoupper(bin2hex(random_bytes(2)));
        if (!$existing) $this->query('INSERT INTO referral_codes(user_id,code) VALUES(?,?)', [$userId,$code]);
        if ($old !== '' && $old !== $code) {
            $alias = preg_match('/^[a-f0-9]{32}$/iD',$old) ? strtolower($old) : $old;
            $owner = $this->query('SELECT user_id FROM referral_code_aliases WHERE alias=?',[$alias])->fetchColumn();
            if ($owner !== false && (int)$owner !== $userId) throw new RuntimeException('Duplicate existing referral codes must be resolved before migration.',409);
            $this->query('INSERT IGNORE INTO referral_code_aliases(alias,user_id) VALUES(?,?)',[$alias,$userId]);
        }
        $this->query('UPDATE users_tbl SET referal_token=? WHERE id=?',[$code,$userId]);
        return $code;
    }
    public function code(int $userId): string {
        $this->prepare();
        $code = $this->query('SELECT code FROM referral_codes WHERE user_id=?',[$userId])->fetchColumn();
        if ($code) return $code;
        $owned = !$this->db->inTransaction(); if ($owned) $this->db->beginTransaction();
        try {
            $u = $this->query('SELECT id,referal_token FROM users_tbl WHERE id=? FOR UPDATE',[$userId])->fetch(PDO::FETCH_ASSOC);
            if (!$u) throw new RuntimeException('User not found.',404);
            $code = $this->assignCode($userId,(string)($u['referal_token'] ?? ''));
            if ($owned) $this->db->commit(); return $code;
        } catch (Throwable $error) { if ($owned) $this->db->rollBack(); throw $error; }
    }
    public function resolve(string $input): ?array {
        $this->prepare(); $input = trim($input);
        if ($input === '' || strlen($input)>255) return null;
        $alias = preg_match('/^[a-f0-9]{32}$/iD',$input) ? strtolower($input) : $input;
        return $this->query('SELECT u.id,u.email,c.code FROM users_tbl u JOIN referral_codes c ON c.user_id=u.id WHERE u.status=1 AND (c.code=? OR u.id=(SELECT user_id FROM referral_code_aliases WHERE alias=?)) LIMIT 1',[strtoupper($input),$alias])->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public function recordReferral(string $input,int $buyerId): void {
        $parent = $this->resolve($input);
        if (!$parent || (int)$parent['id']===$buyerId) throw new RuntimeException('Invalid referral code.',400);
        $code = $this->code($buyerId);
        if (!$this->query('SELECT id FROM referal_tbl WHERE referee=? LIMIT 1',[$code])->fetchColumn()) $this->query('INSERT INTO referal_tbl(referal,referee) VALUES(?,?)',[$parent['code'],$code]);
    }
    public function registerUser(array $input): array {
        $this->prepare();
        if (!empty($input['fullName']) && is_string($input['fullName']) && empty($input['sname'])) { $names=explode(' ',trim($input['fullName']),2); $input['sname']=$names[0]; $input['oname']=$names[1]??''; }
        foreach (['email','password','sname','phone'] as $field) if (!isset($input[$field]) || !is_string($input[$field]) || trim($input[$field])==='') throw new RuntimeException($field.' is required.',400);
        $email=trim($input['email']);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.',400);
        if (strlen($input['password'])<8 || strlen($input['password'])>72) throw new RuntimeException('Password must contain 8 to 72 bytes.',400);
        $pin=$input['pin']??'';
        if (!is_string($pin) || ($pin!=='' && !preg_match('/^[0-9]{4}$/D',$pin))) throw new RuntimeException('PIN must be exactly 4 digits.',400);
        $ref=$input['referal']??$input['referral_code']??$input['join_with_referal']??'';
        if (!is_string($ref) || ($ref!=='' && !$this->resolve($ref))) throw new RuntimeException('Invalid referral code.',400);
        $lock='adildata_signup_'.substr(hash('sha256',strtolower($email)),0,40);
        if ((int)$this->query('SELECT GET_LOCK(?,10)',[$lock])->fetchColumn()!==1) throw new RuntimeException('Registration is busy. Please retry.',503);
        try {
            $this->db->beginTransaction();
            if ($this->query('SELECT id FROM users_tbl WHERE email=? LIMIT 1 FOR UPDATE',[$email])->fetchColumn()) throw new RuntimeException('Email already registered.',400);
            $fields=['email'=>$email,'password'=>password_hash($input['password'],PASSWORD_DEFAULT),'sname'=>trim($input['sname']),'oname'=>is_string($input['oname']??'')?trim($input['oname']??''):'','phone'=>trim($input['phone']),'state'=>is_string($input['state']??'')?trim($input['state']??''):'','pin'=>$pin===''?null:md5($pin),'has_pin'=>$pin===''?'0':'1','admin_role'=>'3','super_admin'=>0,'status'=>1,'referal_token'=>null];
            $columns=$this->query('SHOW COLUMNS FROM users_tbl')->fetchAll(PDO::FETCH_ASSOC);
            $fields=array_intersect_key($fields,array_flip(array_column($columns,'Field')));
            foreach ($columns as $c) if ($c['Null']==='NO' && $c['Default']===null && strpos($c['Extra'],'auto_increment')===false && !array_key_exists($c['Field'],$fields)) $fields[$c['Field']]=preg_match('/int|decimal|float|double/',$c['Type'])?0:'';
            $this->query('INSERT INTO users_tbl('.implode(',',array_keys($fields)).') VALUES('.implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
            $id=(int)$this->db->lastInsertId(); $code=$this->code($id); $wallet=['user_id'=>$email,'balance'=>'0.00','status'=>1];
            foreach ($this->query('SHOW COLUMNS FROM wallet_tbl')->fetchAll(PDO::FETCH_ASSOC) as $c) if ($c['Null']==='NO' && $c['Default']===null && strpos($c['Extra'],'auto_increment')===false && !array_key_exists($c['Field'],$wallet)) $wallet[$c['Field']]=preg_match('/int|decimal|float|double/',$c['Type'])?0:'';
            $this->query('INSERT INTO wallet_tbl('.implode(',',array_keys($wallet)).') VALUES('.implode(',',array_fill(0,count($wallet),'?')).')',array_values($wallet));
            if ($ref!=='') $this->recordReferral($ref,$id);
            $this->db->commit();
            return ['success'=>true,'message'=>'Registration successful.','user_id'=>$id,'referral_code'=>$code,'haspin'=>$pin!==''];
        } catch (Throwable $error) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $error; }
        finally { $this->query('SELECT RELEASE_LOCK(?)',[$lock]); }
    }
    public function assertAdmin(int $actor): void {
        $u = $this->query('SELECT admin_role,status FROM users_tbl WHERE id=?',[$actor])->fetch(PDO::FETCH_ASSOC);
        if (!$u || (int)$u['status']!==1 || !in_array('1',array_map('trim',explode(',',(string)$u['admin_role'])),true)) throw new RuntimeException('Administrator access required.',403);
    }
    public function setRate(int $userId,string $type,$value,bool $enabled,int $actor): array {
        $this->prepare(); $this->assertAdmin($actor); $this->code($userId);
        if (!in_array($type,['fixed','percentage'],true)) throw new RuntimeException('Select fixed or percentage commission.',400);
        $cents = self::cents($value);
        if ($type==='percentage' && $cents>10000) throw new RuntimeException('Percentage must be between 0 and 100.',400);
        $this->query('INSERT INTO referral_commission_rates(user_id,rate_type,rate_value,enabled,updated_by) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE rate_type=VALUES(rate_type),rate_value=VALUES(rate_value),enabled=VALUES(enabled),updated_by=VALUES(updated_by)',[$userId,$type,self::money($cents),$enabled?1:0,$actor]);
        return ['user_id'=>$userId,'rate_type'=>$type,'rate_value'=>(float)self::money($cents),'enabled'=>$enabled];
    }
    public function processPurchase(int $purchaseId): array {
        $this->prepare();
        $initial=$this->query('SELECT id,email,request_id FROM transactions_tbl WHERE id=?',[$purchaseId])->fetch(PDO::FETCH_ASSOC);
        if(!$initial)return ['credited'=>false];
        $reference=trim((string)($initial['request_id']??''));
        $database=(string)$this->query('SELECT DATABASE()')->fetchColumn();
        $lock='adildata_refpay_'.substr(hash('sha256',$database.'|'.strtolower($initial['email']).'|'.($reference!==''?$reference:'#'.$purchaseId)),0,40);
        if((int)$this->query('SELECT GET_LOCK(?,10)',[$lock])->fetchColumn()!==1)throw new RuntimeException('Referral processing is busy. Please retry.',503);
        try {
            $this->db->beginTransaction();
            $p = $this->query('SELECT * FROM transactions_tbl WHERE id=? FOR UPDATE',[$purchaseId])->fetch(PDO::FETCH_ASSOC);
            if (!$p || !self::confirmedPurchase($p)) { $this->db->rollBack(); return ['credited'=>false]; }
            $existing = $this->query('SELECT id,status,earn_amount FROM referral_commission_events WHERE purchase_id=? FOR UPDATE',[$purchaseId])->fetch(PDO::FETCH_ASSOC) ?: null;
            if(!self::eligibleService($p)){
                $this->skipPurchase($p,$existing,'Service is excluded by the referral commission policy.');$this->db->commit();return ['credited'=>false,'excluded'=>true,'amount'=>0.0];
            }
            if ($existing) {
                $this->db->rollBack();
                if ($existing['status']==='pending') return $this->postCredit((int)$existing['id']);
                return ['credited'=>$existing['status']==='credited','replayed'=>true,'amount'=>(float)$existing['earn_amount']];
            }
            if($reference!==''){
                $duplicates=$this->query('SELECT e.id,e.status,t.product_name,t.referral_service FROM referral_commission_events e JOIN transactions_tbl t ON t.id=e.purchase_id WHERE t.email=? AND BINARY t.request_id=BINARY ? AND t.id<>? ORDER BY t.id',[$p['email'],$reference,$purchaseId])->fetchAll(PDO::FETCH_ASSOC);
                $duplicate=null;foreach($duplicates as $candidate)if(self::eligibleService($candidate)){$duplicate=$candidate;break;}
                if($duplicate){$this->skipPurchase($p,null,'Duplicate buyer/payment reference; the original earning is retained.');$this->db->commit();return ['credited'=>false,'replayed'=>true,'amount'=>0.0];}
            }
            $buyer = $this->query('SELECT id,referal_token FROM users_tbl WHERE email=? AND status=1 LIMIT 1',[$p['email']])->fetch(PDO::FETCH_ASSOC);
            $active = $this->query("SHOW COLUMNS FROM referal_tbl LIKE 'status'")->fetch() ? 'r.status=1 AND ' : '';
            $parent = $buyer ? $this->query("SELECT u.id,u.email FROM referal_tbl r JOIN users_tbl u ON u.referal_token=r.referal WHERE r.referee=? AND u.status=1 AND u.id<>? AND $active r.date_refer<=? ORDER BY r.date_refer,r.id LIMIT 1",[$buyer['referal_token'],$buyer['id'],$p['transaction_date']??date('Y-m-d H:i:s')])->fetch(PDO::FETCH_ASSOC) : null;
            $rate = $parent ? $this->query('SELECT * FROM referral_commission_rates WHERE user_id=? FOR UPDATE',[$parent['id']])->fetch(PDO::FETCH_ASSOC) : null;
            $amount = self::cents((string)$p['amount']); $earning = 0;
            if ($rate && (int)$rate['enabled']===1) $earning = $rate['rate_type']==='fixed' ? self::cents($rate['rate_value']) : intdiv($amount*self::cents($rate['rate_value'])+5000,10000);
            $ref = 'REF_'.$purchaseId;
            // Save the calculation before posting so a retry retains this rate.
            $this->query('INSERT INTO referral_commission_events(purchase_id,referrer_id,buyer_id,reference,purchase_amount,rate_type,rate_value,earn_amount,status,note) VALUES(?,?,?,?,?,?,?,?,?,?)',[$purchaseId,$parent['id']??null,$buyer['id']??null,$ref,self::money($amount),$rate['rate_type']??null,$rate['rate_value']??null,self::money($earning),$earning>0?'pending':'skipped',$earning>0?'Awaiting wallet credit.':'No active referral commission for this purchase.']);
            $id = (int)$this->db->lastInsertId(); $this->db->commit();
            if ($earning>0) return $this->postCredit($id);
            return ['credited'=>$earning>0,'earning_id'=>$id,'amount'=>(float)self::money($earning)];
        } catch (Throwable $error) { if($this->db->inTransaction())$this->db->rollBack(); throw $error; }
        finally{$this->query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }
    public static function eligibleService(array $purchase):bool {
        $category=$purchase['referral_service']??null;
        if($category!==null&&$category!=='')return in_array(strtolower(trim((string)$category)),['data','verification','nin','bvn'],true);
        // Only legacy rows without server classification use the conservative name fallback.
        $name=trim(preg_replace('/[^a-z0-9]+/',' ',strtolower(strip_tags((string)($purchase['product_name']??'')))));
        if(preg_match('/\b(airtime|recharge|electricity|electric|dstv|gotv|startimes|television|education|waec|neco|nabteb|nbais|jamb|cac|registration|funding|transfer|withdrawal|refund|reversal|wallet|commission|bonus)\b/',$name))return false;
        return (bool)preg_match('/\b(data|sme|cg|coupon|nin|bvn|verification)\b|^phone (search|link)\b|^\d+(?:\.\d+)?\s*(gb|mb|tb)\b/',$name);
    }
    public static function confirmedPurchase(array $purchase):bool {
        if((int)($purchase['status']??0)!==1||(int)($purchase['is_bill']??0)!==1||(float)($purchase['amount']??0)<=0)return false;
        $response=json_decode((string)($purchase['response_description']??''),true);
        $success=['success','successful','delivered','completed','complete','approved','true','1','200'];
        if(is_array($response))foreach([$response['Status']??null,$response['status']??null,$response['content']['transactions']['status']??null,$response['transactions']['status']??null,$response['data']['status']??null] as $status){if($status!==null&&(!is_scalar($status)||!in_array(strtolower(trim((string)$status)),$success,true)))return false;}
        if(is_array($response))foreach([$response['code']??null,$response['response_code']??null] as $code){if($code!==null&&(!is_scalar($code)||!in_array(strtolower(trim((string)$code)),['000','00','0','200','success','successful','delivered'],true)))return false;}
        $text=is_string($response)?$response:(string)($purchase['response_description']??'');
        return !in_array(strtolower(trim($text)),['pending','processing','queued','initiated','accepted','failed','failure','cancelled','canceled','refunded','reversed','declined','error'],true);
    }
    private static function confirmationSql():string {
        $checks=[];$json="IF(JSON_VALID(t.response_description),t.response_description,'{}')";
        foreach(['$.Status','$.status','$.content.transactions.status','$.transactions.status','$.data.status'] as $path){$value="JSON_EXTRACT($json,'$path')";$checks[]="($value IS NULL OR JSON_TYPE($value)='NULL' OR LOWER(TRIM(JSON_UNQUOTE($value))) IN ('success','successful','delivered','completed','complete','approved','true','1','200'))";}
        foreach(['$.code','$.response_code'] as $path){$value="JSON_EXTRACT($json,'$path')";$checks[]="($value IS NULL OR JSON_TYPE($value)='NULL' OR LOWER(TRIM(JSON_UNQUOTE($value))) IN ('000','00','0','200','success','successful','delivered'))";}
        $checks[]="LOWER(TRIM(COALESCE(IF(JSON_VALID(t.response_description),JSON_UNQUOTE(JSON_EXTRACT(t.response_description,'$')),t.response_description),''))) NOT IN ('pending','processing','queued','initiated','accepted','failed','failure','cancelled','canceled','refunded','reversed','declined','error')";
        return implode(' AND ',$checks);
    }
    private function skipPurchase(array $purchase,?array $existing,string $reason):void {
        if($existing){if($existing['status']==='pending')$this->query("UPDATE referral_commission_events SET status='skipped',note=? WHERE id=?",[$reason,$existing['id']]);return;}
        $this->query("INSERT INTO referral_commission_events(purchase_id,reference,purchase_amount,earn_amount,status,note) VALUES(?,?,?,0.00,'skipped',?)",[$purchase['id'],'REF_'.$purchase['id'],self::money(self::cents((string)$purchase['amount'])),$reason]);
    }
    public function recordVerificationPurchase(string $reference,string $email,string $name,$amount,string $service):array {
        $this->prepare();if(!in_array($service,['verification','nin','bvn'],true))throw new RuntimeException('Invalid verification service.',400);
        $amount=self::money(self::cents($amount));$this->db->beginTransaction();
        try{
            $receipt=$this->query("SELECT id,trans_amount FROM wallet_history_tbl WHERE trans_id=? AND email=? AND LOWER(wallet_status)='debit' ORDER BY id DESC LIMIT 1 FOR UPDATE",[$reference,$email])->fetch(PDO::FETCH_ASSOC);
            if(!$receipt||self::cents((string)$receipt['trans_amount'])!==self::cents($amount)||self::cents($amount)<=0){$this->db->rollBack();return ['credited'=>false];}
            $id=$this->query('SELECT id FROM transactions_tbl WHERE request_id=? AND email=? LIMIT 1 FOR UPDATE',[$reference,$email])->fetchColumn();
            if(!$id){
                $fields=['request_id'=>$reference,'unique_element'=>$reference,'email'=>$email,'phone'=>'','amount'=>$amount,'real_amount'=>$amount,'product_name'=>$name,'is_bill'=>1,'status'=>1,'referral_service'=>$service];
                $columns=$this->query('SHOW COLUMNS FROM transactions_tbl')->fetchAll(PDO::FETCH_ASSOC);$fields=array_intersect_key($fields,array_flip(array_column($columns,'Field')));
                foreach($columns as $column)if($column['Null']==='NO'&&$column['Default']===null&&strpos($column['Extra'],'auto_increment')===false&&!array_key_exists($column['Field'],$fields))$fields[$column['Field']]=preg_match('/int|decimal|float|double/',$column['Type'])?0:'';
                $this->query('INSERT INTO transactions_tbl('.implode(',',array_keys($fields)).') VALUES('.implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));$id=(int)$this->db->lastInsertId();
            }
            $this->query('UPDATE wallet_history_tbl SET status=1 WHERE id=?',[$receipt['id']]);$this->db->commit();
            return $this->processPurchase((int)$id);
        }catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }
    private function postCredit(int $id): array {
        $this->db->beginTransaction();
        try {
            $purchaseId=$this->query('SELECT purchase_id FROM referral_commission_events WHERE id=?',[$id])->fetchColumn();
            $purchase=$purchaseId?$this->query('SELECT * FROM transactions_tbl WHERE id=? FOR UPDATE',[$purchaseId])->fetch(PDO::FETCH_ASSOC):null;
            $e=$this->query('SELECT e.*,u.email,b.email AS buyer_email FROM referral_commission_events e JOIN users_tbl u ON u.id=e.referrer_id JOIN users_tbl b ON b.id=e.buyer_id WHERE e.id=? FOR UPDATE',[$id])->fetch(PDO::FETCH_ASSOC);
            if (!$e) throw new RuntimeException('Referral owner is unavailable. Earnings remain eligible for retry.',503);
            if ($e['status']!=='pending') { $this->db->rollBack(); return ['credited'=>$e['status']==='credited','replayed'=>true,'earning_id'=>$id,'amount'=>(float)$e['earn_amount']]; }
            if(!$purchase||!self::confirmedPurchase($purchase)){$this->db->rollBack();return ['credited'=>false,'earning_id'=>$id,'amount'=>0.0];}
            if(!self::eligibleService($purchase)){$this->skipPurchase($purchase,$e,'Service is excluded by the referral commission policy.');$this->db->commit();return ['credited'=>false,'excluded'=>true,'earning_id'=>$id,'amount'=>0.0];}
            if ($this->query('UPDATE wallet_tbl SET balance=balance+? WHERE user_id=? LIMIT 1',[$e['earn_amount'],$e['email']])->rowCount()!==1) throw new RuntimeException('Referral wallet is unavailable. Earnings remain eligible for retry.',503);
            $balance=$this->query('SELECT balance FROM wallet_tbl WHERE user_id=? LIMIT 1',[$e['email']])->fetchColumn();
            $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'credit',1)",[$e['reference'],$e['email'],$e['earn_amount'],$balance]);
            $this->query('INSERT INTO referal_earn_transaction_tbl(buyer_email,referal_email,earn_amount,trans_id,status) VALUES(?,?,?,?,1)',[$e['buyer_email'],$e['email'],$e['earn_amount'],$e['reference']]);
            $this->query("UPDATE referral_commission_events SET status='credited',note=NULL WHERE id=?",[$id]);
            $this->db->commit();
            return ['credited'=>true,'earning_id'=>$id,'amount'=>(float)$e['earn_amount']];
        } catch(Throwable $error){$this->db->rollBack();throw $error;}
    }
    public function reconcile(int $limit=100,?int $referrer=null): array {
        $this->prepare(); $limit=max(1,min(500,$limit)); $filter='';
        $values=[(int)$this->query("SELECT value FROM referral_system_state WHERE name='commission_start_id'")->fetchColumn()];
        if ($referrer!==null) { $filter=' AND EXISTS(SELECT 1 FROM users_tbl b JOIN referal_tbl r ON r.referee=b.referal_token JOIN referral_codes c ON c.code=r.referal WHERE b.email=t.email AND c.user_id=?)'; $values[]=$referrer; }
        $confirmed=self::confirmationSql();
        $ids=$this->query("SELECT t.id FROM transactions_tbl t LEFT JOIN referral_commission_events e ON e.purchase_id=t.id WHERE t.id>? AND t.status=1 AND t.is_bill=1 AND t.amount>0 AND $confirmed AND (e.id IS NULL OR e.status='pending')$filter ORDER BY t.id LIMIT $limit",$values)->fetchAll(PDO::FETCH_COLUMN);
        $credited=0; $pending=0;
        foreach ($ids as $id) { try { if ($this->processPurchase((int)$id)['credited']) $credited++; } catch (Throwable $error) { $pending++; } }
        return ['processed'=>count($ids),'credited'=>$credited,'pending_retry'=>$pending];
    }
    public function stats(int $userId): array {
        $code=$this->code($userId); $this->reconcile(100,$userId);
        $email=$this->query('SELECT email FROM users_tbl WHERE id=?',[$userId])->fetchColumn();
        $users=$this->query('SELECT DISTINCT u.id,u.sname,u.oname,u.email,u.date_join FROM referal_tbl r JOIN users_tbl u ON u.referal_token=r.referee WHERE r.referal=? AND u.id<>? ORDER BY u.id DESC',[$code,$userId])->fetchAll(PDO::FETCH_ASSOC);
        $earnings=$this->query('SELECT COALESCE(SUM(earn_amount),0) FROM referal_earn_transaction_tbl WHERE referal_email=? AND status=1',[$email])->fetchColumn();
        $rate=$this->query('SELECT rate_type,rate_value,enabled FROM referral_commission_rates WHERE user_id=?',[$userId])->fetch(PDO::FETCH_ASSOC);
        $link = self::link($code);
        $message = 'Download ADILDATA on Google Play and create your account in the app. My referral code is '.$code.'. '.$link;
        return ['referral_code'=>$code,'referral_link'=>$link,'total_referred'=>count($users),'total_earnings'=>(float)$earnings,'referred_users'=>$users,'commission'=>$rate?:['rate_type'=>'fixed','rate_value'=>'0.00','enabled'=>false],'commission_services'=>['data','verification','nin','bvn'],'share_message'=>$message];
    }
    public function users(string $search='',int $page=1): array {
        $this->prepare(); $offset=(max(1,$page)-1)*50;
        $rows=$this->query("SELECT u.id,u.sname,u.oname,u.email,c.code AS referral_code,r.rate_type,r.rate_value,r.enabled,(SELECT COALESCE(SUM(earn_amount),0) FROM referal_earn_transaction_tbl e WHERE e.referal_email=u.email AND e.status=1) AS total_earnings FROM users_tbl u JOIN referral_codes c ON c.user_id=u.id LEFT JOIN referral_commission_rates r ON r.user_id=u.id WHERE u.email LIKE ? OR u.sname LIKE ? OR c.code LIKE ? ORDER BY u.id DESC LIMIT 50 OFFSET $offset",array_fill(0,3,'%'.$search.'%'))->fetchAll(PDO::FETCH_ASSOC);
        return ['users'=>$rows,'page'=>max(1,$page),'has_more'=>count($rows)===50];
    }
    public function earnings(?int $userId=null,int $page=1): array {
        $this->prepare(); $offset=(max(1,$page)-1)*50; $where=$userId===null?"e.status<>'skipped'":"e.status<>'skipped' AND e.referrer_id=?";
        $legacyWhere=$userId===null?'':' AND l.referal_email=(SELECT email FROM users_tbl WHERE id=?)';
        return ['earnings'=>$this->query("SELECT e.*,u.email AS referrer_email,b.email AS buyer_email,t.request_id AS purchase_reference,t.product_name FROM referral_commission_events e LEFT JOIN users_tbl u ON u.id=e.referrer_id LEFT JOIN users_tbl b ON b.id=e.buyer_id LEFT JOIN transactions_tbl t ON t.id=e.purchase_id WHERE $where ORDER BY e.id DESC LIMIT 50 OFFSET $offset",$userId===null?[]:[$userId])->fetchAll(PDO::FETCH_ASSOC),'legacy_earnings'=>$this->query("SELECT l.* FROM referal_earn_transaction_tbl l LEFT JOIN referral_commission_events e ON BINARY e.reference=BINARY l.trans_id WHERE e.id IS NULL$legacyWhere ORDER BY l.id DESC LIMIT 50 OFFSET $offset",$userId===null?[]:[$userId])->fetchAll(PDO::FETCH_ASSOC),'page'=>max(1,$page)];
    }
    public function reverse(int $earningId,string $reason,int $actor): array {
        $this->prepare(); $this->assertAdmin($actor); $reason=trim($reason);
        if ($reason==='' || strlen($reason)>255) throw new RuntimeException('A reversal reason of 1 to 255 characters is required.',400);
        $this->db->beginTransaction();
        try {
            $e=$this->query('SELECT e.*,u.email FROM referral_commission_events e JOIN users_tbl u ON u.id=e.referrer_id WHERE e.id=? FOR UPDATE',[$earningId])->fetch(PDO::FETCH_ASSOC);
            if (!$e) throw new RuntimeException('Earning not found.',404);
            if ($e['status']==='reversed') { $this->db->rollBack(); return ['success'=>true,'replayed'=>true]; }
            if ($e['status']!=='credited') throw new RuntimeException('Only credited earnings can be reversed.',409);
            if ($this->query('UPDATE wallet_tbl SET balance=balance-? WHERE user_id=? AND balance>=? LIMIT 1',[$e['earn_amount'],$e['email'],$e['earn_amount']])->rowCount()!==1) throw new RuntimeException('The referral wallet has insufficient funds for this reversal.',409);
            $balance=$this->query('SELECT balance FROM wallet_tbl WHERE user_id=? LIMIT 1',[$e['email']])->fetchColumn();
            $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'debit',1)",[$e['reference'].'_REV',$e['email'],$e['earn_amount'],$balance]);
            $this->query('UPDATE referal_earn_transaction_tbl SET status=0 WHERE trans_id=? AND referal_email=?',[$e['reference'],$e['email']]);
            $this->query("UPDATE referral_commission_events SET status='reversed',note=?,reversed_by=?,reversed_at=CURRENT_TIMESTAMP WHERE id=?",[$reason,$actor,$earningId]);
            $this->db->commit(); return ['success'=>true,'earning_id'=>$earningId,'status'=>'reversed'];
        } catch (Throwable $error) { $this->db->rollBack(); throw $error; }
    }
}
