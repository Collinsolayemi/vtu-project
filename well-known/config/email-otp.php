<?php
require_once __DIR__.'/mail.php';

function adildata_email_sql($connection,string $sql,string $types='',array $values=[]){
    try{$statement=$connection->prepare($sql);if(!$statement||($types!==''&&!$statement->bind_param($types,...$values))||!$statement->execute())throw new RuntimeException();return $statement;}
    catch(Throwable $error){throw new RuntimeException('Email verification storage is temporarily unavailable.',503);}
}
function adildata_email_schema($connection):void {
    try{
        foreach([
            "CREATE TABLE IF NOT EXISTS email_otp_challenges(challenge_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,user_id INT NOT NULL,email VARCHAR(254) NOT NULL,code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,issued_at DATETIME NOT NULL,expires_at DATETIME NOT NULL,used_at DATETIME NULL,failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,INDEX idx_email_otp_owner(user_id,issued_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS email_otp_limits(scope VARCHAR(10) CHARACTER SET ascii NOT NULL,key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,window_start BIGINT UNSIGNED NOT NULL,attempts INT UNSIGNED NOT NULL,PRIMARY KEY(scope,key_hash)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS user_email_verifications(user_id INT NOT NULL PRIMARY KEY,email VARCHAR(254) NOT NULL,verified_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            ,"CREATE TABLE IF NOT EXISTS email_otp_request_placeholders(email_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,challenge_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,issued_at DATETIME NOT NULL) ENGINE=InnoDB"
        ] as $sql)if(!$connection->query($sql))throw new RuntimeException();
    }catch(Throwable $error){throw new RuntimeException('Email verification storage is temporarily unavailable.',503);}
}
function adildata_email_key():string {
    $secret=adildata_env('EMAIL_OTP_SECRET','');
    if($secret!==''){if(!preg_match('/^[a-f0-9]{64}$/iD',$secret))throw new RuntimeException('Email verification is not configured.',503);return hex2bin($secret);}
    $file=trim(adildata_env('EMAIL_OTP_KEY_FILE',''));if($file==='')$file=__DIR__.'/email-otp-key.php';
    $handle=@fopen($file,'c+b');if(!$handle)throw new RuntimeException('Email verification key storage is unavailable.',503);
    try{
        if(!flock($handle,LOCK_EX))throw new RuntimeException('Email verification key storage is unavailable.',503);
        $content=stream_get_contents($handle);
        if($content===''){$secret=bin2hex(random_bytes(32));$content="<?php\nreturn '".$secret."';\n";rewind($handle);if(fwrite($handle,$content)!==strlen($content)||!fflush($handle))throw new RuntimeException('Email verification key storage is unavailable.',503);}
        if(!preg_match("/return '([a-f0-9]{64})';/D",$content,$match))throw new RuntimeException('Email verification key storage is unavailable.',503);
        return hex2bin($match[1]);
    }finally{flock($handle,LOCK_UN);fclose($handle);}
}
function adildata_email_limits($connection,string $email):void {
    $now=time();$counts=[];$ip=$_SERVER['REMOTE_ADDR']??'unknown';
    if(!$connection->begin_transaction())throw new RuntimeException('Email verification is temporarily unavailable.',503);
    try{
        foreach(['email'=>$email,'ip'=>$ip] as $scope=>$value){
            $hash=hash('sha256',$value);$s=adildata_email_sql($connection,'INSERT INTO email_otp_limits(scope,key_hash,window_start,attempts) VALUES(?,?,?,0) ON DUPLICATE KEY UPDATE scope=VALUES(scope)','ssi',[$scope,$hash,$now]);$s->close();
            $s=adildata_email_sql($connection,'SELECT window_start,attempts FROM email_otp_limits WHERE scope=? AND key_hash=? FOR UPDATE','ss',[$scope,$hash]);$row=$s->get_result()->fetch_assoc();$s->close();
            $fresh=$now-(int)$row['window_start']>=3600;$start=$fresh?$now:(int)$row['window_start'];$count=$fresh?1:(int)$row['attempts']+1;
            $s=adildata_email_sql($connection,'UPDATE email_otp_limits SET window_start=?,attempts=? WHERE scope=? AND key_hash=?','iiss',[$start,$count,$scope,$hash]);$s->close();$counts[$scope]=$count;
        }
        if(!$connection->commit())throw new RuntimeException('Email verification is temporarily unavailable.',503);
    }catch(Throwable $error){$connection->rollback();throw $error;}
    if($counts['email']>5||$counts['ip']>20)throw new RuntimeException('Too many email verification requests. Please try again later.',429);
}
function adildata_request_email_verification($connection,array $input):array {
    $email=$input['email']??null;if(!is_string($email))throw new RuntimeException('Enter a valid email address.',400);
    $email=strtolower(trim($email));if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Enter a valid email address.',400);
    $config=adildata_mail_config($connection);adildata_email_schema($connection);adildata_email_limits($connection,$email);
    $result=['success'=>true,'message'=>'If an active account uses this email, a verification code has been sent. Check your inbox and spam folder.','challenge_id'=>bin2hex(random_bytes(32)),'expires_in'=>600,'resend_after'=>60];
    if(!$connection->begin_transaction())throw new RuntimeException('Email verification is temporarily unavailable.',503);
    try{
        $s=adildata_email_sql($connection,'SELECT id,email,sname,oname FROM users_tbl WHERE email=? AND status=1 LIMIT 1 FOR UPDATE','s',[$email]);$user=$s->get_result()->fetch_assoc();$s->close();
        if(!$user){
            $emailHash=hash_hmac('sha256','placeholder:'.$email,adildata_email_key());
            $s=adildata_email_sql($connection,'INSERT INTO email_otp_request_placeholders(email_hash,challenge_id,issued_at) VALUES(?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE challenge_id=IF(issued_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND,challenge_id,VALUES(challenge_id)),issued_at=IF(issued_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND,issued_at,UTC_TIMESTAMP())','ss',[$emailHash,$result['challenge_id']]);$s->close();
            $s=adildata_email_sql($connection,'SELECT challenge_id,TIMESTAMPDIFF(SECOND,issued_at,UTC_TIMESTAMP()) AS age_seconds FROM email_otp_request_placeholders WHERE email_hash=?','s',[$emailHash]);$placeholder=$s->get_result()->fetch_assoc();$s->close();
            if(!$connection->commit())throw new RuntimeException('Email verification is temporarily unavailable.',503);
            $result['challenge_id']=$placeholder['challenge_id'];$result['expires_in']=max(1,600-(int)$placeholder['age_seconds']);$result['resend_after']=max(1,60-(int)$placeholder['age_seconds']);return $result;
        }
        $s=adildata_email_sql($connection,'SELECT challenge_id,TIMESTAMPDIFF(SECOND,issued_at,UTC_TIMESTAMP()) AS age_seconds FROM email_otp_challenges WHERE user_id=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() AND failed_attempts<5 ORDER BY issued_at DESC LIMIT 1 FOR UPDATE','i',[(int)$user['id']]);$existing=$s->get_result()->fetch_assoc();$s->close();
        if($existing&&(int)$existing['age_seconds']<60){$connection->commit();$result['challenge_id']=$existing['challenge_id'];$result['expires_in']=max(1,600-(int)$existing['age_seconds']);$result['resend_after']=max(1,60-(int)$existing['age_seconds']);return $result;}
        $s=adildata_email_sql($connection,'UPDATE email_otp_challenges SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND used_at IS NULL','i',[(int)$user['id']]);$s->close();
        $code=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);$hash=hash_hmac('sha256',$result['challenge_id'].':'.$code,adildata_email_key());
        $s=adildata_email_sql($connection,'INSERT INTO email_otp_challenges(challenge_id,user_id,email,code_hash,issued_at,expires_at) VALUES(?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))','siss',[$result['challenge_id'],(int)$user['id'],$user['email'],$hash]);$s->close();
        if(!$connection->commit())throw new RuntimeException('Email verification is temporarily unavailable.',503);
    }catch(Throwable $error){$connection->rollback();throw $error;}
    try{
        $name=trim(($user['sname']??'').' '.($user['oname']??''));$safeName=htmlspecialchars($name?:'there',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        adildata_mail_send($config,$user['email'],$name,'Your Adildata email verification code','<h2>Verify your Adildata email</h2><p>Hello '.$safeName.',</p><p>Your verification code is:</p><p style="font-size:28px;font-weight:bold;letter-spacing:4px">'.$code.'</p><p>This code expires in 10 minutes and can be used once. If you did not request it, you can ignore this email.</p>',"Verify your Adildata email\n\nYour verification code: ".$code."\n\nThis code expires in 10 minutes and can be used once. If you did not request it, you can ignore this email.");
    }catch(Throwable $error){$s=adildata_email_sql($connection,'UPDATE email_otp_challenges SET used_at=UTC_TIMESTAMP() WHERE challenge_id=?','s',[$result['challenge_id']]);$s->close();throw $error;}
    return $result;
}
function adildata_verify_email_otp($connection,array $input):array {
    $challenge=$input['challenge_id']??null;$code=$input['otp']??$input['code']??null;
    if(!is_string($challenge)||!preg_match('/^[a-f0-9]{64}$/iD',$challenge)||!is_string($code)||!preg_match('/^[0-9]{6}$/D',$code))throw new RuntimeException('Enter a valid verification code and challenge ID.',400);
    $challenge=strtolower($challenge);adildata_email_schema($connection);$started=false;if(!$connection->begin_transaction())throw new RuntimeException('Email verification is temporarily unavailable.',503);$started=true;
    try{
        $s=adildata_email_sql($connection,'SELECT c.* FROM email_otp_challenges c JOIN users_tbl u ON u.id=c.user_id AND BINARY u.email=BINARY c.email AND u.status=1 WHERE c.challenge_id=? AND c.used_at IS NULL AND c.expires_at>UTC_TIMESTAMP() AND c.failed_attempts<5 LIMIT 1 FOR UPDATE','s',[$challenge]);$row=$s->get_result()->fetch_assoc();$s->close();
        if(!$row)throw new RuntimeException('Verification code is invalid or expired. Request a new code.',400);
        $hash=hash_hmac('sha256',$challenge.':'.$code,adildata_email_key());
        if(!hash_equals($row['code_hash'],$hash)){
            $s=adildata_email_sql($connection,'UPDATE email_otp_challenges SET failed_attempts=failed_attempts+1 WHERE challenge_id=?','s',[$challenge]);$s->close();if(!$connection->commit())throw new RuntimeException('Email verification is temporarily unavailable.',503);$started=false;
            throw new RuntimeException('Verification code is invalid or expired. Request a new code.',400);
        }
        $s=adildata_email_sql($connection,'INSERT INTO user_email_verifications(user_id,email,verified_at) VALUES(?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE email=VALUES(email),verified_at=VALUES(verified_at)','is',[(int)$row['user_id'],$row['email']]);$s->close();
        $s=adildata_email_sql($connection,'UPDATE email_otp_challenges SET used_at=UTC_TIMESTAMP() WHERE challenge_id=?','s',[$challenge]);$s->close();
        if(!$connection->commit())throw new RuntimeException('Email verification is temporarily unavailable.',503);$started=false;
        return ['success'=>true,'message'=>'Email verified successfully.','email_verified'=>true,'user_id'=>(int)$row['user_id']];
    }catch(Throwable $error){if($started)$connection->rollback();throw $error;}
}
function adildata_email_verified($connection,array $user):bool {
    $table=$connection->query("SHOW TABLES LIKE 'user_email_verifications'");if(!$table||!$table->num_rows)return false;
    $s=adildata_email_sql($connection,'SELECT user_id FROM user_email_verifications WHERE user_id=? AND email=? LIMIT 1','is',[(int)$user['id'],$user['email']]);$found=$s->get_result()->num_rows>0;$s->close();return $found;
}
function adildata_registration_email($connection,array $result,string $email):array {
    $result['email_verified']=false;
    if(!filter_var(adildata_env('EMAIL_VERIFICATION_ON_REGISTER','true'),FILTER_VALIDATE_BOOLEAN))return $result;
    try{$result['email_verification']=adildata_request_email_verification($connection,['email'=>$email]);}
    catch(Throwable $error){$result['email_verification']=['success'=>false,'message'=>'Your account was created. Request a new email verification code to continue.'];}
    return $result;
}
