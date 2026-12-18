<?php
namespace Adildata;
if(!class_exists(LeaderboardStorage::class,false))require_once __DIR__.'/LeaderboardStorage.php';
if(!class_exists(LeaderboardPrizes::class,false))require_once __DIR__.'/LeaderboardPrizes.php';
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class Leaderboard {
    private static function field(array $input,string $key,string $default):string {
        if(!isset($input[$key])||$input[$key]==='')return $default;
        if(!is_string($input[$key])&&!is_int($input[$key]))throw new RuntimeException('Invalid leaderboard '.$key.'.',400);
        return trim((string)$input[$key]);
    }
    public static function options(array $input,?DateTimeImmutable $now=null):array {
        $zone=new DateTimeZone('Africa/Lagos');$now=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone);
        $metric=strtolower(self::field($input,'metric','spending'));
        if(!in_array($metric,['spending','purchases','referrals'],true))throw new RuntimeException('Supported leaderboard metrics: spending, purchases, referrals.',400);
        $period=strtolower(self::field($input,'period','monthly'));
        if(!in_array($period,['daily','weekly','monthly','yearly','all_time'],true))throw new RuntimeException('Supported leaderboard periods: daily, weekly, monthly, yearly, all_time.',400);
        $date=self::field($input,'date',$now->format('Y-m-d'));
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))throw new RuntimeException('Leaderboard date must use YYYY-MM-DD.',400);
        $anchor=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$zone);
        if(!$anchor||$anchor->format('Y-m-d')!==$date)throw new RuntimeException('Invalid leaderboard date.',400);
        if($period==='all_time'&&isset($input['date'])&&$input['date']!=='')throw new RuntimeException('The all_time leaderboard does not accept a date filter.',400);
        $limit=self::field($input,'limit','50');$page=self::field($input,'page','1');
        if(!ctype_digit($limit)||(int)$limit<1||(int)$limit>100)throw new RuntimeException('Leaderboard limit must be between 1 and 100.',400);
        if(!ctype_digit($page)||(int)$page<1||(int)$page>10000)throw new RuntimeException('Leaderboard page must be between 1 and 10000.',400);
        $start=null;$end=null;
        if($period==='daily'){$start=$anchor;$end=$start->modify('+1 day');}
        elseif($period==='weekly'){$start=$anchor->modify('monday this week');$end=$start->modify('+1 week');}
        elseif($period==='monthly'){$start=$anchor->modify('first day of this month');$end=$start->modify('+1 month');}
        elseif($period==='yearly'){$start=$anchor->setDate((int)$anchor->format('Y'),1,1);$end=$start->modify('+1 year');}
        return ['metric'=>$metric,'period'=>$period,'date'=>$period==='all_time'?null:$date,'timezone'=>'Africa/Lagos','starts_at'=>$start?$start->format(DateTimeInterface::ATOM):null,'ends_at'=>$end?$end->format(DateTimeInterface::ATOM):null,'as_of'=>$now->format(DateTimeInterface::ATOM),'limit'=>(int)$limit,'page'=>(int)$page,'start'=>$start,'end'=>$end,'now'=>$now];
    }
    private static function source(object $db,array $options):array {
        $utc=new DateTimeZone('UTC');$values=[$options['now']->setTimezone($utc)->format('Y-m-d H:i:s.u')];
        $dateColumn=$options['metric']==='referrals'?'r.first_referred_at':'t.transaction_date';$range=$dateColumn.'<=?';
        if($options['start']){$range.=' AND '.$dateColumn.'>=? AND '.$dateColumn.'<?';$values[]=$options['start']->setTimezone($utc)->format('Y-m-d H:i:s');$values[]=$options['end']->setTimezone($utc)->format('Y-m-d H:i:s');}
        if($options['metric']==='referrals'){
            $active=LeaderboardStorage::rows($db,"SHOW COLUMNS FROM referal_tbl LIKE 'status'")?'status=1 AND ':'';
            $sql="SELECT u.id AS user_id,u.sname,u.oname,0 AS total_spent,0 AS purchase_count,COUNT(DISTINCT child.id) AS referral_count,COUNT(DISTINCT child.id) AS score
                FROM (SELECT referal,referee,MIN(date_refer) AS first_referred_at FROM referal_tbl WHERE $active referal<>'' AND referee<>'' GROUP BY referal,referee) r
                JOIN users_tbl u ON u.referal_token=r.referal AND u.status=1 JOIN users_tbl child ON child.referal_token=r.referee AND child.status=1 AND child.id<>u.id
                WHERE $range GROUP BY u.id,u.sname,u.oname";
        }else{
            $score=$options['metric']==='spending'?'SUM(CAST(t.amount AS DECIMAL(24,2)))':'COUNT(*)';
            $sql="SELECT u.id AS user_id,u.sname,u.oname,SUM(CAST(t.amount AS DECIMAL(24,2))) AS total_spent,COUNT(*) AS purchase_count,0 AS referral_count,$score AS score FROM transactions_tbl t JOIN users_tbl u ON u.email=t.email AND u.status=1 WHERE t.status=1 AND t.is_bill=1 AND t.amount>0 AND $range GROUP BY u.id,u.sname,u.oname";
        }
        return ['query'=>$sql,'values'=>$values];
    }
    private static function initial(string $text):string {
        if(!preg_match('/^./us',$text,$match))return '';
        return function_exists('mb_strtoupper')?mb_strtoupper($match[0],'UTF-8'):strtoupper($match[0]);
    }
    private static function entry(array $row,int $caller,string $metric,?int $rank,?int $position,array $prizes):array {
        $first=preg_split('/\s+/u',trim(strip_tags((string)($row['sname']??''))))[0]??'';
        $last=preg_split('/\s+/u',trim(strip_tags((string)($row['oname']??''))))[0]??'';
        if($first===''||preg_match('/@|\d{5,}/u',$first)){$name='Member '.(int)$row['user_id'];$initials='M';}
        else{preg_match('/^.{1,32}/us',$first,$match);$first=$match[0]??'Member';$initial=self::initial($last);$name=$first.($initial!==''?' '.$initial.'.':'');$initials=self::initial($first).$initial;}
        $prize=$position!==null?($prizes[$position]??null):null;
        return ['user_id'=>(int)$row['user_id'],'display_name'=>$name,'initials'=>$initials,'rank'=>$rank,'position'=>$position,'score'=>$metric==='spending'?(float)$row['score']:(int)$row['score'],'score_formatted'=>number_format((float)$row['score'],$metric==='spending'?2:0,'.',','),'total_spent'=>(float)$row['total_spent'],'purchase_count'=>(int)$row['purchase_count'],'referral_count'=>(int)$row['referral_count'],'is_me'=>(int)$row['user_id']===$caller,'qualified'=>$rank!==null,'prize'=>$prize,'prize_text'=>$prize?($prize['title']?:$prize['amount_formatted']):null,'is_prize_winner'=>$prize!==null];
    }
    private static function positions(object $db,array $source,array $row):array {
        $counts=LeaderboardStorage::rows($db,'SELECT SUM(CASE WHEN score>? THEN 1 ELSE 0 END) AS higher,SUM(CASE WHEN score=? AND user_id<? THEN 1 ELSE 0 END) AS tied_before FROM ('.$source['query'].') ranked',array_merge([(string)$row['score'],(string)$row['score'],(int)$row['user_id']],$source['values']))[0];
        return ['rank'=>(int)$counts['higher']+1,'position'=>(int)$counts['higher']+(int)$counts['tied_before']+1];
    }
    private static function rows(object $db,array $source,int $limit,int $offset):array {
        return LeaderboardStorage::rows($db,'SELECT * FROM ('.$source['query'].') ranked ORDER BY score DESC,user_id ASC LIMIT ? OFFSET ?',array_merge($source['values'],[$limit,$offset]));
    }
    private static function entries(array $rows,int $offset,int $firstRank,int $caller,string $metric,array $prizes):array {
        $entries=[];$previous=null;$rank=$firstRank;
        foreach($rows as $index=>$row){if($index>0&&(string)$row['score']!==$previous)$rank=$offset+$index+1;$entries[]=self::entry($row,$caller,$metric,$rank,$offset+$index+1,$prizes);$previous=(string)$row['score'];}
        return $entries;
    }
    public static function read(object $db,array $user,array $input,bool $onlyMe=false,bool $adminDetails=false):array {
        $options=self::options($input);$originalZone=null;$started=false;
        if($adminDetails)(new LeaderboardPrizes($db))->assertAdmin((int)$user['id']);
        try{
            LeaderboardPrizes::prepare($db);
            $originalZone=LeaderboardStorage::rows($db,'SELECT @@session.time_zone AS zone')[0]['zone'];
            LeaderboardStorage::execute($db,"SET time_zone='+00:00'");
            LeaderboardStorage::command($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            LeaderboardStorage::command($db,'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');$started=true;
            $source=self::source($db,$options);
            $totals=LeaderboardStorage::rows($db,'SELECT COUNT(*) AS participants,COALESCE(SUM(score),0) AS total_score FROM ('.$source['query'].') ranked',$source['values'])[0];
            $caller=(int)$user['id'];
            $mine=LeaderboardStorage::rows($db,'SELECT * FROM ('.$source['query'].') ranked WHERE user_id=? LIMIT 1',array_merge($source['values'],[$caller]))[0]??null;
            $myRank=$mine?self::positions($db,$source,$mine):['rank'=>null,'position'=>null];
            if(!$mine)$mine=['user_id'=>$caller,'sname'=>$user['sname']??'','oname'=>$user['oname']??'','score'=>0,'total_spent'=>0,'purchase_count'=>0,'referral_count'=>0];
            $config=LeaderboardPrizes::configuration($db,$options['metric'],$options['period'],$adminDetails);$prizes=[];
            foreach($config['prizes'] as $prize)if($prize['enabled'])$prizes[$prize['position']]=$prize;
            if($adminDetails)$config['audit']=LeaderboardPrizes::audit($db,$options['metric'],$options['period']);
            $status=$options['end']&&$options['now']>=$options['end']?'closed':($options['start']&&$options['now']<$options['start']?'upcoming':'ongoing');
            $result=array_intersect_key($options,array_flip(['metric','period','date','timezone','starts_at','ends_at','as_of']))+$config+[
                'metric_label'=>['spending'=>'Successful purchase spending','purchases'=>'Successful purchases','referrals'=>'Active referrals'][$options['metric']],
                'score_unit'=>$options['metric']==='spending'?'NGN':'count','total_participants'=>(int)$totals['participants'],'total_score'=>$options['metric']==='spending'?(float)$totals['total_score']:(int)$totals['total_score'],
                'period_status'=>$status,'winners_status'=>$status==='closed'?'closed_period':'provisional',
                'my_rank'=>self::entry($mine,$caller,$options['metric'],$myRank['rank'],$myRank['position'],$prizes)
            ];
            if(!$onlyMe){
                $offset=($options['page']-1)*$options['limit'];$rows=self::rows($db,$source,$options['limit'],$offset);
                $first=$rows?self::positions($db,$source,$rows[0])['rank']:1;
                $result['leaderboard']=self::entries($rows,$offset,$first,$caller,$options['metric'],$prizes);
                $top=self::entries(self::rows($db,$source,max(3,$prizes?max(array_keys($prizes)):3),0),0,1,$caller,$options['metric'],$prizes);
                $result['podium']=array_slice($top,0,3);$result['winners']=array_values(array_filter($top,fn($entry)=>$entry['is_prize_winner']));
                $result['pagination']=['page'=>$options['page'],'limit'=>$options['limit'],'total_pages'=>(int)ceil((int)$totals['participants']/$options['limit']),'has_next'=>$offset+count($rows)<(int)$totals['participants']];
            }
            LeaderboardStorage::command($db,'COMMIT');$started=false;return $result;
        }catch(Throwable $error){if($started)try{LeaderboardStorage::command($db,'ROLLBACK');}catch(Throwable $ignored){}throw new RuntimeException('Leaderboard is temporarily unavailable.',503);}
        finally{if($originalZone!==null)LeaderboardStorage::execute($db,'SET time_zone=?',[$originalZone]);}
    }
}
