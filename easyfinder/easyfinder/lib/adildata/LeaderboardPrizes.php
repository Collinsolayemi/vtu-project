<?php
namespace Adildata;
if(!class_exists(LeaderboardStorage::class,false))require_once __DIR__.'/LeaderboardStorage.php';
if(!class_exists(ReferralManager::class,false))require_once __DIR__.'/ReferralManager.php';
use RuntimeException;
use Throwable;

final class LeaderboardPrizes {
    private object $db;
    public function __construct(object $db){$this->db=$db;}
    public static function prepare(object $db):void {
        $tables=LeaderboardStorage::rows($db,"SELECT COUNT(*) AS total FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('leaderboard_prize_sets','leaderboard_prizes','leaderboard_prize_audit')");
        if((int)$tables[0]['total']===3)return;
        foreach([
            "CREATE TABLE IF NOT EXISTS leaderboard_prize_sets(metric VARCHAR(20) NOT NULL,period VARCHAR(20) NOT NULL,revision BIGINT UNSIGNED NOT NULL DEFAULT 0,updated_at DATETIME NULL,updated_by INT NULL,PRIMARY KEY(metric,period)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS leaderboard_prizes(metric VARCHAR(20) NOT NULL,period VARCHAR(20) NOT NULL,position SMALLINT UNSIGNED NOT NULL,prize_type ENUM('cash','item') NOT NULL,title VARCHAR(120) NOT NULL,description VARCHAR(500) NOT NULL DEFAULT '',amount DECIMAL(14,2) NULL,enabled TINYINT NOT NULL DEFAULT 1,updated_at DATETIME NOT NULL,updated_by INT NOT NULL,PRIMARY KEY(metric,period,position)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS leaderboard_prize_audit(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,metric VARCHAR(20) NOT NULL,period VARCHAR(20) NOT NULL,position SMALLINT UNSIGNED NOT NULL,actor_id INT NOT NULL,action VARCHAR(20) NOT NULL,previous_json TEXT NULL,new_json TEXT NULL,created_at DATETIME NOT NULL,INDEX idx_prize_audit_scope(metric,period,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ] as $sql)LeaderboardStorage::command($db,$sql);
    }
    public function assertAdmin(int $actor):void {
        $user=LeaderboardStorage::rows($this->db,'SELECT admin_role,status FROM users_tbl WHERE id=?',[$actor])[0]??null;
        if(!$user||(int)$user['status']!==1||!in_array('1',array_map('trim',explode(',',(string)$user['admin_role'])),true))throw new RuntimeException('Administrator access required.',403);
    }
    public static function scope(array $input):array {
        $metric=$input['metric']??'spending';$period=$input['period']??'monthly';
        if(!is_string($metric)||!in_array($metric,['spending','purchases','referrals'],true))throw new RuntimeException('Invalid leaderboard metric.',400);
        if(!is_string($period)||!in_array($period,['daily','weekly','monthly','yearly','all_time'],true))throw new RuntimeException('Invalid leaderboard period.',400);
        return [$metric,$period];
    }
    private static function text($value,int $limit,string $field):string {
        if(!is_string($value)||preg_match('//u',$value)!==1)throw new RuntimeException('Invalid prize '.$field.'.',400);
        $value=trim($value);$length=function_exists('mb_strlen')?mb_strlen($value,'UTF-8'):strlen($value);
        if($length>$limit)throw new RuntimeException('Prize '.$field.' is too long.',400);
        return $value;
    }
    private static function position($value):int {
        if((!is_string($value)&&!is_int($value))||!ctype_digit((string)$value)||(int)$value<1||(int)$value>100)throw new RuntimeException('Prize position must be between 1 and 100.',400);
        return (int)$value;
    }
    public static function prize(array $row,bool $admin=false):array {
        $amount=$row['prize_type']==='cash'?(string)$row['amount']:null;
        $result=['position'=>(int)$row['position'],'type'=>$row['prize_type'],'title'=>$row['title'],'description'=>$row['description'],'amount'=>$amount!==null?(float)$amount:null,'amount_exact'=>$amount,'amount_formatted'=>$amount!==null?'NGN '.number_format((float)$amount,2):null,'currency'=>$amount!==null?'NGN':null,'enabled'=>(int)$row['enabled']===1,'updated_at'=>str_replace(' ','T',$row['updated_at']).'Z'];
        if($admin)$result['updated_by']=(int)$row['updated_by'];
        return $result;
    }
    public static function configuration(object $db,string $metric,string $period,bool $admin=false):array {
        $set=LeaderboardStorage::rows($db,'SELECT revision,updated_at FROM leaderboard_prize_sets WHERE metric=? AND period=?',[$metric,$period])[0]??null;
        $rows=LeaderboardStorage::rows($db,'SELECT * FROM leaderboard_prizes WHERE metric=? AND period=?'.($admin?'':' AND enabled=1').' ORDER BY position',[$metric,$period]);
        return ['metric'=>$metric,'period'=>$period,'prize_revision'=>(int)($set['revision']??0),'prizes_updated_at'=>!empty($set['updated_at'])?str_replace(' ','T',$set['updated_at']).'Z':null,'prizes'=>array_map(fn($row)=>self::prize($row,$admin),$rows),'prizes_awarded_by'=>'position','tie_breaker'=>'user_id_ascending'];
    }
    public function read(array $input,?int $actor=null):array {
        if($actor!==null)$this->assertAdmin($actor);[$metric,$period]=self::scope($input);self::prepare($this->db);
        LeaderboardStorage::command($this->db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        LeaderboardStorage::command($this->db,'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try{
            $result=self::configuration($this->db,$metric,$period,$actor!==null);
            if($actor!==null)$result['audit']=self::audit($this->db,$metric,$period);
            LeaderboardStorage::command($this->db,'COMMIT');return $result;
        }catch(Throwable $error){try{LeaderboardStorage::command($this->db,'ROLLBACK');}catch(Throwable $ignored){}throw $error;}
    }
    public static function audit(object $db,string $metric,string $period):array {
        return LeaderboardStorage::rows($db,'SELECT a.id,a.position,a.actor_id,u.email AS actor_email,a.action,a.previous_json,a.new_json,a.created_at FROM leaderboard_prize_audit a LEFT JOIN users_tbl u ON u.id=a.actor_id WHERE a.metric=? AND a.period=? ORDER BY a.id DESC LIMIT 50',[$metric,$period]);
    }
    public function save(int $actor,array $input,bool $remove=false):array {
        $this->assertAdmin($actor);[$metric,$period]=self::scope($input);$position=self::position($input['position']??null);
        if(!$remove){
            $type=$input['prize_type']??'cash';if(!is_string($type)||!in_array($type,['cash','item'],true))throw new RuntimeException('Select Cash or Item prize.',400);
            $title=self::text($input['title']??'',120,'title');$description=self::text($input['description']??'',500,'description');
            $amount=null;
            if($type==='cash'){$cents=ReferralManager::cents($input['amount']??null);if($cents<=0)throw new RuntimeException('Cash prize must be greater than zero.',400);$amount=ReferralManager::money($cents);if($title==='')$title='NGN '.number_format((float)$amount,2);}
            elseif($title==='')throw new RuntimeException('Enter an item prize title.',400);
            $enabled=$input['enabled']??true;
            if(!in_array($enabled,[true,false,1,0,'1','0'],true))throw new RuntimeException('Invalid prize enabled flag.',400);
            $enabled=in_array($enabled,[true,1,'1'],true)?1:0;
        }
        self::prepare($this->db);LeaderboardStorage::command($this->db,'START TRANSACTION');
        try{
            LeaderboardStorage::execute($this->db,'INSERT INTO leaderboard_prize_sets(metric,period,revision) VALUES(?,?,0) ON DUPLICATE KEY UPDATE metric=VALUES(metric)',[$metric,$period]);
            LeaderboardStorage::rows($this->db,'SELECT revision FROM leaderboard_prize_sets WHERE metric=? AND period=? FOR UPDATE',[$metric,$period]);
            $this->assertAdmin($actor);
            $previous=LeaderboardStorage::rows($this->db,'SELECT * FROM leaderboard_prizes WHERE metric=? AND period=? AND position=?',[$metric,$period,$position])[0]??null;
            if($remove)LeaderboardStorage::execute($this->db,'DELETE FROM leaderboard_prizes WHERE metric=? AND period=? AND position=?',[$metric,$period,$position]);
            else LeaderboardStorage::execute($this->db,'INSERT INTO leaderboard_prizes(metric,period,position,prize_type,title,description,amount,enabled,updated_at,updated_by) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?) ON DUPLICATE KEY UPDATE prize_type=VALUES(prize_type),title=VALUES(title),description=VALUES(description),amount=VALUES(amount),enabled=VALUES(enabled),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by)',[$metric,$period,$position,$type,$title,$description,$amount,$enabled,$actor]);
            $next=$remove?null:LeaderboardStorage::rows($this->db,'SELECT * FROM leaderboard_prizes WHERE metric=? AND period=? AND position=?',[$metric,$period,$position])[0];
            LeaderboardStorage::execute($this->db,'INSERT INTO leaderboard_prize_audit(metric,period,position,actor_id,action,previous_json,new_json,created_at) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP())',[$metric,$period,$position,$actor,$remove?'remove':'save',$previous?json_encode(self::prize($previous),JSON_THROW_ON_ERROR):null,$next?json_encode(self::prize($next),JSON_THROW_ON_ERROR):null]);
            LeaderboardStorage::execute($this->db,'UPDATE leaderboard_prize_sets SET revision=revision+1,updated_at=UTC_TIMESTAMP(),updated_by=? WHERE metric=? AND period=?',[$actor,$metric,$period]);
            $result=self::configuration($this->db,$metric,$period,true);LeaderboardStorage::command($this->db,'COMMIT');return $result;
        }catch(Throwable $error){try{LeaderboardStorage::command($this->db,'ROLLBACK');}catch(Throwable $ignored){}throw $error;}
    }
}
