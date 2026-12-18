<?php
namespace Adildata;
use PDO;
use RuntimeException;
use Throwable;

final class LeaderboardStorage {
    public static function statement(object $db,string $sql,array $values=[]){
        try{
            $statement=$db->prepare($sql);
            if($db instanceof \mysqli){
                if($values){$types='';foreach($values as $value)$types.=is_int($value)?'i':'s';if(!$statement->bind_param($types,...$values))throw new RuntimeException();}
                if(!$statement->execute())throw new RuntimeException();
            }elseif(!$statement->execute($values))throw new RuntimeException();
            return $statement;
        }catch(Throwable $error){throw new RuntimeException('Leaderboard is temporarily unavailable.',503);}
    }
    public static function rows(object $db,string $sql,array $values=[]):array {
        $statement=self::statement($db,$sql,$values);
        if($db instanceof \mysqli){$result=$statement->get_result();$rows=$result?$result->fetch_all(MYSQLI_ASSOC):[];$statement->close();return $rows;}
        return $statement->columnCount()?$statement->fetchAll(PDO::FETCH_ASSOC):[];
    }
    public static function execute(object $db,string $sql,array $values=[]):void {
        $statement=self::statement($db,$sql,$values);if($db instanceof \mysqli)$statement->close();
    }
    public static function command(object $db,string $sql):void {
        try{if(($db instanceof \mysqli?$db->query($sql):$db->exec($sql))===false)throw new RuntimeException();}
        catch(Throwable $error){throw new RuntimeException('Leaderboard is temporarily unavailable.',503);}
    }
}
