<?php
declare(strict_types=1);
namespace EduGames\Typing;

/** The window gates new attempts, not an individual run's timer or results. */
final class Entry_Window {
    private static function zone(): \DateTimeZone {
        return function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone(function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC');
    }
    public static function settings(array $input,array $previous): array {
        $result=[];
        foreach(['opensLocal'=>'opensAt','closesLocal'=>'closesAt'] as $local=>$key){
            if(!array_key_exists($local,$input)){if(isset($previous[$key]))$result[$key]=$previous[$key];continue;}
            $raw=$input[$local];if($raw==='')continue;
            $date=is_string($raw)&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$raw)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,self::zone()) : false;
            if(!$date||$date->format('Y-m-d\TH:i')!==$raw)throw new \InvalidArgumentException('응시 일시를 확인하세요.');
            $result[$key]=$date->getTimestamp();
        }
        if(isset($result['opensAt'],$result['closesAt'])&&$result['opensAt']>=$result['closesAt'])throw new \InvalidArgumentException('응시 마감은 시작보다 늦어야 합니다.');
        return $result;
    }
    public static function local(?int $timestamp): string {
        return $timestamp===null?'':(new \DateTimeImmutable('@'.$timestamp))->setTimezone(self::zone())->format('Y-m-d\TH:i');
    }
    public static function state(array $config,?int $now=null): string {
        $now??=time();
        if(isset($config['opensAt'])&&$now<$config['opensAt'])return 'upcoming';
        if(isset($config['closesAt'])&&$now>=$config['closesAt'])return 'ended';
        return 'available';
    }
}
