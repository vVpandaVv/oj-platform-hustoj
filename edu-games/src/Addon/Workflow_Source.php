<?php
declare(strict_types=1);
namespace EduGames\Addon;
use EduGames\Typing\{Service,Repository,Evaluation_Config,Review,Rubric};
use EduGames\Support\Capabilities;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
final class Workflow_Source {
    public static function load(int $actor,array $context,string $operation): array {
        if(($context['source']??null)!=='edu-games')throw new \DomainException('평가 원본 식별자가 다릅니다.',403);
        global $wpdb;if($actor!==get_current_user_id()||$actor<1)throw new \DomainException('로그인을 확인하세요.',403);
        if($operation==='publication.read.batch')return Workflow_Publication::authorizeBatch($actor,$context);
        $id=self::id($context['evaluation']??null,'typing:');if(self::id($context['assignment']??null,'typing:')!==$id)throw new \DomainException('평가와 과제가 다릅니다.',403);
        $evaluation=Repository::evaluation($id);if(!$evaluation)throw new \DomainException('타이핑 평가를 찾을 수 없습니다.',403);
        $student=(int)$context['student'];$teacher=Capabilities::can_manage()&&((int)$evaluation['owner_id']===$actor||Capabilities::can_admin());
        if (!$teacher&&$evaluation['status']!=='open') throw new \DomainException('현재 볼 수 없는 평가입니다.',403);
        if(!$teacher&&($operation!=='read'||$student!==$actor||!Capabilities::can_play()))throw new \DomainException('타이핑 평가 권한을 확인하세요.',403);
        $config=json_decode($evaluation['config_json'],true,64,JSON_THROW_ON_ERROR);$gateway=Runtime_Bridge::contexts();$groups=[];
        foreach($config['contexts']??[] as $target){if(($target['type']??'')!=='group'||!preg_match('/^group:([1-9][0-9]*)$/D',$target['id']??'',$m))continue;
            $decision=$gateway?->authorize(new AddonContextAccessRequestV1($actor,'group',$target['id'],$teacher?'report':'participate',$student?:null));
            if($decision?->isAllowed()&&$decision->snapshot()?->lifecycleState()==='active')$groups[]=(int)$m[1];}
        if(!$groups&&$student>0)throw new \DomainException('현재 평가 대상과 그룹 권한을 확인하세요.',403);
        if($student&&!$wpdb->get_var($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d AND user_id=%d',$id,$student)))throw new \DomainException('평가 대상 학생이 아닙니다.',403);
        $result=[];$runs=[];$native=null;$outputs=[];
        if($student){if($teacher){$result=Service::results($id,1,20,false,$student);if(is_wp_error($result))throw new \DomainException($result->get_error_message(),403);}
            $runs=$wpdb->get_results($wpdb->prepare('SELECT id,revision,status,version,attempt_no,state_json,metrics_json,effective_cpm,input_accuracy,qualified,completed_at FROM '.Repository::table('runs').' WHERE evaluation_id=%d AND user_id=%d ORDER BY attempt_no DESC LIMIT 1000',$id,$student),ARRAY_A);
            if(!is_array($runs)||$wpdb->last_error)throw new \RuntimeException('타이핑 원본 읽기 실패');}
        $criteria=[];$fixed=[];$rubricResult=$result['rubricResult']??null;
        foreach($config['rubric']??[] as $index=>$criterion){$levels=[];foreach($criterion['levels'] as $i=>$level)$levels[]=['id'=>'L'.$i,'label'=>(string)$level['min'].' 이상','score'=>$level['points'],'description'=>$criterion['metric'].' 측정값 '.$level['min'].' 이상'];
            $maximum=max(array_column($levels,'score'));$key=$criterion['metric'];$criteria[]=['id'=>$key,'title'=>$criterion['label'],'maximum'=>$maximum,'rule'=>'fixed','required'=>true,'evidenceRequired'=>true,'levels'=>$levels];
            if(isset($rubricResult['criteria'][$index]['score']))$fixed[$key]=['score'=>$rubricResult['criteria'][$index]['score'],'evidence'=>'서버가 검증한 '.$key.' 측정 공식과 배포된 수치 구간','source'=>'engine'];}
        $rubric=$criteria?['version'=>Evaluation_Config::revision($config),'criteria'=>$criteria]:[];$rubricRevision=self::hash($rubric);
        if($student && $criteria && !$rubricResult && in_array($operation,['grade.save','grade.confirm','grade.ai'],true))throw new \DomainException('완료된 실제 타이핑 기록을 확인한 뒤 수치 루브릭을 채점하세요.');
        $review=$result['review']??[];
        if(!empty($review['scoreApproved'])&&is_array($review['score']['rubricResult']??null)){$grade=$review['score']['rubricResult'];$native=['grade'=>['total'=>$grade['total'],'maximum'=>$grade['maximum'],'items'=>$grade['criteria']],
            'revision'=>self::hash($review['score']),'rubricRevision'=>$rubricRevision,'at'=>$review['scoreApprovedAt']];
            if(!empty($review['feedbackApproved']))$outputs['feedback']=['body'=>implode("\n\n",array_filter([$review['feedback']??'',$review['strengths']??'',$review['nextSteps']??'',$review['overall']??''])),'data'=>array_intersect_key($review,array_flip(['feedback','strengths','nextSteps','overall'])),'revision'=>self::hash(array_intersect_key($review,array_flip(['feedback','strengths','nextSteps','overall']))),'at'=>$review['feedbackApprovedAt']];
            if(!empty($review['noteApproved'])&&empty($review['noteRecheck']))$outputs['note']=['body'=>$review['note'],'revision'=>self::hash([$review['noteBasis'],$review['note']]),'at'=>$review['noteApprovedAt']];}
        $proof=['config'=>$config,'runs'=>array_map(static fn(array $r):array=>array_intersect_key($r,array_flip(['id','revision','status','version'])), $runs)];$hash=self::hash($proof);
        $canonicalRefs=[];foreach($groups as $gid)$canonicalRefs[$gid]='typing:'.$id.':'.$gid;
        $meta=['canonicalRef'=>'typing:'.$id.':'.($groups[0]??0),'canonicalRefs'=>$canonicalRefs,'groupIds'=>array_values(array_unique($groups)),'groupId'=>$groups[0]??0,'title'=>$evaluation['title'],
            'sourceUrl'=>'/oj-console/addons/edu-games/typing-evaluations?evaluation='.$id,'gradingUrl'=>'/oj-console/addons/edu-games/typing-evaluations?evaluation='.$id.'&stage=evaluate',
            'occurredAt'=>$runs[0]['completed_at']??null,'sourceHash'=>$hash,'students'=>[],'nextRosterCursor'=>''];
        if($teacher){$cursor=$context['rosterCursor']??'';$offset=$cursor===''?0:filter_var($cursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);if($offset===false)throw new \DomainException('명단 커서를 확인하세요.');
            $summary=$wpdb->get_row($wpdb->prepare('SELECT COUNT(*) AS n,MAX(user_id) AS maximum,SUM(user_id) AS total FROM '.Repository::table('targets').' WHERE evaluation_id=%d',$id),ARRAY_A);$rosterRevision=self::hash([$config['contexts']??[],$summary]);
            if(!empty($context['rosterRevision'])&&!hash_equals($rosterRevision,$context['rosterRevision']))throw new \DomainException('명단 판이 바뀌었습니다.',409);
            $rows=$wpdb->get_results($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d ORDER BY user_id LIMIT 51 OFFSET %d',$id,$offset),ARRAY_A);if(!is_array($rows)||$wpdb->last_error)throw new \RuntimeException('명단 읽기 실패');$more=count($rows)>50;foreach(array_slice($rows,0,50) as $row){$uid=(int)$row['user_id'];$u=get_userdata($uid);$meta['students'][]=['id'=>$uid,'name'=>$u?$u->display_name:'학생 #'.$uid];}if($student&&!in_array($student,array_column($meta['students'],'id'),true)){$u=get_userdata($student);$meta['students'][]=['id'=>$student,'name'=>$u?$u->display_name:'학생 #'.$student];}$meta['rosterRevision']=$rosterRevision;$meta['nextRosterCursor']=$more?(string)($offset+50):'';}
        $loaded = ['teacher'=>$teacher,'gradingMode'=>'workflow','sourceRevision'=>$hash,'rubricRevision'=>$rubricRevision,'rubric'=>$rubric,'fixedScores'=>$fixed,
            'confirmedGrade'=>$native,'approvedOutputs'=>$outputs,'protectedCriteria'=>$criteria,'evidence'=>['assignment'=>array_intersect_key($config,array_flip(['samples','language','durationSeconds','minAccuracy','lineEnding','version','rubric'])),
                'attempts'=>array_map(static fn(array $r):array=>['id'=>$r['id'],'attempt'=>$r['attempt_no'],'status'=>$r['status'],'version'=>$r['version'],'state'=>json_decode($r['state_json'],true),'metrics'=>json_decode($r['metrics_json'],true)],$runs),
                'interpretation'=>'정확도·CPM 원본 공식은 보존합니다. 엔진 수치 규칙과 교사가 새로 정의한 학습 루브릭 판단을 구분합니다.'], 'metadata'=>$meta];
        // Raw, source-owned typing measurements are separate from the teacher's
        // grade/publication. Never derive these values from the input checkpoint.
        $loaded['summaryMetrics'] = self::summaryMetrics($runs, $config);
        if (!$teacher && $student === $actor) {
            $loaded['learnerSummaryMetrics'] = $loaded['summaryMetrics'];
            $loaded['metadata']['ownResultUrl'] = home_url('/oj-addons/edu-games/games/code-typing') . '?evaluation=' . $id;
        }
        $finished = array_values(array_filter($runs, static fn(array $run): bool => $run['status'] === 'finished'));
        if ($student > 0 && $finished) {
            // This is the learner's stored checkpoint, not reconstructed complete code or a teacher score.
            $loaded['submission'] = ['kind'=>'typing-attempt-record','studentId'=>$student,'evaluationId'=>$id,
                'language'=>$config['language']??null,'checkpointOnly'=>true,
                'attempts'=>array_map(static function(array $run): array {
                    $state=json_decode($run['state_json'],true,512,JSON_THROW_ON_ERROR);
                    return ['id'=>(int)$run['id'],'version'=>$run['version'],'attempt'=>(int)$run['attempt_no'],'completedAt'=>$run['completed_at'],
                        'metrics'=>self::safeMetrics($run),
                        'checkpoint'=>array_intersect_key($state,array_flip(['input','sampleIndex','completed','completedCode','completedCharacters']))];
                },$finished)];
        }
        $loaded['aiEvidence']=['assignment'=>$loaded['evidence']['assignment'],
            'attempts'=>array_map(static fn(array $attempt):array=>['attempt'=>$attempt['attempt'],'status'=>$attempt['status'],
                'checkpoint'=>array_intersect_key($attempt['state']??[],array_flip(['input','sampleIndex','completed','completedCode','completedCharacters'])),
                'metrics'=>$attempt['metrics']],$loaded['evidence']['attempts']),
            'interpretation'=>$loaded['evidence']['interpretation']];
        return $loaded;
    }

    /** Stored metrics only. Zero is a measurement; absent/invalid fields are null. */
    private static function safeMetrics(array $run): array {
        $stored = json_decode((string)($run['metrics_json'] ?? ''), true);
        $metrics = [];
        foreach (['effectiveCpm', 'inputAccuracy'] as $key) {
            $value = is_array($stored) ? ($stored[$key] ?? null) : null;
            $metrics[$key] = (is_int($value) || is_float($value)) && is_finite((float)$value)
                && $value >= 0 && ($key !== 'inputAccuracy' || $value <= 100) ? $value : null;
        }
        return $metrics;
    }

    /** Keep the same complete-trial choice as the original typing result. */
    private static function summaryMetrics(array $runs, array $config): array {
        $current = array_values(array_filter($runs, static fn(array $run): bool => $run['version'] === ($config['version'] ?? null)));
        $representative = Rubric::best_finished($current, $config['rubric'] ?? []);
        $provisional = false;
        if ($representative === null) {
            foreach ($current as $run) {
                if ($run['status'] === 'running') { $representative = $run; $provisional = true; break; }
            }
        }
        $stored = $representative === null ? ['effectiveCpm'=>null, 'inputAccuracy'=>null] : self::safeMetrics($representative);
        $summary = [];
        foreach ([['effectiveCpm','타수 (유효 CPM)','CPM',1], ['inputAccuracy','입력 정확도','%',2]] as [$key,$label,$unit,$precision]) {
            $summary[] = ['key'=>$key, 'label'=>$label, 'value'=>$stored[$key], 'unit'=>$unit, 'precision'=>$precision,
                'state'=>$stored[$key] === null ? 'unmeasured' : ($provisional ? 'provisional' : 'measured'),
                'attempt'=>$representative === null ? null : (int)$representative['attempt_no'],
                'version'=>$representative['version'] ?? ($config['version'] ?? null)];
        }
        return $summary;
    }

    private static function roster(object $gateway,int $actor,string $type,string $id,string $revision,string $cursor,int $student,?string $rosterRevision=null): array {
        if (!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterGatewayV1) { throw new \DomainException('평가 대상 명단을 확인할 수 없습니다.',403); }
        $page=$gateway->listAssignmentLearners(new \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterQueryV1($actor,$type,$id,$revision,$rosterRevision,$cursor,50));
        if (!$page->isSuccessful() || !$page->rosterRevision()) { throw new \DomainException('현재 평가 대상 명단을 확인하세요.',403); }
        $students=[]; foreach($page->items() as $item) {$students[]=['id'=>$item->learnerUserId(),'name'=>$item->managementName()];}
        if ($student>0 && !in_array($student,array_column($students,'id'),true)) {$user=get_userdata($student);$students[]=['id'=>$student,'name'=>$user?$user->display_name:'학생 #'.$student];}
        return ['students'=>$students,'nextRosterCursor'=>$page->nextCursor(),'rosterRevision'=>$page->rosterRevision()];
    }
    private static function hash(array $data): string {return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION));}
    private static function id(mixed $value,string $prefix): int {if(!is_string($value)&&!is_int($value))throw new \DomainException('평가 식별자를 확인하세요.');$value=(string)$value;if(str_starts_with($value,$prefix))$value=substr($value,strlen($prefix));if(!preg_match('/^[1-9][0-9]{0,17}$/D',$value))throw new \DomainException('평가 식별자를 확인하세요.');return (int)$value;}
}
