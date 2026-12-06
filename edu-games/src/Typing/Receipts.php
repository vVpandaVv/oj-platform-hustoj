<?php
declare(strict_types=1);
namespace EduGames\Typing;

use EduGames\Rankings\Page;

final class Receipts {
    /** Page IDs have already passed the teacher's evaluation scope. Count learners, not retries. */
    public static function counts(array $ids): array|\WP_Error {
        if (!$ids) return [];
        global $wpdb;
        $runs=Repository::table('runs'); $targets=Repository::table('targets');
        $slots=implode(',',array_fill(0,count($ids),'%d'));
        $rows=$wpdb->get_results($wpdb->prepare("SELECT t.evaluation_id, COUNT(DISTINCT t.user_id) AS submitted
            FROM {$targets} t JOIN {$runs} r ON r.evaluation_id=t.evaluation_id AND r.user_id=t.user_id
            WHERE t.evaluation_id IN ({$slots}) AND r.status='finished' GROUP BY t.evaluation_id",...$ids),ARRAY_A);
        return is_array($rows)&&!$wpdb->last_error ? array_column($rows,'submitted','evaluation_id') : Service::error('제출 인원을 읽지 못했습니다.',500);
    }

    /**
     * D-017 제출 현황: the whole roster is read once (a class-sized list), then filtered by
     * 배포 그룹 / 학생 이름 / 제출 여부 and paged. groupStats feeds the 배포 table (one row per group).
     */
    public static function roster(int $id,$page,$size,array $filters=[]): array|\WP_Error {
        $owned=Service::owned($id); if(is_wp_error($owned))return $owned;
        foreach(['group','search','status'] as $key)if(isset($filters[$key])&&!is_string($filters[$key]))return Service::error('제출 현황 조회 조건을 확인하세요.');
        $group=(string)($filters['group']??'');$search=trim(sanitize_text_field((string)($filters['search']??'')));$status=(string)($filters['status']??'all');
        if(!in_array($status,['all','submitted','running','absent'],true)||count(Rules::chars($search))>100)return Service::error('제출 현황 조회 조건을 확인하세요.');
        global $wpdb;
        $runs=Repository::table('runs'); $targets=Repository::table('targets');
        $rows=$wpdb->get_results($wpdb->prepare("SELECT t.user_id, t.groups_json, SUM(CASE WHEN r.status='finished' THEN 1 ELSE 0 END) AS attempts,
            SUM(CASE WHEN r.status='running' THEN 1 ELSE 0 END) AS running, MAX(CASE WHEN r.status='finished' THEN r.completed_at END) AS submitted_at
            FROM {$targets} t LEFT JOIN {$runs} r ON r.evaluation_id=t.evaluation_id AND r.user_id=t.user_id
            WHERE t.evaluation_id=%d GROUP BY t.user_id, t.groups_json ORDER BY t.user_id",$id),ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error)return Service::error('제출 명단을 읽지 못했습니다.',500);
        $names=$rows?array_column(get_users(['include'=>array_column($rows,'user_id'),'fields'=>['ID','display_name'],'blog_id'=>0]),'display_name','ID'):[];
        $all=[];$groups=[];$stats=[];
        foreach($rows as $r){
            $labels=json_decode((string)$r['groups_json'],true);$labels=is_array($labels)?array_values(array_unique(array_map('strval',$labels))):[];
            $attempts=(int)$r['attempts'];$state=$attempts?'submitted':((int)$r['running']?'running':'absent');
            foreach($labels as $label){$groups[$label]=true;$stats[$label]??=['group'=>$label,'targets'=>0,'submitted'=>0];$stats[$label]['targets']++;if($attempts)$stats[$label]['submitted']++;}
            $all[]=['userId'=>(int)$r['user_id'],'name'=>$names[$r['user_id']]??'학생 #'.$r['user_id'],'groups'=>$labels,
                'attempts'=>$attempts,'state'=>$state,'submittedAt'=>$r['submitted_at']];
        }
        $groups=array_keys($groups);sort($groups,SORT_STRING);ksort($stats,SORT_STRING);
        if($group!==''&&!isset($stats[$group]))return Service::error('배포 그룹을 확인하세요.');
        $scoped=array_values(array_filter($all,static fn($r)=>$group===''||in_array($group,$r['groups'],true)));
        $summary=['total'=>count($scoped),'submitted'=>0,'running'=>0,'absent'=>0];
        foreach($scoped as $r)$summary[$r['state']]++;
        $shown=array_values(array_filter($scoped,static fn($r)=>($status==='all'||$r['state']===$status)&&($search===''||preg_match('/'.preg_quote($search,'/').'/iu',$r['name'])===1)));
        $summary['shown']=count($shown);
        $pagination=Page::meta(count($shown),$page,$size);
        $counts=self::counts([$id]);if(is_wp_error($counts))return $counts;
        return ['submittedCount'=>(int)($counts[$id]??0),'summary'=>$summary,'groups'=>$groups,'groupStats'=>array_values($stats),
            'filters'=>['group'=>$group,'search'=>$search,'status'=>$status],'pagination'=>$pagination,
            'rows'=>array_slice($shown,$pagination['offset'],$pagination['perPage'])];
    }

    public static function original(int $id,int $user): array|\WP_Error {
        $owned=Service::owned($id); if(is_wp_error($owned))return $owned;
        global $wpdb;
        $runs=Repository::table('runs'); $targets=Repository::table('targets');
        $rows=$wpdb->get_results($wpdb->prepare("SELECT r.id,r.attempt_no,r.state_json FROM {$targets} t JOIN {$runs} r
            ON r.evaluation_id=t.evaluation_id AND r.user_id=t.user_id WHERE t.evaluation_id=%d AND t.user_id=%d
            AND r.status='finished' ORDER BY r.attempt_no DESC LIMIT 4",$id,$user),ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error)return Service::error('제출 원문을 읽지 못했습니다.',500);
        if(!$rows)return Service::error('완료된 제출이 없습니다.',404);
        if(count($rows)>3)return Service::error('응시 횟수를 확인하세요.',409);
        $attempts=[];
        foreach($rows as $row){
            try {
                $state=Repository::state($row);
                $texts=[];
                if(!is_int($state['completed']??null)||!is_string($state['input']??null))throw new \RuntimeException();
                if($state['completed']>0){
                    Comparison::replay($row,$state,$state['version'],static function(string $input)use(&$texts){$texts[]=$input;});
                }
                if($state['input']!==''||!$texts)$texts[]=$state['input'];
            }catch(\Throwable $error){$texts=null;}
            $attempts[]=['runId'=>(int)$row['id'],'attemptNo'=>(int)$row['attempt_no'],'texts'=>$texts];
        }
        return ['evaluationId'=>$id,'userId'=>$user,'attempts'=>$attempts];
    }
}
