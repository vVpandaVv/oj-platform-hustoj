<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;
final class Privacy
{
    public static function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters',static function(array $items):array{$items['oj-physical-assessment']=['exporter_friendly_name'=>'피지컬 컴퓨팅 평가','callback'=>[self::class,'export']];return $items;});
        add_filter('wp_privacy_personal_data_erasers',static function(array $items):array{$items['oj-physical-assessment']=['eraser_friendly_name'=>'피지컬 컴퓨팅 평가','callback'=>[self::class,'erase']];return $items;});
        foreach(['delete_user','wpmu_delete_user','oj_physical_computing_pc_erase'] as $hook)add_action($hook,[self::class,'eraseUser']);
    }
    private static function table(): string {global $wpdb;return '`'.str_replace('`','``',$wpdb->prefix.'oj_physical_computing_pc_records').'`';}
    public static function export(string $email,int $page=1): array|\WP_Error
    {
        $user=get_user_by('email',$email);if(!$user)return ['data'=>[],'done'=>true];global $wpdb;$table=self::table();
        $rows=$wpdb->get_results($wpdb->prepare("SELECT r.* FROM {$table} r INNER JOIN (SELECT id FROM {$table} WHERE owner_id=%d AND kind<>'pupilnote' ORDER BY id LIMIT 1 OFFSET %d) k ON r.id=k.id WHERE r.owner_id=%d AND r.kind<>'pupilnote'",$user->ID,max(0,$page-1),$user->ID),ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error!=='')return new \WP_Error('pc_export_failed','평가 기록을 내보내지 못했습니다.');
        $data=[];foreach($rows as $row){$content=json_decode($row['data_json'],true,64,JSON_THROW_ON_ERROR);if($row['kind']==='submission'){
            if($row['state']==='reconfirmed'){$row['state']='released';$content['review']=$content['publishedReview'];}
            $keys=$row['state']==='released'?['project','explanation','review','releasedAt']:['project','explanation'];
            if($row['state']==='released'&&($content['releaseIncludesNotes']??false)===true&&is_string($content['publishedNote']??null))$keys[]='publishedNote';
            $content=array_intersect_key($content,array_flip($keys));if($row['state']!=='released')$row['score']=null;
            if(isset($content['review']))$content['review']=Schema::reviewView($content['review'],true);
        }unset($row['data_json'],$row['token'],$row['source_hash']);$row['data']=$content;$data[]=['group_id'=>'oj-physical-assessment','group_label'=>'피지컬 컴퓨팅 평가','item_id'=>'oj-physical-assessment-'.$row['id'],'data'=>[['name'=>'평가 기록','value'=>wp_json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]]];}
        return ['data'=>$data,'done'=>$rows===[]];
    }
    public static function erase(string $email,int $page=1): array|\WP_Error
    {
        $user=get_user_by('email',$email);if(!$user)return ['items_removed'=>false,'items_retained'=>false,'messages'=>[],'done'=>true];
        try{$count=self::batch((int)$user->ID);return ['items_removed'=>$count>0,'items_retained'=>false,'messages'=>[],'done'=>$count<100];}catch(\Throwable){return new \WP_Error('pc_erase_failed','평가 기록을 삭제하지 못했습니다. 다시 시도해 주세요.');}
    }
    private static function batch(int $actor): int
    {
        global $wpdb;$table=self::table();$removed=0;
        foreach(['owner_id','teacher_id'] as $key){$ids=$wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE {$key}=%d ORDER BY id LIMIT %d",$actor,100-$removed));if(!is_array($ids)||$wpdb->last_error!=='')throw new \RuntimeException('Assessment erasure failed.');if(!$ids)continue;$slots=implode(',',array_fill(0,count($ids),'%d'));$n=$wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE {$key}=%d AND id IN ({$slots})",$actor,...$ids));if($n===false)throw new \RuntimeException('Assessment erasure failed.');$removed+=$n;if($removed>=100)break;}
        return $removed;
    }
    public static function eraseUser(int $id): void
    {
        try{$more=self::batch($id)>=100;}catch(\Throwable){$more=true;update_option('oj_physical_computing_pc_privacy_error',gmdate('c'),false);}
        if($more&&!wp_next_scheduled('oj_physical_computing_pc_erase',[$id]))wp_schedule_single_event(time()+60,'oj_physical_computing_pc_erase',[$id]);
    }
    public static function purge(int $days): bool
    {
        if($days<=0)return false;global $wpdb;$table=self::table();$cutoff=gmdate('Y-m-d H:i:s',time()-$days*86400);
        $remaining=100;
        foreach(['submission','pupilnote'] as $kind){
            $ids=$wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE kind=%s AND created_at<%s ORDER BY created_at,id LIMIT %d",$kind,$cutoff,$remaining));
            if(!is_array($ids)||$wpdb->last_error!=='')throw new \RuntimeException('Assessment retention failed.');
            if($ids){$slots=implode(',',array_fill(0,count($ids),'%d'));if($wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE kind=%s AND created_at<%s AND id IN ({$slots})",$kind,$cutoff,...$ids))===false)throw new \RuntimeException('Assessment retention failed.');}
            $remaining-=count($ids);if(!$remaining)return true;
        }
        return false;
    }
}
