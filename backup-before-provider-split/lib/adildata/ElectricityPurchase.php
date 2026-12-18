<?php
namespace Adildata;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/VtpassClient.php';

final class ElectricityPurchase {
    private object $db;
    private array $options;
    private bool $ready=false;
    public function __construct(object $db,array $options=[]){$this->db=$db;$this->options=$options;}
    private function query(string $sql,array $values=[]){$q=$this->db->prepare($sql);$q->execute($values);return $q;}
    public static function cents($value):int{
        if(!is_scalar($value)||is_bool($value)||!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/D',(string)$value,$m))throw new RuntimeException('Enter a valid amount with at most two decimal places.',400);
        return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    }
    private static function money(int $value):string{return intdiv($value,100).'.'.str_pad((string)($value%100),2,'0',STR_PAD_LEFT);}
    private static function field(array $input,string $key):string{return isset($input[$key])&&is_scalar($input[$key])&&!is_bool($input[$key])?trim((string)$input[$key]):'';}
    private function lock(string $key,int $seconds=10):string{
        $name='adil_elec_'.substr(hash('sha256',$this->query('SELECT DATABASE()')->fetchColumn().'|'.$key),0,45);
        if((int)$this->query('SELECT GET_LOCK(?,?)',[$name,$seconds])->fetchColumn()!==1)throw new RuntimeException('This purchase is being processed. Check its status before retrying.',409);
        return $name;
    }
    private function unlock(string $name):void{$this->query('SELECT RELEASE_LOCK(?)',[$name]);}
    public function prepare():void{
        if($this->ready)return;
        $lock=$this->lock('schema');
        try{
            $this->db->exec("CREATE TABLE IF NOT EXISTS electricity_purchase_requests(
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,email VARCHAR(255) NOT NULL,
                client_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                transaction_row_id BIGINT UNSIGNED NULL UNIQUE,debit_history_id BIGINT UNSIGNED NULL,refund_history_id BIGINT UNSIGNED NULL,
                wallet_id INT NULL,amount DECIMAL(14,2) NOT NULL,service_id VARCHAR(40) NOT NULL,meter VARCHAR(30) NOT NULL,meter_type VARCHAR(8) NOT NULL,phone VARCHAR(20) NOT NULL,
                provider_api_id INT NOT NULL,provider_url VARCHAR(255) NOT NULL,
                status ENUM('reserved','submitted','pending','successful','refunded') NOT NULL DEFAULT 'reserved',
                provider_id VARCHAR(100) NOT NULL DEFAULT '',vend_token VARCHAR(255) NOT NULL DEFAULT '',units VARCHAR(50) NOT NULL DEFAULT '',
                provider_response LONGTEXT NULL,last_error VARCHAR(100) NULL,query_attempts INT NOT NULL DEFAULT 0,not_found_count INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,submitted_at DATETIME NULL,checked_at DATETIME NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_electricity_client(user_id,client_key),INDEX idx_electricity_pending(status,checked_at),INDEX idx_electricity_payload(user_id,payload_hash)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            if(!$this->query("SHOW COLUMNS FROM transactions_tbl LIKE 'referral_service'")->fetch())$this->db->exec('ALTER TABLE transactions_tbl ADD COLUMN referral_service VARCHAR(20) NULL DEFAULT NULL');
            foreach(['wallet_tbl'=>['balance'],'wallet_history_tbl'=>['trans_amount','available_balance'],'transactions_tbl'=>['amount','real_amount']] as $table=>$fields)foreach($fields as $field){
                $type=$this->query('SELECT COLUMN_TYPE FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$field])->fetchColumn();
                if(!$type)throw new RuntimeException('Electricity wallet storage is unavailable.',503);
                if(!preg_match('/^decimal\(14,2\)$/i',$type))$this->db->exec("ALTER TABLE $table MODIFY $field DECIMAL(14,2) NOT NULL DEFAULT 0.00");
            }
            $this->ready=true;
        }finally{$this->unlock($lock);}
    }
    private function provider(?array $purchase=null):array{
        if($purchase){
            $api=$this->query("SELECT * FROM api_settings WHERE id=?",[$purchase['provider_api_id']])->fetch(PDO::FETCH_ASSOC);
        }else{
            $api=$this->query("SELECT * FROM api_settings WHERE is_active=1 ORDER BY FIELD(LOWER(TRIM(api_name)),'vtpass','bardetech','datastation','husmodata'),id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if(!$api)$api=$this->query(VtpassClient::SETTINGS_QUERY)->fetch(PDO::FETCH_ASSOC);
        }
        if(!$api)throw new RuntimeException('Electricity provider is not configured.',503);
        $isVtpass=strtolower(trim((string)($api['api_name']??'')))==='vtpass';
        if($isVtpass){
            $options=['local'=>($this->options['profile']??'cpanel')==='local','timeout'=>$this->options['timeout']??30,'ca_file'=>$this->options['ca_file']??''];
            $client=new VtpassClient($api,$options);
            $client->requireMerchantKeys();
            if($purchase&&(new VtpassClient(['api_url'=>$purchase['provider_url']],$options))->url()!==$client->url())throw new RuntimeException('Restore the original electricity provider configuration to resolve this purchase.',503);
            return ['id'=>$api['id'],'base_url'=>$client->url(),'client'=>$client,'driver'=>'vtpass','api'=>$api];
        }
        $key=trim((string)($api['api_key']??''));
        $url=trim((string)($api['api_url']??''));
        if($key===''||$url==='')throw new RuntimeException('Electricity provider keys are not configured.',503);
        $billUrl=preg_match('~/api/data/?$~i',$url)?preg_replace('~/api/data/?$~i','/api/billpayment/',$url):rtrim($url,'/').'/api/billpayment/';
        return ['id'=>$api['id'],'base_url'=>$billUrl,'client'=>null,'driver'=>'vtu_token','api'=>$api];
    }
    private function wallet(array $purchase,bool $forUpdate=false):array{
        $rows=$this->query('SELECT id,balance FROM wallet_tbl WHERE id=? AND user_id=?'.($forUpdate?' FOR UPDATE':''),[$purchase['wallet_id'],$purchase['email']])->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1)throw new RuntimeException('The purchase wallet is unavailable. Settlement will retry.',503);return $rows[0];
    }
    public function purchase(array $user,array $input):array{
        $service=strtolower(self::field($input,'serviceID'));$meter=self::field($input,'meter');$type=strtolower(self::field($input,'type'));
        $phone=preg_replace('/[\s()-]+/','',self::field($input,'phone')?:($user['phone']??''));if(preg_match('/^\+?234(\d{10})$/D',$phone,$m))$phone='0'.$m[1];
        if(!in_array($service,VtpassClient::ELECTRICITY_SERVICES,true))throw new RuntimeException('Select a supported electricity distribution company.',400);
        if(!preg_match('/^[0-9]{5,30}$/D',$meter)||!in_array($type,['prepaid','postpaid'],true)||!preg_match('/^0\d{10}$/D',$phone))throw new RuntimeException('Enter a valid meter, meter type and Nigerian phone number.',400);
        $amount=self::cents($input['amount']??null);if($amount<100||$amount>10000000000)throw new RuntimeException('Enter an electricity amount from NGN 1 to NGN 100,000,000.',400);
        $pin=self::field($input,'pin');$account=$this->query('SELECT pin,finger FROM users_tbl WHERE id=? AND email=? AND status=1',[$user['id'],$user['email']])->fetch(PDO::FETCH_ASSOC);
        $fingerprint=$pin==='fingerprint'&&$account&&in_array(strtolower((string)$account['finger']),['1','true'],true);
        if(!$account||(!$fingerprint&&(!preg_match('/^\d{4}$/D',$pin)||!hash_equals((string)$account['pin'],md5($pin)))))throw new RuntimeException('Invalid PIN.',400);
        $key=self::field($input,'idempotency_key')?:self::field($input,'request_id');if($key!==''&&!preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D',$key))throw new RuntimeException('Use a request_id or Idempotency-Key of 1 to 100 letters, digits or . _ : -.',400);
        $hash=hash('sha256',json_encode([$service,$meter,$type,self::money($amount),$phone],JSON_THROW_ON_ERROR));
        $this->prepare();$lock=$this->lock('purchase|'.$user['id'].'|'.($key!==''?$key:$hash));
        try{
            $this->db->beginTransaction();
            $existing=$key!==''?$this->query('SELECT * FROM electricity_purchase_requests WHERE user_id=? AND client_key=? FOR UPDATE',[$user['id'],$key])->fetch(PDO::FETCH_ASSOC):$this->query("SELECT * FROM electricity_purchase_requests WHERE user_id=? AND payload_hash=? AND (status IN ('reserved','submitted','pending') OR created_at>=NOW()-INTERVAL 2 MINUTE) ORDER BY id DESC LIMIT 1 FOR UPDATE",[$user['id'],$hash])->fetch(PDO::FETCH_ASSOC);
            if($existing){if(!hash_equals($existing['payload_hash'],$hash))throw new RuntimeException('This request_id was already used for a different purchase.',409);$this->db->rollBack();return $this->result($existing,true);}
            $api=$this->provider();$wallets=$this->query('SELECT id,balance FROM wallet_tbl WHERE user_id=? FOR UPDATE',[$user['email']])->fetchAll(PDO::FETCH_ASSOC);
            if(count($wallets)!==1)throw new RuntimeException('A unique wallet is required before buying electricity.',503);
            $wallet=$wallets[0];if(self::cents($wallet['balance'])<$amount)throw new RuntimeException('Insufficient balance.',400);
            $now=new \DateTimeImmutable('now',new \DateTimeZone('Africa/Lagos'));$reference=$now->format('YmdHi').bin2hex(random_bytes(8));$key=$key?:'legacy-'.bin2hex(random_bytes(16));
            $this->query('INSERT INTO electricity_purchase_requests(user_id,email,client_key,payload_hash,request_id,wallet_id,amount,service_id,meter,meter_type,phone,provider_api_id,provider_url) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',[$user['id'],$user['email'],$key,$hash,$reference,$wallet['id'],self::money($amount),$service,$meter,$type,$phone,$api['id'],$api['base_url']]);$id=(int)$this->db->lastInsertId();
            if($this->query('UPDATE wallet_tbl SET balance=balance-? WHERE id=? AND user_id=? AND balance>=?',[self::money($amount),$wallet['id'],$user['email'],self::money($amount)])->rowCount()!==1)throw new RuntimeException('Insufficient balance.',400);
            $receipt=json_encode(['electricity_state'=>'pending','wallet_refunded'=>false,'request_id'=>$reference],JSON_THROW_ON_ERROR);
            $this->query("INSERT INTO transactions_tbl(unique_element,amount,real_amount,email,phone,transaction_id,request_id,product_name,response_description,status,is_bill,our_commission,referral_service) VALUES(?,?,?,?,?,'',?,?,?,0,1,0,'other')",[$meter,self::money($amount),self::money($amount),$user['email'],$phone,$reference,strtoupper(str_replace('-electric','',$service)).' Electricity',$receipt]);$transactionId=(int)$this->db->lastInsertId();
            $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'debit',1)",[$reference,$user['email'],self::money($amount),self::money(self::cents($wallet['balance'])-$amount)]);$debitId=(int)$this->db->lastInsertId();
            $this->query('UPDATE electricity_purchase_requests SET transaction_row_id=?,debit_history_id=? WHERE id=?',[$transactionId,$debitId,$id]);$this->db->commit();
        }catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}finally{$this->unlock($lock);}
        if($this->query("UPDATE electricity_purchase_requests SET status='submitted',submitted_at=NOW() WHERE id=? AND status='reserved'",[$id])->rowCount()===1){
            $purchase=$this->row($id);$reply=$this->http($api,'pay',['request_id'=>$reference,'serviceID'=>$service,'billersCode'=>$meter,'variation_code'=>$type,'amount'=>(float)self::money($amount),'phone'=>$phone]);
            try{$this->settle($purchase,$reply,false);}catch(Throwable $error){error_log('Electricity settlement queued for request '.$reference);return $this->result($this->row($id),false,'Purchase is recorded. Settlement will retry; do not submit a new purchase.');}
        }return $this->result($this->row($id));
    }
    private function row(int $id):array{$row=$this->query('SELECT * FROM electricity_purchase_requests WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);if(!$row)throw new RuntimeException('Electricity purchase not found.',404);return $row;}
    private function http(array $api,string $action,array $payload):array{
        if(($api['driver']??'vtpass')==='vtpass')return $api['client']->post($action,$payload);
        if($action==='requery')return ['http_code'=>200,'error'=>null,'response'=>['status'=>'pending']];
        $discoMap=['ikeja-electric'=>1,'eko-electric'=>2,'abuja-electric'=>3,'kano-electric'=>4,'enugu-electric'=>5,'portharcourt-electric'=>6,'ibadan-electric'=>7,'kaduna-electric'=>8,'jos-electric'=>9,'benin-electric'=>10,'yola-electric'=>11,'aba-electric'=>12];
        $discoId=$discoMap[strtolower((string)($payload['serviceID']??''))]??1;
        $meterType=strtolower((string)($payload['variation_code']??'prepaid'))==='postpaid'?2:1;
        $body=['disco_name'=>$discoId,'amount'=>$payload['amount']??0,'meter_number'=>$payload['billersCode']??'','MeterType'=>$meterType];
        $ch=curl_init($api['base_url']);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>30,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','Authorization: Token '.trim((string)$api['api']['api_key'])],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
        $raw=curl_exec($ch);$errno=curl_errno($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        $decoded=is_string($raw)?json_decode($raw,true):null;
        return ['http_code'=>$code,'error'=>$errno?'transport_'.$errno:null,'response'=>is_array($decoded)?$decoded:null];
    }
    private static function vendToken(array $response):string{
        foreach([$response['token']??null,$response['purchased_code']??null,$response['content']['token']??null,$response['content']['purchased_code']??null,$response['content']['transactions']['token']??null,$response['content']['transactions']['purchased_code']??null,$response['content']['transactions']['extras']['token']??null] as $token){
            if(!is_scalar($token))continue;$token=preg_replace('/^\s*token\s*:\s*/i','',(string)$token);$digits=preg_replace('/[\s-]+/','',$token);if(preg_match('/^\d{20}$/D',$digits))return $digits;
        }return '';
    }
    private function classify(array $purchase,array $reply,bool $requery):array{
        $response=$reply['response'];$out=['state'=>'pending','response'=>$response??[],'provider_id'=>'','token'=>'','units'=>'','error'=>$reply['error']??null];
        if($reply['error']||$reply['http_code']<200||$reply['http_code']>=300||!is_array($response))return $out;
        $reference=$response['requestId']??$response['request_id']??null;if($reference!==null&&(!is_scalar($reference)||(string)$reference!==$purchase['request_id'])){$out['error']='provider_reference_mismatch';return $out;}
        if(isset($response['amount'])){try{if(self::cents($response['amount'])!==self::cents($purchase['amount'])){$out['error']='provider_amount_mismatch';return $out;}}catch(Throwable $error){$out['error']='provider_amount_invalid';return $out;}}
        $transaction=is_array($response['content']['transactions']??null)?$response['content']['transactions']:[];
        $status=strtolower(self::field($transaction,'status')?:self::field($response,'status')?:self::field($response,'Status'));$code=self::field($response,'code');
        $out['provider_id']=substr(self::field($transaction,'transactionId')?:self::field($response,'id')?:self::field($response,'ident'),0,100);$out['token']=self::vendToken($response);$out['units']=substr(self::field($response,'units')?:self::field(is_array($transaction['extras']??null)?$transaction['extras']:[],'units'),0,50);
        if(in_array($status,['delivered','successful','success','completed'],true)&&($code===''||in_array($code,['000','001'],true))&&($purchase['meter_type']==='postpaid'||$out['token']!=='')){$out['state']='successful';return $out;}
        if(in_array($status,['failed','failure','cancelled','canceled','reversed','refunded','declined'],true)||in_array($code,['010','011','012','013','016','017','018','021','022','023','024','025','026','027','028','030','031','032','034','035','040','085','087','091'],true)){$out['state']='refunded';return $out;}
        if($requery&&$code==='015')$out['error']='provider_request_not_found';return $out;
    }
    private function settle(array $purchase,array $reply,bool $requery):void{
        $out=$this->classify($purchase,$reply,$requery);$this->db->beginTransaction();
        try{
            $row=$this->query('SELECT * FROM electricity_purchase_requests WHERE id=? FOR UPDATE',[$purchase['id']])->fetch(PDO::FETCH_ASSOC);
            if(in_array($row['status'],['successful','refunded'],true)){$this->db->rollBack();return;}
            $source=$this->query('SELECT id,amount FROM transactions_tbl WHERE id=? AND email=? AND request_id=? FOR UPDATE',[$row['transaction_row_id'],$row['email'],$row['request_id']])->fetch(PDO::FETCH_ASSOC);
            $debit=$this->query("SELECT id,trans_amount FROM wallet_history_tbl WHERE id=? AND email=? AND trans_id=? AND wallet_status='debit' AND status=1 FOR UPDATE",[$row['debit_history_id'],$row['email'],$row['request_id']])->fetch(PDO::FETCH_ASSOC);
            if(!$source||!$debit||self::cents($source['amount'])!==self::cents($row['amount'])||self::cents($debit['trans_amount'])!==self::cents($row['amount']))throw new RuntimeException('The original electricity debit records must be restored before settlement.',503);
            $notFound=$out['error']==='provider_request_not_found'?(int)$row['not_found_count']+1:0;
            if($out['error']==='provider_request_not_found'&&$notFound>=2&&$this->query('SELECT created_at<=NOW()-INTERVAL 2 MINUTE FROM electricity_purchase_requests WHERE id=?',[$row['id']])->fetchColumn())$out['state']='refunded';
            $wallet=$this->wallet($row,true);$refundId=$row['refund_history_id'];
            if($out['state']==='refunded'){
                if($this->query('UPDATE wallet_tbl SET balance=balance+? WHERE id=? AND user_id=?',[$row['amount'],$row['wallet_id'],$row['email']])->rowCount()!==1)throw new RuntimeException('The electricity refund remains queued.',503);
                $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'Refund',1)",['ELECTRICITY_REFUND_'.$row['request_id'],$row['email'],$row['amount'],self::money(self::cents($wallet['balance'])+self::cents($row['amount']))]);$refundId=(int)$this->db->lastInsertId();
            }
            $receipt=array_merge($out['response'],['electricity_state'=>$out['state'],'wallet_refunded'=>$out['state']==='refunded','request_id'=>$row['request_id'],'idempotency_key'=>$row['client_key'],'electricity_token'=>$out['token'],'units'=>$out['units']]);if($out['error'])$receipt['settlement_error']=$out['error'];$json=json_encode($receipt,JSON_THROW_ON_ERROR);
            $this->query('UPDATE transactions_tbl SET transaction_id=?,response_description=?,status=? WHERE id=? AND email=?',[$out['provider_id'],$json,$out['state']==='successful'?1:($out['state']==='refunded'?2:0),$row['transaction_row_id'],$row['email']]);
            $this->query('UPDATE electricity_purchase_requests SET status=?,provider_id=?,vend_token=?,units=?,provider_response=?,last_error=?,refund_history_id=?,not_found_count=?,query_attempts=query_attempts+?,checked_at=NOW() WHERE id=?',[$out['state'],$out['provider_id'],$out['token'],$out['units'],$json,$out['error'],$refundId,$notFound,$requery?1:0,$row['id']]);$this->db->commit();
        }catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }
    private function result(array $row,bool $replayed=false,?string $message=null):array{
        $pending=!in_array($row['status'],['successful','refunded'],true);$wallet=$this->wallet($row);$response=json_decode($row['provider_response']??'',true);
        return ['success'=>$row['status']==='successful','pending'=>$pending,'refunded'=>$row['status']==='refunded','status'=>$pending?'pending':$row['status'],'message'=>$message??($row['status']==='successful'?'Electricity purchase successful':($row['status']==='refunded'?'Electricity purchase failed. Your wallet was refunded.':'Electricity purchase is pending confirmation. Check this request_id; do not pay again.')),'token'=>$row['vend_token'],'units'=>$row['units'],'balance'=>(float)$wallet['balance'],'amount'=>(float)$row['amount'],'request_id'=>$row['request_id'],'idempotency_key'=>$row['client_key'],'transaction_id'=>$row['provider_id'],'replayed'=>$replayed,'api_response'=>$response];
    }
    public function status(int $userId,string $reference):array{
        $this->prepare();$row=$this->query('SELECT * FROM electricity_purchase_requests WHERE request_id=? AND user_id=?',[$reference,$userId])->fetch(PDO::FETCH_ASSOC);if(!$row)throw new RuntimeException('Electricity purchase not found.',404);
        $this->resolve((int)$row['id']);return $this->result($this->row((int)$row['id']),true);
    }
    private function resolve(int $id):void{
        $lock=$this->lock('resolve|'.$id);
        try{
            $row=$this->row($id);if(in_array($row['status'],['successful','refunded'],true))return;
            if($row['status']==='reserved'){
                $this->db->beginTransaction();try{
                    $fresh=$this->query("SELECT * FROM electricity_purchase_requests WHERE id=? AND status='reserved' AND created_at<=NOW()-INTERVAL 2 MINUTE FOR UPDATE",[$id])->fetch(PDO::FETCH_ASSOC);if(!$fresh){$this->db->rollBack();return;}
                    $wallet=$this->wallet($fresh,true);
                    $this->query('UPDATE wallet_tbl SET balance=balance+? WHERE id=? AND user_id=?',[$fresh['amount'],$fresh['wallet_id'],$fresh['email']]);
                    $this->query("INSERT INTO wallet_history_tbl(trans_id,email,trans_amount,available_balance,wallet_status,status) VALUES(?,?,?,?,'Refund',1)",['ELECTRICITY_REFUND_'.$fresh['request_id'],$fresh['email'],$fresh['amount'],self::money(self::cents($wallet['balance'])+self::cents($fresh['amount']))]);$refundId=$this->db->lastInsertId();
                    $receipt=json_encode(['electricity_state'=>'refunded','wallet_refunded'=>true,'request_id'=>$fresh['request_id'],'settlement_error'=>'not_submitted'],JSON_THROW_ON_ERROR);
                    $this->query('UPDATE transactions_tbl SET status=2,response_description=? WHERE id=? AND email=?',[$receipt,$fresh['transaction_row_id'],$fresh['email']]);
                    $this->query("UPDATE electricity_purchase_requests SET status='refunded',refund_history_id=?,provider_response=?,last_error='not_submitted',checked_at=NOW() WHERE id=?",[$refundId,$receipt,$fresh['id']]);$this->db->commit();return;
                }catch(Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
            }
            $interval=max(5,(int)($this->options['requery_interval']??15));$timeout=max(1,min(60,(int)($this->options['timeout']??30)))+15;
            $due=$this->query("SELECT (status='submitted' AND submitted_at<=TIMESTAMPADD(SECOND,?,NOW())) OR (status='pending' AND (checked_at IS NULL OR checked_at<=TIMESTAMPADD(SECOND,?,NOW()))) FROM electricity_purchase_requests WHERE id=?",[-$timeout,-$interval,$id])->fetchColumn();if(!$due)return;
            $api=$this->provider($row);$this->settle($row,$this->http($api,'requery',['request_id'=>$row['request_id']]),true);
        }finally{$this->unlock($lock);}
    }
    public function reconcile(int $limit=20):array{
        $this->prepare();$limit=max(1,min(100,$limit));$ids=$this->query("SELECT id FROM electricity_purchase_requests WHERE status IN ('reserved','submitted','pending') ORDER BY COALESCE(checked_at,created_at),id LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);$out=['checked'=>0,'successful'=>0,'refunded'=>0,'pending'=>0,'retry_errors'=>0];
        foreach($ids as $id){try{$this->resolve((int)$id);$row=$this->row((int)$id);$out['checked']++;$out[in_array($row['status'],['successful','refunded'],true)?$row['status']:'pending']++;}catch(Throwable $error){$out['retry_errors']++;error_log('Electricity requery queued for purchase '.(int)$id);}}return $out;
    }
}
