<?php
require_once __DIR__.'/database.php';

function adildata_mail_config($connection=null):array {
    $saved=[];
    if($connection!==null){
        $table=$connection->query("SHOW TABLES LIKE 'edutech_settings'");
        if(!$table)throw new RuntimeException('Email is temporarily unavailable.',503);
        if($table->num_rows){
            $rows=$connection->query("SELECT setting_key,setting_value FROM edutech_settings WHERE UPPER(setting_key) LIKE 'SMTP_%' OR UPPER(setting_key) LIKE 'MAIL_%' OR UPPER(setting_key)='PASSWORD_RESET_URL'");
            if(!$rows)throw new RuntimeException('Email is temporarily unavailable.',503);
            foreach($rows->fetch_all(MYSQLI_ASSOC) as $row)$saved[strtoupper($row['setting_key'])]=$row['setting_value'];
        }
    }
    $setting=fn(string $name,string $default='')=>adildata_env($name,$saved[$name]??$default);
    $transport=strtolower(trim($setting('MAIL_TRANSPORT','smtp')));
    $host=trim($setting('SMTP_HOST'));$user=trim($setting('SMTP_USERNAME'));if($user==='')$user=trim($setting('SMTP_USER'));
    $password=$setting('SMTP_PASSWORD');if($password==='')$password=$setting('SMTP_PASS');
    $port=trim($setting('SMTP_PORT','465'));
    $encryption=strtolower(trim($setting('SMTP_ENCRYPTION')));
    $local=strtolower(adildata_env('DB_PROFILE','cpanel'))==='local'&&in_array($host,['127.0.0.1','localhost','::1'],true);
    if($encryption===''){
        $secure=strtolower(trim($setting('SMTP_SECURE')));
        $encryption=in_array($secure,['ssl','true','1'],true)?'ssl':((int)$port===587?'tls':($local&&in_array($secure,['false','0','none'],true)?'none':'ssl'));
    }
    if($encryption==='starttls')$encryption='tls';
    $from=trim($setting('MAIL_FROM_ADDRESS'));if($from==='')$from=$user;$name=trim($setting('MAIL_FROM_NAME','Adildata'));if($name==='')$name='Adildata';
    if(!in_array($transport,['smtp','mail'],true)||!filter_var($from,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$name.$user))throw new RuntimeException('Email is not configured. Please contact support.',503);
    if($transport==='smtp'&&($host===''||(!filter_var($host,FILTER_VALIDATE_IP)&&!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))||!ctype_digit($port)||(int)$port<1||(int)$port>65535||$user===''||$password===''||preg_match('/^\*+$/D',$password)||(!in_array($encryption,['ssl','tls'],true)&&!($local&&$encryption==='none'))))throw new RuntimeException('Email is not configured. Please contact support.',503);
    $base=rtrim(adildata_env('APP_URL',strtolower(adildata_env('DB_PROFILE','cpanel'))==='local'?'http://127.0.0.1:8000':'https://api.adildata.com.ng'),'/');
    return ['transport'=>$transport,'host'=>$host,'port'=>(int)$port,'username'=>$user,'password'=>$password,'encryption'=>$encryption,'from_address'=>$from,'from_name'=>$name,'reset_url'=>trim($setting('PASSWORD_RESET_URL',$base.'/reset-password.php')),'ca_file'=>trim($setting('SMTP_CA_FILE'))];
}

function adildata_mail_send(array $config,string $email,string $name,string $subject,string $html,string $plain):array {
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$subject))throw new RuntimeException('Invalid email message.',400);
    try{
        foreach(['Exception','PHPMailer','SMTP'] as $class)require_once dirname(__DIR__).'/lib/phpmailer/src/'.$class.'.php';
        $mail=new \PHPMailer\PHPMailer\PHPMailer(true);$mail->CharSet='UTF-8';$mail->SMTPDebug=0;$mail->Hostname=substr(strrchr($config['from_address'],'@'),1);
        if($config['transport']==='smtp'){
            $mail->isSMTP();$mail->Host=$config['host'];$mail->Port=$config['port'];$mail->SMTPAuth=true;$mail->Username=$config['username'];$mail->Password=$config['password'];
            $mail->SMTPSecure=$config['encryption']==='none'?'':$config['encryption'];$mail->SMTPAutoTLS=$config['encryption']!=='none';$mail->Timeout=8;$mail->getSMTPInstance()->Timelimit=10;
            if($config['ca_file']!=='')$mail->SMTPOptions=['ssl'=>['cafile'=>$config['ca_file'],'verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
        }else $mail->isMail();
        $mail->setFrom($config['from_address'],$config['from_name']);$mail->addAddress($email,trim(preg_replace('/[\r\n]+/',' ',$name)));$mail->Subject=$subject;$mail->isHTML(true);$mail->Body=$html;$mail->AltBody=$plain;
        if(!$mail->send())throw new RuntimeException();
        return ['accepted'=>true,'message_id'=>$mail->getLastMessageID()];
    }catch(Throwable $error){throw new RuntimeException('Could not send the email. Please try again later.',503);}
}
