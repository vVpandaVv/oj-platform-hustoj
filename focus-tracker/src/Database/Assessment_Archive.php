<?php
declare(strict_types=1);
namespace FocusTracker\Database;

use FocusTracker\Addon\Context_Resolver;
use FocusTracker\Support\Capabilities;

/** Reversible visibility metadata; never part of an observation's source revision. */
final class Assessment_Archive {
    public const PREFIX = 'focus_tracker_activity_archive_';

    public static function decode(?string $raw): array {
        if ($raw === null) return ['revision'=>0,'archived'=>false,'history'=>[]];
        $state=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($state)||!is_int($state['revision']??null)||$state['revision']<1||!is_bool($state['archived']??null)||!is_array($state['history']??null)) throw new \RuntimeException('archive_metadata');
        return $state;
    }

    public static function states(array $ids): array {
        global $wpdb;
        $ids=array_values(array_unique(array_filter($ids,static fn($id)=>is_int($id)&&$id>0)));
        if (!$ids) return [];
        $keys=array_map(static fn($id)=>self::PREFIX.$id,$ids);
        $rows=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (".implode(',',array_fill(0,count($keys),'%s')).')',...$keys),ARRAY_A);
        if (!is_array($rows)||$wpdb->last_error!=='') throw new \RuntimeException('archive_read');
        $out=array_fill_keys($ids,self::decode(null));
        foreach ($rows as $row) $out[(int)substr($row['option_name'],strlen(self::PREFIX))]=self::decode($row['option_value']);
        return $out;
    }

    public static function state(int $id): array {
        global $wpdb;
        if ($id<1) throw new \DomainException('활동 번호를 확인하세요.',400);
        $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",self::PREFIX.$id));
        if ($wpdb->last_error!=='') throw new \RuntimeException('archive_read');
        return self::decode($raw);
    }

    /** Bind visibility to the original activity IDs without modifying pending questions. */
    public static function hidden_checks(array $rows): array {
        $ids=[];$bindings=[];
        foreach ($rows as $row) {
            $bound=json_decode((string)($row['activity_ids_json']??'null'),true,32,JSON_THROW_ON_ERROR);
            $bindings[$row['id']]=is_array($bound)?array_values(array_filter($bound,static fn($id)=>is_int($id)&&$id>0)):[];
            $ids=[...$ids,...$bindings[$row['id']]];
        }
        $states=self::states($ids);$out=[];
        foreach ($bindings as $key=>$bound) $out[$key]=(bool)array_filter($bound,static fn($id)=>$states[$id]['archived']);
        return $out;
    }
    public static function check_hidden(array $row): bool { return self::hidden_checks([$row])[$row['id']]; }

    public static function hidden(int $id): bool { return self::state($id)['archived']; }

    /** Owner/context authorization and retry receipt are rechecked under the existing mutation lock. */
    public static function change(int $actor,int $id,array $input): array {
        if ($actor<1||$actor!==get_current_user_id()||!Capabilities::can_manage()) throw new \DomainException('평가 보관 권한을 확인하세요.',403);
        if (!is_bool($input['archived']??null)||!is_int($input['revision']??null)||$input['revision']<0
            ||!is_string($input['commandId']??null)||!preg_match('/^[A-Za-z0-9_-]{16,80}$/D',$input['commandId'])) throw new \DomainException('평가 보관 요청을 확인하세요.',400);
        global $wpdb;
        if (false===$wpdb->query('START TRANSACTION')) throw new \RuntimeException('archive_begin');
        try {
            if (!Activity_Repository::lock_mutations()) throw new \RuntimeException('archive_lock');
            $activity=Activity_Repository::find($id,true);
            if (!$activity||$activity['status']===Activity_Repository::STATUS_DELETED||(int)$activity['owner_user_id']!==$actor) throw new \DomainException('활동을 찾을 수 없습니다.',404);
            if (!Context_Resolver::authorize($actor,$activity['context_type'],$activity['context_id'],Context_Resolver::OPERATION_REPORT)) throw new \DomainException('현재 대상의 평가 보관 권한이 없습니다.',403);
            $old=self::state($id);$digest=hash('sha256',json_encode([$id,$actor,$input['revision'],$input['archived']],JSON_THROW_ON_ERROR));
            if (($old['commandId']??null)===$input['commandId']) {
                if (!hash_equals($old['digest']??'',$digest)) throw new \DomainException('동일한 요청 번호의 내용이 다릅니다.',409);
            } else {
                if ($old['revision']!==$input['revision']) throw new \DomainException('보관 상태가 변경되었습니다. 목록을 다시 불러오세요.',409);
                $next=['revision'=>$old['revision']+1,'archived'=>$input['archived'],'commandId'=>$input['commandId'],'digest'=>$digest,
                    'history'=>array_slice([...$old['history'],['actor'=>$actor,'archived'=>$input['archived'],'at'=>gmdate('c')]],-100)];
                $key=self::PREFIX.$id;
                $written=$old['revision']===0?$wpdb->insert($wpdb->options,['option_name'=>$key,'option_value'=>wp_json_encode($next),'autoload'=>'no'])
                    :$wpdb->update($wpdb->options,['option_value'=>wp_json_encode($next)],['option_name'=>$key]);
                if ($written!==1) throw new \RuntimeException('archive_write');
                $old=$next;
            }
            if (false===$wpdb->query('COMMIT')) throw new \RuntimeException('archive_commit');
            if (function_exists('wp_cache_delete')) wp_cache_delete(self::PREFIX.$id,'options');
            return ['id'=>$id,'archived'=>$old['archived'],'archiveRevision'=>$old['revision']];
        } catch (\Throwable $error) { $wpdb->query('ROLLBACK'); throw $error; }
    }
}
