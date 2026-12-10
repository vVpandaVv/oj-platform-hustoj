<?php
declare(strict_types=1);
namespace TeachingTools\Sessions;

use DomainException;

/** Separate non-autoloaded lifecycle metadata: never rewrite session content, status or expiry. */
final class Assessment_Archive {
    public const PREFIX='teaching_tools_assessment_lifecycle_';
    public const TOOLS=['quiz','quickboard','timeattack','classroom'];
    public static function eligible(array $session):bool {
        return in_array($session['tool_type']??'',self::TOOLS,true)&&($session['mode']??'')==='live'&&($session['context_type']??'')==='group';
    }
    private static function decode(mixed $value,int $id):array {
        if($value===false||$value===null)return ['revision'=>0,'archived'=>false];
        $data=is_string($value)&&strlen($value)<=16384?json_decode($value,true,16):null;
        if(!is_array($data)||($data['version']??null)!==1||($data['sessionId']??null)!==$id||!is_int($data['revision']??null)||$data['revision']<1||!is_bool($data['archived']??null))throw new DomainException('평가 보관 상태를 확인하지 못했습니다.',503);
        $history=$data['history']??[];if(!is_array($history)||!array_is_list($history)||count($history)>20)throw new DomainException('평가 보관 이력을 확인하지 못했습니다.',503);
        foreach($history as $event)if(!is_array($event)||!is_int($event['revision']??null)||$event['revision']<1||$event['revision']>$data['revision']||!is_int($event['actor']??null)||$event['actor']<1||!is_bool($event['archived']??null)||!is_string($event['at']??null))throw new DomainException('평가 보관 이력을 확인하지 못했습니다.',503);
        return $data;
    }
    public static function read(int $id):array {return self::decode(get_option(self::PREFIX.$id,false),$id);}
    /** Used after taking the original session row lock, so a request-local option cache cannot bypass an archive. */
    public static function fresh(int $id):array {
        global $wpdb;$value=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",self::PREFIX.$id));
        if((string)$wpdb->last_error!=='')throw new DomainException('평가 보관 상태를 확인하지 못했습니다.',503);return self::decode($value,$id);
    }
    public static function archived(int $id):bool {return self::read($id)['archived'];}
    /** Bounded cache priming avoids one cold option lookup per row on supported WordPress. */
    public static function many(array $ids):array {
        $ids=array_values(array_unique(array_map('intval',$ids)));if(count($ids)>250)throw new DomainException('보관 목록은 250개 이하로 조회하세요.',400);
        $out=[];foreach(array_chunk($ids,100) as $chunk){
            $keys=array_map(static fn($id)=>self::PREFIX.$id,$chunk);
            if(function_exists('wp_prime_option_caches'))wp_prime_option_caches($keys);
            foreach($chunk as $id)$out[$id]=self::read($id);
        }return $out;
    }
    public static function visible(array $sessions):array {
        $flags=self::many(array_column($sessions,'id'));
        return array_values(array_filter($sessions,static fn($s)=>!($flags[(int)$s['id']]['archived']??false)));
    }
    /** Caller authorizes the original owner and current group before this CAS operation. */
    public static function change(int $id,int $actor,int $expected,bool $archived):array {
        global $wpdb;
        if($id<1||$actor<1||$expected<0)throw new DomainException('평가 보관 판을 확인하세요.',400);
        $key=self::PREFIX.$id;$table=$wpdb->options;
        if($wpdb->query('START TRANSACTION')===false)throw new DomainException('평가 보관을 시작하지 못했습니다.',503);
        try{
        $owner=$wpdb->get_var($wpdb->prepare('SELECT owner_user_id FROM '.\TeachingTools\Database\Installer::sessions_table().' WHERE id=%d FOR UPDATE',$id));
        if((int)$owner!==$actor)throw new DomainException('평가 소유자를 다시 확인하세요.',403);
        $old=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM $table WHERE option_name=%s",$key));
        if((string)$wpdb->last_error!=='')throw new DomainException('평가 보관 상태를 읽지 못했습니다.',503);
        $current=self::decode($old,$id);
        if($current['revision']!==$expected){
            $history=$current['history']??[];$last=$history?end($history):null;
            if($current['revision']===$expected+1&&$current['archived']===$archived&&($last['actor']??null)===$actor&&($last['revision']??null)===$current['revision']){if($wpdb->query('COMMIT')===false)throw new DomainException('평가 보관을 확인하지 못했습니다.',503);return $current;}
            throw new DomainException('보관 상태가 변경되었습니다. 목록을 다시 불러오세요.',409);
        }
        if($current['archived']===$archived){if($wpdb->query('COMMIT')===false)throw new DomainException('평가 보관을 확인하지 못했습니다.',503);return $current;}
        $history=$current['history']??[];$history[]=['revision'=>$expected+1,'archived'=>$archived,'actor'=>$actor,'at'=>gmdate('c')];
        $next=['version'=>1,'sessionId'=>$id,'revision'=>$expected+1,'archived'=>$archived,'history'=>array_slice($history,-20)];$encoded=wp_json_encode($next);
        if($old===null||$old===false){$changed=$wpdb->insert($table,['option_name'=>$key,'option_value'=>$encoded,'autoload'=>'no'],['%s','%s','%s']);}
        else{$changed=$wpdb->query($wpdb->prepare("UPDATE $table SET option_value=%s WHERE option_name=%s AND option_value=%s",$encoded,$key,$old));}
        if($changed!==1)throw new DomainException('보관 상태가 변경되었습니다. 목록을 다시 불러오세요.',409);
        if($wpdb->query('COMMIT')===false)throw new DomainException('평가 보관 상태를 저장하지 못했습니다.',503);
        if(function_exists('wp_cache_delete')){wp_cache_delete($key,'options');wp_cache_delete('notoptions','options');}
        do_action('teaching_tools_assessment_archive_changed',$id,$actor,$next['revision'],$archived);
        return $next;
        }catch(\Throwable $error){$wpdb->query('ROLLBACK');throw $error;}
    }
}
