<?php
namespace Adildata;
use PDO;
use RuntimeException;
use Throwable;
final class WebNinService {
    private object $db;
    private $qr;
    private bool $ready=false;
    public function __construct(object $db,callable $qr){$this->db=$db;$this->qr=$qr;}
    private function query(string $sql,array $v=[]){$s=$this->db->prepare($sql);$s->execute($v);return $s;}
    private function insert(string $table,array $fields): int {
        $columns=$this->query("SHOW COLUMNS FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        $fields=array_intersect_key($fields,array_flip(array_column($columns,'Field')));
        foreach($columns as $c)if($c['Null']==='NO'&&$c['Default']===null&&strpos($c['Extra'],'auto_increment')===false&&!array_key_exists($c['Field'],$fields))$fields[$c['Field']]=preg_match('/int|decimal|float|double/',$c['Type'])?0:'';
        $this->query("INSERT INTO $table(".implode(',',array_keys($fields)).') VALUES('.implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
        return (int)$this->db->lastInsertId();
    }
    public function prepare(): void {
        if($this->ready)return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS nin_details(id INT AUTO_INCREMENT PRIMARY KEY,nin VARCHAR(30) NOT NULL,first_name VARCHAR(255) NOT NULL,middle_name VARCHAR(255) NULL,last_name VARCHAR(255) NOT NULL,gender ENUM('Male','Female') NULL,photo LONGTEXT NOT NULL,date_of_birth VARCHAR(100) NOT NULL,email VARCHAR(254) NULL,phone_number VARCHAR(30) NOT NULL,tracking_id VARCHAR(100) NULL,residence_adressline TEXT NULL,residence_lga VARCHAR(100) NULL,residence_state VARCHAR(100) NULL,qrcode LONGTEXT NULL,user_email VARCHAR(254) NOT NULL,type VARCHAR(100) NOT NULL,price DECIMAL(14,2) NOT NULL DEFAULT 0.00,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX idx_nin_owner(user_email(191),id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $column=$this->query("SHOW COLUMNS FROM nin_details LIKE 'price'")->fetch(PDO::FETCH_ASSOC);
        if($column&&!preg_match('/^decimal\(14,2\)$/i',$column['Type']))$this->db->exec('ALTER TABLE nin_details MODIFY price DECIMAL(14,2) NOT NULL DEFAULT 0.00');
        $gender=$this->query("SHOW COLUMNS FROM nin_details LIKE 'gender'")->fetch(PDO::FETCH_ASSOC);
        if($gender&&$gender['Null']==='NO'&&preg_match("/^enum\\('Male','Female'\\)$/i",$gender['Type']))$this->db->exec("ALTER TABLE nin_details MODIFY gender ENUM('Male','Female') NULL DEFAULT NULL");
        $this->db->exec("CREATE TABLE IF NOT EXISTS web_nin_requests(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,request_hash CHAR(64) CHARACTER SET ascii NOT NULL,identifier_hash CHAR(64) CHARACTER SET ascii NOT NULL,slip_type VARCHAR(20) NOT NULL,reference VARCHAR(50) NOT NULL,amount DECIMAL(14,2) NOT NULL,status ENUM('pending','success','failed') DEFAULT 'pending',nin_details_id INT NULL,transaction_id BIGINT NULL,error_message VARCHAR(255) NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,UNIQUE KEY uq_web_nin_request(user_id,request_hash)) ENGINE=InnoDB");
        if(!$this->query("SHOW COLUMNS FROM web_nin_requests LIKE 'provider_pdf'")->fetch()){
            try{$this->db->exec('ALTER TABLE web_nin_requests ADD COLUMN provider_pdf LONGTEXT NULL');}
            catch(Throwable $error){if(!$this->query("SHOW COLUMNS FROM web_nin_requests LIKE 'provider_pdf'")->fetch())throw $error;}
        }
        if($this->query("SELECT setting_value FROM edutech_settings WHERE setting_key='nin_slip_pricing_version' ORDER BY id DESC LIMIT 1")->fetchColumn()!=='1'){
            $this->db->beginTransaction();
            try{
                $settings=$this->query("SELECT setting_key,setting_value FROM edutech_settings WHERE setting_key IN('nin_slip_pricing_version','nin_search_regular_price','nin_search_improve_price','nin_search_premium_price') FOR UPDATE")->fetchAll(PDO::FETCH_KEY_PAIR);
                if(($settings['nin_slip_pricing_version']??'')!=='1')foreach(['nin_search_regular_price'=>'170.00','nin_search_improve_price'=>'200.00','nin_search_premium_price'=>'320.00','nin_slip_pricing_version'=>'1'] as $key=>$value){
                    if(array_key_exists($key,$settings))$this->query('UPDATE edutech_settings SET setting_value=? WHERE setting_key=?',[$value,$key]);
                    else $this->query('INSERT INTO edutech_settings(setting_key,setting_value) VALUES(?,?)',[$key,$value]);
                }
                $this->db->commit();
            }catch(Throwable $e){$this->db->rollBack();throw $e;}
        }
        $this->ready=true;
    }
    public function prices(): array {
        $this->prepare();$result=[];
        foreach(['regular'=>'nin_search_regular_price','improved'=>'nin_search_improve_price','premium'=>'nin_search_premium_price'] as $type=>$key){
            $value=$this->query('SELECT setting_value FROM edutech_settings WHERE setting_key=? ORDER BY id DESC LIMIT 1',[$key])->fetchColumn();
            try{$cents=ReferralManager::cents($value);$result[$type]=$cents>0?(float)ReferralManager::money($cents):null;}catch(RuntimeException $e){$result[$type]=null;}
        }
        return $result;
    }
    public function recover(array $user): int {
        $this->prepare();$count=0;
        $rows=$this->query("SELECT * FROM web_nin_requests WHERE user_id=? AND status='pending' AND created_at<=CURRENT_TIMESTAMP-INTERVAL 5 MINUTE ORDER BY id LIMIT 100",[$user['id']])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){$result=$this->settle($row,$user,null,'NIN lookup timed out. Your wallet was refunded.');if($result['status']==='failed')$count++;}
        return $count;
    }
    public function lookup(array $user,array $input,string $type): array {
        $this->prepare();
        $this->recover($user);
        if(!in_array($type,['regular','improved','premium'],true))throw new RuntimeException('Invalid NIN slip type.',400);
        if(!is_string($input['nin']??null))throw new RuntimeException('Enter an 11-digit NIN.',400);
        $nin=preg_replace('/[\s-]/','',$input['nin']);
        if(!preg_match('/^\d{11}$/D',$nin)||$nin==='00000000000')throw new RuntimeException('Enter an 11-digit NIN.',400);
        $request=$input['request_id']??bin2hex(random_bytes(16));
        if(!is_string($request)||$request===''||strlen($request)>128||preg_match('/[\x00-\x1f]/',$request))throw new RuntimeException('Invalid request ID.',400);
        $hash=hash('sha256',$request);$fingerprint=hash('sha256',$user['id'].':'.$type.':'.$nin);
        $row=$this->query('SELECT *,TIMESTAMPDIFF(SECOND,created_at,CURRENT_TIMESTAMP) AS age_seconds FROM web_nin_requests WHERE user_id=? AND request_hash=?',[$user['id'],$hash])->fetch(PDO::FETCH_ASSOC);
        if($row){if($row['slip_type']!==$type||!hash_equals($row['identifier_hash'],$fingerprint))throw new RuntimeException('This request ID was used for a different NIN slip.',409);return $this->output($row,$user,true);}
        $settings=$this->query("SELECT setting_key,setting_value FROM edutech_settings WHERE setting_key LIKE 'DOJA_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        $url=rtrim(getenv('DOJAH_BASE_URL')?:$settings['DOJA_BASE_URL']??'https://api.dojah.io/api','/');
        $key=getenv('DOJAH_API_KEY')?:$settings['DOJA_API_KEY']??'';$app=getenv('DOJAH_APP_ID')?:$settings['DOJA_APP_ID']??'';
        $host=parse_url($url,PHP_URL_HOST);$scheme=parse_url($url,PHP_URL_SCHEME);
        $local=getenv('ADILDATA_WEB_DB_PROFILE')==='local'&&$host==='127.0.0.1'&&$scheme==='http';
        if(!$local&&($scheme!=='https'||$host!=='api.dojah.io'))throw new RuntimeException('The identity provider address is not configured correctly.',503);
        if($key===''||$app==='')throw new RuntimeException('NIN verification is not configured.',503);
        if(!parse_url($url,PHP_URL_PATH))$url.='/api';
        $priceKey=['regular'=>'nin_search_regular_price','improved'=>'nin_search_improve_price','premium'=>'nin_search_premium_price'][$type];
        $reference='WNIN_'.bin2hex(random_bytes(12));$this->db->beginTransaction();
        try{
            $price=(string)$this->query('SELECT setting_value FROM edutech_settings WHERE setting_key=? ORDER BY id DESC LIMIT 1 FOR UPDATE',[$priceKey])->fetchColumn();
            if(ReferralManager::cents($price)<=0)throw new RuntimeException('This NIN slip price is unavailable.',503);
            $price=ReferralManager::money(ReferralManager::cents($price));
            $id=$this->insert('web_nin_requests',['user_id'=>$user['id'],'request_hash'=>$hash,'identifier_hash'=>$fingerprint,'slip_type'=>$type,'reference'=>$reference,'amount'=>$price]);
            if($this->query('UPDATE wallet_tbl SET balance=balance-? WHERE user_id=? AND balance>=? LIMIT 1',[$price,$user['email'],$price])->rowCount()!==1)throw new RuntimeException('Insufficient wallet balance.',400);
            $tx=$this->insert('transactions_tbl',['unique_element'=>$reference,'request_id'=>$reference,'amount'=>$price,'real_amount'=>$price,'email'=>$user['email'],'phone'=>$user['phone']??'','product_name'=>ucfirst($type).' NIN Slip','response_description'=>json_encode(['slip_type'=>$type,'status'=>'pending']),'status'=>0,'is_bill'=>1,'our_commission'=>0,'referral_service'=>'nin']);
            $balance=$this->query('SELECT balance FROM wallet_tbl WHERE user_id=? LIMIT 1',[$user['email']])->fetchColumn();
            $this->insert('wallet_history_tbl',['trans_id'=>$reference,'email'=>$user['email'],'trans_amount'=>$price,'available_balance'=>$balance,'wallet_status'=>'debit','status'=>0]);
            $this->query('UPDATE web_nin_requests SET transaction_id=? WHERE id=?',[$tx,$id]);$this->db->commit();
        }catch(Throwable $e){$this->db->rollBack();if($e instanceof \PDOException&&$e->getCode()==='23000')return $this->lookup($user,$input,$type);throw $e;}
        $row=$this->query('SELECT * FROM web_nin_requests WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        try{
            $ch=curl_init($url.'/v1/kyc/nin/nin_slip?nin='.rawurlencode($nin));
            curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: '.$key,'AppId: '.$app],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
            $raw=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);$error=curl_error($ch);curl_close($ch);
            $data=is_string($raw)?json_decode($raw,true):null;
            if($error!==''||$http<200||$http>=300||!is_array($data['entity']??null))throw new RuntimeException('The identity provider could not complete the lookup. Your wallet was refunded.',502);
            $identity=NinSlipData::normalize($data['entity'],$type,$nin,$this->qr);
            try{NinSlipRenderer::image($identity['photo']);}catch(RuntimeException $e){throw new RuntimeException('The provider returned an unsupported slip photo. Your wallet was refunded.',502);}
        }catch(Throwable $e){$row=$this->settle($row,$user,null,$e instanceof RuntimeException?$e->getMessage():'NIN slip generation failed. Your wallet was refunded.');return $this->output($row,$user);}
        $row=$this->settle($row,$user,$identity,'');
        if($row['status']==='success'){try{(new ReferralManager($this->db))->processPurchase((int)$row['transaction_id']);}catch(Throwable $e){error_log('Referral commission pending for web purchase '.$row['transaction_id']);}}
        return $this->output($row,$user);
    }
    private function settle(array $row,array $user,?array $identity,string $message): array {
        $this->db->beginTransaction();
        try{
            $row=$this->query('SELECT * FROM web_nin_requests WHERE id=? AND user_id=? FOR UPDATE',[$row['id'],$user['id']])->fetch(PDO::FETCH_ASSOC);
            if($row['status']!=='pending'){$this->db->rollBack();return $row;}
            $detail=null;
            if($identity!==null){
                $stored=$identity;if(($stored['gender']??'')==='')$stored['gender']=null;
                $detail=$this->insert('nin_details',$stored+['user_email'=>$user['email'],'price'=>$row['amount']]);
            }
            else{
                if($this->query('UPDATE wallet_tbl SET balance=balance+? WHERE user_id=? LIMIT 1',[$row['amount'],$user['email']])->rowCount()!==1)throw new RuntimeException('Wallet refund is unavailable. Check this request again.',503);
                $balance=$this->query('SELECT balance FROM wallet_tbl WHERE user_id=? LIMIT 1',[$user['email']])->fetchColumn();
                $this->insert('wallet_history_tbl',['trans_id'=>$row['reference'].'_refund','email'=>$user['email'],'trans_amount'=>$row['amount'],'available_balance'=>$balance,'wallet_status'=>'refund','status'=>1]);
            }
            $this->query('UPDATE wallet_history_tbl SET status=1 WHERE trans_id=? AND email=?',[$row['reference'],$user['email']]);
            $this->query('UPDATE transactions_tbl SET status=?,response_description=? WHERE id=? AND email=?',[$identity!==null?1:0,json_encode(['slip_type'=>$row['slip_type'],'status'=>$identity!==null?'success':'failed']),$row['transaction_id'],$user['email']]);
            $this->query('UPDATE web_nin_requests SET status=?,nin_details_id=?,error_message=?,provider_pdf=? WHERE id=?',[$identity!==null?'success':'failed',$detail,$identity!==null?null:substr($message,0,255),$identity['nin_id']??null,$row['id']]);
            $this->db->commit();
        }catch(Throwable $e){$this->db->rollBack();throw $e;}
        return $this->query('SELECT * FROM web_nin_requests WHERE id=?',[$row['id']])->fetch(PDO::FETCH_ASSOC);
    }
    private function output(array $row,array $user,bool $replayed=false): array {
        if($row['status']==='pending'&&(int)($row['age_seconds']??0)>=300)$row=$this->settle($row,$user,null,'NIN lookup timed out. Your wallet was refunded.');
        $result=['success'=>$row['status']==='success','pending'=>$row['status']==='pending','replayed'=>$replayed,'message'=>$row['status']==='success'?'NIN slip generated successfully.':($row['status']==='pending'?'NIN lookup is processing. Retry the same request to check it.':$row['error_message']),'price'=>(float)$row['amount'],'amount_charged'=>$row['status']==='success'?(float)$row['amount']:0,'balance'=>(float)$this->query('SELECT balance FROM wallet_tbl WHERE user_id=? LIMIT 1',[$user['email']])->fetchColumn()];
        if($row['status']==='success'){
            $d=$this->query('SELECT * FROM nin_details WHERE id=? AND user_email=?',[$row['nin_details_id'],$user['email']])->fetch(PDO::FETCH_ASSOC);
            $d['slip_type']=$row['slip_type'];$d['slip_url']='slip/'.$row['slip_type'].'_nin.php?id='.$d['id'];$d['pdf_url']='slip/nin_pdf.php?id='.$d['id'];$d['provider_pdf_available']=!empty($row['provider_pdf']);$d['provider_pdf_url']=$d['provider_pdf_available']?$d['pdf_url'].'&original=1':null;$result['data']=$d;
        }
        return $result;
    }
}
