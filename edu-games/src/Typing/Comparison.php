<?php
declare(strict_types=1);
namespace EduGames\Typing;

final class Comparison {
    public static function student(int $evaluationId,int $user): array|\WP_Error {
        $evaluation=Service::owned($evaluationId);if(is_wp_error($evaluation))return $evaluation;
        global $wpdb;
        $target=$wpdb->get_var($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d AND user_id=%d',$evaluationId,$user));
        if((int)$target!==$user)return Service::error('평가 대상 학생이 아닙니다.',404);
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.Repository::table('runs')." WHERE evaluation_id=%d AND user_id=%d AND status='finished' AND version IN (%s,%s,%s,%s) ORDER BY attempt_no DESC LIMIT 4",$evaluationId,$user,Rules::VERSION,Rules::SPACE_VERSION,Rules::PREVIOUS_VERSION,Rules::LEGACY_VERSION),ARRAY_A);
        if(!is_array($rows))return Service::error('비교할 응시 이력을 읽지 못했습니다.',500);
        if(count($rows)>3)return Service::error('응시 이력이 허용 범위를 넘어 개별 확인이 필요합니다.',409);
        $attempts=[];$recorded=[];$recalculated=[];$unavailable=0;
        foreach($rows as $row){
            $saved=['id'=>(int)$row['id'],'attemptNo'=>(int)$row['attempt_no'],'version'=>$row['version'],'status'=>'finished']+json_decode($row['metrics_json'],true,512,JSON_THROW_ON_ERROR);
            $comparison=self::recalculate($row);$recorded[]=$saved;
            if($comparison['available'])$recalculated[]=['id'=>(int)$row['id'],'attemptNo'=>(int)$row['attempt_no'],'version'=>Rules::VERSION,'status'=>'finished']+$comparison['metrics'];else $unavailable++;
            $attempts[]=['attemptNo'=>(int)$row['attempt_no'],'recorded'=>$saved,'comparison'=>$comparison];
        }
        return ['userId'=>$user,'version'=>Rules::VERSION,'recorded'=>self::best($recorded),'recalculated'=>self::best($recalculated),'incomplete'=>$unavailable>0,'unavailableCount'=>$unavailable,'attempts'=>$attempts];
    }
    private static function best(array $rows): ?array {
        usort($rows,static fn($a,$b)=>((int)$b['qualified']<=>(int)$a['qualified'])?:($b['effectiveCpm']<=>$a['effectiveCpm'])?:($b['inputAccuracy']<=>$a['inputAccuracy'])?:($a['id']<=>$b['id']));
        return $rows[0]??null;
    }
    public static function recalculate(array $row): array {
        if($row['status']!=='finished')return ['available'=>false,'reason'=>'응시가 끝난 뒤 비교할 수 있습니다.'];
        $key='edutyping_cmp5_'.hash('sha256',$row['token'].':'.$row['revision'].':'.$row['state_json']);
        if(function_exists('get_transient')){$cached=get_transient($key);if(is_array($cached)&&($cached['available']??false)&&($cached['version']??'')===Rules::VERSION)return $cached;}
        try{
            $s=Repository::state($row);
            $replay=self::replay($row,$s,Rules::VERSION);
            $replay['status']='finished';if(!empty($s['verificationIssue']))$replay['verificationIssue']=$s['verificationIssue'];else unset($replay['verificationIssue']);
            $result=['available'=>true,'version'=>Rules::VERSION,'metrics'=>Rules::metrics($replay,$s['deadline']),'reason'=>''];
            if(function_exists('set_transient'))set_transient($key,$result,86400);
            return $result;
        }catch(\Throwable $error){return ['available'=>false,'version'=>Rules::VERSION,'reason'=>'원본 입력 이력이 없거나 불완전해 새 기준으로 재계산할 수 없습니다.'];}
    }
    /** Replay only server-accepted edits and verify the final checkpoint before using the output. */
    public static function replay(array $row,array $s,string $version,?callable $completedInput=null): array {
            $replay=Rules::create($s['samples'],$s['durationSeconds'],(float)$s['minAccuracy'],(float)$s['startedAt'],$version,$s['lineEnding']??'enter');
            $replay['storageVersion']=2;$replay['journalCount']=0;$count=0;
            if(Rules::incremental($s)){
                global $wpdb;$batches=$wpdb->get_results($wpdb->prepare('SELECT revision,events_json,event_count FROM '.Repository::table('batches').' WHERE run_id=%d ORDER BY revision ASC',(int)$row['id']),ARRAY_A);
                if(!is_array($batches))throw new \RuntimeException('Missing batches');
                $chunks=[];$lastRevision=0;
                foreach($batches as $batch){
                    $events=json_decode($batch['events_json'],true,512,JSON_THROW_ON_ERROR);
                    if(!is_array($events)||!array_is_list($events)||count($events)>400||count($events)!==(int)$batch['event_count']||(int)$batch['revision']<=$lastRevision)throw new \RuntimeException('Invalid batch');
                    $lastRevision=(int)$batch['revision'];$chunks[]=$events;
                }
                $expected=$s['journalCount'];
            }else{
                if(!isset($s['journal'])||!is_array($s['journal'])||!array_is_list($s['journal']))throw new \RuntimeException('Missing original journal');
                $chunks=array_chunk($s['journal'],400);$expected=count($s['journal']);
            }
            // Replay only server-accepted edits; transport flags remain the original verdict.
            foreach($chunks as $events){if(!$events)continue;$count+=count($events);if($count>30000)throw new \RuntimeException('Journal limit');$replay=Rules::apply($replay,$events,$s['deadline']+Rules::transport_grace($s),false,$completedInput);}
            if($count!==$expected)throw new \RuntimeException('Incomplete journal');
            foreach(['input','sampleIndex','completed','completedCharacters','attempted','correctAttempts','mistakes','insertions','lastAt'] as $field)if(!array_key_exists($field,$s)||$replay[$field]!==$s[$field])throw new \RuntimeException('Journal does not reproduce the stored checkpoint');
            return $replay;
    }
}
