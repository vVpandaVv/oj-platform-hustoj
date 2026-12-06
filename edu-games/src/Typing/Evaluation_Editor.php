<?php
declare(strict_types=1);
namespace EduGames\Typing;

final class Evaluation_Editor {
    private static function revision(array $row): string {return hash('sha256',wp_json_encode([$row['title'],$row['status'],$row['config_json'],$row['audit_json']]));}
    public static function form(int $id): array|\WP_Error {
        $row=Service::owned($id);if(is_wp_error($row))return $row;
        global $wpdb;$count=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Repository::table('runs').' WHERE evaluation_id=%d',$id));
        if(!is_numeric($count))return Service::error('응시 상태를 확인하지 못했습니다.',500);
        $config=json_decode($row['config_json'],true);
        return ['evaluation'=>Service::teacher_overview($row),'revision'=>self::revision($row),'started'=>(int)$count>0,
            'samples'=>array_map(static fn($s)=>array_intersect_key($s,array_flip(['id','title','language'])),$config['samples'])];
    }
    public static function save(int $id,array $p): array|\WP_Error {
        $owned=Service::owned($id);if(is_wp_error($owned))return $owned;
        if(!is_string($p['revision']??null)||!preg_match('/^[a-f0-9]{64}$/D',$p['revision']))return Service::error('평가 수정을 다시 열어 주세요.',409);
        $result=Repository::evaluation_transaction($id,static function()use($id,$p){
            $row=Service::owned($id);if(is_wp_error($row))return $row;
            if(!hash_equals(self::revision($row),$p['revision']))return Service::error('다른 창에서 평가가 변경되었습니다. 수정을 다시 열어 주세요.',409);
            global $wpdb;$count=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Repository::table('runs').' WHERE evaluation_id=%d',$id));
            $rows=$wpdb->get_results($wpdb->prepare('SELECT user_id,groups_json FROM '.Repository::table('targets').' WHERE evaluation_id=%d',$id),ARRAY_A);
            if(!is_numeric($count)||!is_array($rows))return Service::error('평가와 대상 명단을 읽지 못했습니다.',500);
            $targets=[];foreach($rows as $target)$targets[(int)$target['user_id']]=json_decode($target['groups_json'],true);
            $old=json_decode($row['config_json'],true);$input=Evaluation_Config::build($p,$old,(int)$count>0,$targets);if(is_wp_error($input))return $input;
            if(!empty($old['previewRequired'])||Evaluation_Config::revision($old)!==Evaluation_Config::revision($input['config']))$input['config']['previewRequired']=true;
            $next=$input['targets'];$table=Repository::table('targets');
            $removed=array_diff(array_keys($targets),array_keys($next));
            foreach(array_chunk($removed,400) as $ids)if(false===$wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE evaluation_id=%d AND user_id IN (".implode(',',array_fill(0,count($ids),'%d')).')',$id,...$ids)))return Service::error('대상 명단을 저장하지 못했습니다.',500);
            $added=[];
            foreach($next as $user=>$groups){
                if(!isset($targets[$user])){$added[]=[$id,$user,wp_json_encode($groups)];continue;}
                if($groups!==$targets[$user]&&false===$wpdb->query($wpdb->prepare("UPDATE {$table} SET groups_json=%s WHERE evaluation_id=%d AND user_id=%d",wp_json_encode($groups),$id,$user)))return Service::error('대상 명단을 저장하지 못했습니다.',500);
            }
            foreach(array_chunk($added,400) as $batch){$args=[];foreach($batch as $values)array_push($args,...$values);if(false===$wpdb->query($wpdb->prepare("INSERT INTO {$table} (evaluation_id,user_id,groups_json) VALUES ".implode(',',array_fill(0,count($batch),'(%d,%d,%s)')),...$args)))return Service::error('대상 명단을 저장하지 못했습니다.',500);}
            $changes=[];foreach($input['config'] as $key=>$value)if(wp_json_encode($old[$key]??null)!==wp_json_encode($value))$changes[]=$key;if($row['title']!==$input['title'])$changes[]='title';
            $audit=json_decode($row['audit_json'],true);$audit[]=['actor'=>get_current_user_id(),'action'=>'updated','changes'=>$changes,'at'=>gmdate('c')];
            $ok=$wpdb->query($wpdb->prepare('UPDATE '.Repository::table('evaluations').' SET title=%s,config_json=%s,audit_json=%s WHERE id=%d',$input['title'],wp_json_encode($input['config']),wp_json_encode(array_slice($audit,-100)),$id));
            if(false===$ok)return Service::error('평가 수정을 저장하지 못했습니다.',500);
            return ['evaluation'=>Service::teacher_overview(Repository::evaluation($id))];
        });
        if(!is_wp_error($result))do_action('edu_games_typing_evaluation_changed',get_current_user_id(),$id,'updated');
        return $result;
    }
}
