<?php
declare(strict_types=1);
namespace OJ\EssayInterview;
use OJ\EssayInterview\Core\Plugin;
use DomainException;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonCapabilityKeyV1,AddonContextAccessRequestV1};
final class WorkflowSource {
    public static function load(int $actor,array $context,string $operation): array {
        if(($context['source']??null)!=='oj-essay-interview')throw new \DomainException('평가 원본 식별자가 다릅니다.',403);
        global $wpdb;if($actor!==get_current_user_id()||$actor<1)throw new \DomainException('로그인을 확인하세요.',403);
        if($operation==='publication.read.batch')return self::publicationBatch($actor,$context['publicationContexts']??[]);
        $assignment=self::id($context['assignment']??null,'essay.design:');$evaluation=(string)($context['evaluation']??'');$targetId=0;
        if(str_starts_with($evaluation,'essay.target:'))$targetId=self::id($evaluation,'essay.target:');elseif(self::id($evaluation,'essay.design:')!==$assignment)throw new \DomainException('평가와 과제가 다릅니다.',403);
        $student=(int)$context['student'];$teacher=current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::TEACH));$row=Authoring::own($assignment,$actor);$teacher=$teacher&&!is_wp_error($row);
        if($student>0&&!str_starts_with($evaluation,'essay.target:'))throw new \DomainException('배포를 선택한 문서 작업에서 학생 결과를 열어 주세요.',403);
        if(!$teacher&&($operation!=='read'||$student!==$actor||!current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::LEARN))))throw new \DomainException('논술 평가 권한을 확인하세요.',403);
        if(!$teacher){$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.$wpdb->prefix.'oj_essay_assignments WHERE id=%d',$assignment),ARRAY_A);if(!$row)throw new \DomainException('평가를 찾을 수 없습니다.',403);}
        if (!$teacher&&!empty($row['archived'])) throw new \DomainException('현재 볼 수 없는 평가입니다.',403);
        $session=$student?Store::row($assignment,$student,false,!$teacher):null;if(is_wp_error($session))throw new \DomainException('해당 학생의 응시 원문을 확인하세요.',403);
        if($session){if($targetId&&(int)$session['target_id']!==$targetId)throw new \DomainException('선택 배포와 학생 응시가 다릅니다.',403);$targetId=(int)$session['target_id'];}
        $target=$targetId?$wpdb->get_row($wpdb->prepare('SELECT * FROM '.$wpdb->prefix.'oj_essay_targets WHERE id=%d AND assignment_id=%d',$targetId,$assignment),ARRAY_A):null;
        if($student&&!$target)throw new \DomainException('배포 대상이 없습니다.',403);
        $gateway=Plugin::runtime()?->contexts();$group=0;$meta=['students'=>[],'nextRosterCursor'=>''];
        if(!$target&&$teacher){
            $target=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.$wpdb->prefix.'oj_essay_targets WHERE assignment_id=%d ORDER BY id LIMIT 1',$assignment),ARRAY_A);
            if($wpdb->last_error)throw new \RuntimeException('배포 대상을 조회하지 못했습니다.');
        }
        if($target){
            if($target['context_type']==='individual'){
                if($teacher){$scope=DeploymentReport::scope($assignment,$actor,(int)$target['id']);if(is_wp_error($scope))throw new \DomainException('현재 담당 학생 범위를 확인하세요.',403);$meta=self::localRoster($assignment,(int)$target['id'],$context);}
                elseif(!$session||(int)$session['target_id']!==(int)$target['id'])throw new \DomainException('본인 응시 결과만 확인할 수 있습니다.',403);
            }else{
                $decision=$gateway?->authorize(new AddonContextAccessRequestV1($actor,$target['context_type'],$target['context_id'],$teacher?'report':'participate',$student?:null));
                if(!$decision?->isAllowed()||$decision->snapshot()?->lifecycleState()!=='active')throw new \DomainException('현재 그룹·학생 권한을 확인하세요.',403);
                if(preg_match('/^group:([1-9][0-9]*)$/D',$target['context_id'],$m))$group=(int)$m[1];
                if($teacher)$meta=self::roster($gateway,$actor,$target['context_type'],$target['context_id'],$decision->snapshot()->revision(),$context['rosterCursor']??'',$student,$context['rosterRevision']??null);
            }
        }
        if(!$teacher){
            if(($row['status']??'')!=='deployed')throw new \DomainException('공개 결과의 배포 상태를 확인하세요.',403);
            return ['teacher'=>false,'gradingMode'=>'native','rubricLocked'=>true,'sourceRevision'=>self::hash(['assignment'=>$assignment,'target'=>$targetId,'student'=>$student]),'rubricRevision'=>'native-public','rubric'=>[],'evidence'=>[],'metadata'=>[]];
        }
        $policy=Store::policy($row);$rubric=[];foreach($policy['criteria'] as $index=>$criterion){$levels=[];foreach($criterion['levels']??[] as $i=>$level)$levels[]=['id'=>'L'.$i,'label'=>Store::isSocratic($row)?($level['achievementLevel']??('수준 '.($i+1))):'수준 '.($i+1),'score'=>$level['score'],'description'=>$level['description']??''];$maximum=$criterion['max']??($levels?max(array_column($levels,'score')):0);if($maximum<=0)continue;$rubric[]=['id'=>'criterion-'.($index+1),'title'=>$criterion['label'],'maximum'=>$maximum,'rule'=>$levels?'fixed':'range','step'=>0.0001,'levels'=>$levels,'required'=>true,'evidenceRequired'=>true];}
        $rubricRevision=self::hash($policy['criteria']);$definition=$rubric?['version'=>$rubricRevision,'criteria'=>$rubric]:[];
        $grade=$session?json_decode($session['teacher_grade']??'',true):null;$confirmed=null;$outputs=[];$gradeProof=null;
        if($session&&(int)($session['reviewed_by']??0)>0&&Grading::gradeComplete($grade)&&(!Store::isSocratic($row)||($grade['by']??'')==='teacher')){
            $gradeProof=['total'=>$grade['total'],'maximum'=>$grade['max'],'items'=>array_map(static fn(array $i):array=>array_intersect_key($i,array_flip(['label','score','max','reason','evidence','assessmentState','evidenceStatus','baseScoreApplied','baseScoreReason','achievementLevel','standardCodes'])),$grade['items']??[])];
            $confirmed=['grade'=>$gradeProof,'revision'=>self::hash($gradeProof),'rubricRevision'=>$rubricRevision,'actor'=>(int)$session['reviewed_by'],'at'=>$session['reviewed_at']];
            if(Grading::feedbackApproved($grade)){$texts=Grading::feedbackSummary($grade);$outputs['feedback']=['body'=>implode("\n\n",array_filter($texts)),'data'=>$texts,'revision'=>self::hash($texts),'at'=>$grade['feedbackApprovedAt']??null];}
            $note=StudentNotes::state($session,$target,StudentNotes::options($row));if(!empty($note['approved'])&&empty($note['stale']))$outputs['note']=['body'=>$note['text'],'revision'=>$note['key'],'at'=>$session['reviewed_at']];
        }
        $source=['assignment'=>array_intersect_key($row,array_flip(['id','revision','rubric','blueprint','materials','content_map','status'])),
            'submission'=>$session?array_intersect_key($session,array_flip(['id','attempt','target_id','transcript','status','finished_at'])):null,'confirmed'=>$gradeProof];$hash=self::hash($source);
        $meta+=['title'=>$row['title']?:$row['topic'],'canonicalRef'=>$targetId?'essay.target:'.$targetId:'essay.design:'.$assignment,
            'assessmentVersion'=>$row['revision']??null,'submissionVersion'=>$session['id']??null,'attempt'=>$session['attempt']??null,
            'groupIds'=>$group?[$group]:[],'groupId'=>$group,'sourceHash'=>$hash,'occurredAt'=>$session['finished_at']??null,
            'studentName'=>$student>0&&function_exists('get_userdata')?(get_userdata($student)?->display_name??('학생 #'.$student)):'',
            'sourceUrl'=>'/oj-console/addons/oj-essay-interview?assignment_id='.$assignment.'&step=grading&target_id='.$targetId.'&student='.$student,
            'gradingUrl'=>'/oj-console/addons/oj-essay-interview?assignment_id='.$assignment.'&step=grading'.($targetId?'&target_id='.$targetId:'').'&student='.$student];
        if(Store::isSocratic($row)){$meta+=['assessmentStatus'=>$grade['assessmentStatus']??'pending','baseScoreCount'=>$grade['baseScoreCount']??0,'requiresTeacherConfirmation'=>$confirmed===null];}
        $trusted=['teacher'=>$teacher,'gradingMode'=>'native','rubricLocked'=>true,'sourceRevision'=>$hash,'rubricRevision'=>$rubricRevision,'rubric'=>$definition,
            'confirmedGrade'=>$confirmed,'approvedOutputs'=>$outputs,'metadata'=>$meta,'evidence'=>['assignment'=>$source['assignment'],'transcript'=>$session?json_decode($session['transcript']??'[]',true):[],
                'teacherConfirmedGrade'=>$gradeProof,'interpretation'=>'AI 제안은 교사의 기존 논술 채점 화면에서 검토·확정합니다. 원문 마감·재응시·단서 감점 정책을 유지합니다.']];
        if(Store::isSocratic($row)){$trusted['evidence']['interpretation']='미판정은 0점이 아닙니다. 시간 종료 기본점수는 점수 합계에 포함되지만 성취 확인으로 해석하지 않습니다. 항목의 baseScoreApplied/assessmentState와 실제 학생 근거를 구분하세요.';}
        $trusted['submission']=self::submission($session);
        if($teacher&&in_array($operation,['output.generate','grade.ai','task.review'],true)){
            if($trusted['submission']===null)throw new DomainException('실제 문답 원문이 없는 학생은 문서를 직접 작성하세요.',409);
            $trusted['aiEvidence']=['activity'=>['title'=>$meta['title'],'criteria'=>array_map(static fn(array $criterion):array=>array_intersect_key($criterion,array_flip(['label','goal','levels','max','unobservedScore','standardCodes'])),$policy['criteria'])],
                'conversation'=>$trusted['submission']['messages'],'reflection'=>$trusted['submission']['reflection'],'confirmedAssessment'=>$gradeProof];
            if(Store::isSocratic($row)){$trusted['aiEvidence']['activity']['standards']=$policy['standards']??[];$trusted['aiEvidence']['assessmentInterpretation']='baseScoreApplied=true인 시간 종료 기본점수는 성취가 낮다고 확인한 점수가 아닙니다. baseScoreReason과 실제 학생 발언을 구분하고, 미관찰/미판정이나 기본점수만으로 오개념·낮은 성취를 지어내지 마세요.';}
        }
        if($teacher){$basis=[$hash,$rubricRevision];$trusted['authorizeAi']=static function(array $destination)use($actor,$context,$basis):bool{
            self::consent($context,$destination);$fresh=self::load($actor,$context,'read');
            if(!$fresh['teacher']||[$fresh['sourceRevision'],$fresh['rubricRevision']]!==$basis)throw new DomainException('문답 또는 평가 기준판이 바뀌었습니다.',409);
            return true;
        };}
        return $trusted;

    }

    private static function submission(?array $session): ?array {
        if(!$session)return null;$messages=[];
        foreach(json_decode($session['transcript']??'[]',true)?:[] as $message){
            if(in_array($message['role']??null,['assistant','student'],true)&&is_string($message['text']??null))$messages[]=['role'=>$message['role'],'text'=>$message['text']];
        }
        if(!$messages)return null;
        return ['sessionId'=>(int)$session['id'],'attempt'=>(int)$session['attempt'],'submittedAt'=>$session['finished_at']??null,'messages'=>$messages,'reflection'=>(string)($session['reflection']??''),'exportScope'=>'학생에게 제시된 문항과 학생 답변·성찰 텍스트. 비공개 자료·분석·교사 메모·그림 파일 미포함.'];
    }
    private static function consent(array $context,array $destination): bool {
        $consent=$context['aiConsent']??null;if(!is_array($consent)||($consent['approved']??false)!==true)throw new DomainException('현재 AI 전송 대상에 동의하세요.',403);
        $scope=false;foreach($consent['contexts']??[] as $candidate){$same=true;foreach(['source','evaluation','assignment','student'] as $key)if(($candidate[$key]??null)!==($context[$key]??null))$same=false;if($same)$scope=true;}
        if(!$scope)throw new DomainException('동의한 학생의 평가 범위를 확인하세요.',403);
        $keys=['task_key','provider_key','model_key','profile_fingerprint','profile_key','routing_revision','role'];
        if(count($destination)!==count($keys))throw new DomainException('AI 전송 대상 형식을 확인하세요.',403);
        foreach($consent['destinations']??[] as $candidate){if(!is_array($candidate)||count($candidate)!==count($keys))continue;$same=true;foreach($keys as $key)if(!array_key_exists($key,$candidate)||!array_key_exists($key,$destination)||$candidate[$key]!==$destination[$key])$same=false;if($same)return true;}
        throw new DomainException('AI 배정이 바뀌었습니다. 다시 확인하고 동의하세요.',403);
    }

    private static function publicationBatch(int $actor,array $contexts): array {
        $authorized=self::studentContexts($actor,$contexts);
        if(count($authorized)!==count($contexts))throw new \DomainException('현재 그룹·응시 대상이 아닌 결과가 포함되어 있습니다.',403);
        return ['teacher'=>false,'authorizedContexts'=>$contexts];
    }

    /** Check native participation rights independently of the result store. */
    public static function studentContexts(int $actor,array $contexts): array {
        global $wpdb;
        if(!$contexts)return [];
        if($actor<1||$actor!==get_current_user_id()||count($contexts)>100||!current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::LEARN)))throw new \DomainException('본인 공개 결과 조회 범위를 확인하세요.',403);
        $clauses=[];$args=[$actor];$expected=[];
        foreach($contexts as $c){
            if(!is_array($c)||($c['source']??null)!=='oj-essay-interview'||($c['student']??null)!==$actor)throw new \DomainException('본인 결과만 조회할 수 있습니다.',403);
            $assignment=self::id($c['assignment']??null,'essay.design:');$target=self::id($c['evaluation']??null,'essay.target:');
            $key=$assignment.':'.$target;$expected[$key]=true;$clauses[]='(s.assignment_id=%d AND s.target_id=%d)';array_push($args,$assignment,$target);
        }
        $base=$wpdb->prefix.'oj_essay_';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT DISTINCT s.assignment_id,s.target_id,t.context_type,t.context_id FROM {$base}sessions s JOIN {$base}assignments a ON a.id=s.assignment_id JOIN {$base}targets t ON t.id=s.target_id AND t.assignment_id=a.id WHERE s.student_id=%d AND a.status='deployed' AND a.archived=0 AND (".implode(' OR ',$clauses).')',...$args),ARRAY_A);
        if(!is_array($rows)||$wpdb->last_error)throw new \RuntimeException('공개 결과 원본을 확인하지 못했습니다.');
        $gateway=Plugin::runtime()?->contexts();$grants=[];
        foreach($rows as $row){if($row['context_type']==='individual'){unset($expected[$row['assignment_id'].':'.$row['target_id']]);continue;}$scope=$row['context_type'].':'.$row['context_id'];if(!array_key_exists($scope,$grants)){if(!$gateway)throw new \DomainException('현재 그룹 참여 권한 연결을 확인하세요.',503);$grant=$gateway->authorize(new AddonContextAccessRequestV1($actor,$row['context_type'],$row['context_id'],'participate',$actor));if(!$grant||(method_exists($grant,'code')&&$grant->code()==='addon_context_unavailable'))throw new \DomainException('현재 그룹 참여 권한 연결을 확인하세요.',503);$grants[$scope]=$grant->isAllowed()&&$grant->snapshot()?->lifecycleState()==='active';}if($grants[$scope])unset($expected[$row['assignment_id'].':'.$row['target_id']]);}
        return array_values(array_filter($contexts,static fn(array $c):bool=>!isset($expected[self::id($c['assignment'],'essay.design:').':'.self::id($c['evaluation'],'essay.target:')])));
    }

    private static function localRoster(int $assignment,int $target,array $context): array {
        global $wpdb;
        $ids=$wpdb->get_col($wpdb->prepare('SELECT DISTINCT student_id FROM '.$wpdb->prefix.'oj_essay_sessions WHERE assignment_id=%d AND target_id=%d ORDER BY student_id LIMIT 1001',$assignment,$target));
        if(!is_array($ids)||$wpdb->last_error||count($ids)>Deployment::MAX_STUDENTS)throw new \RuntimeException('배포 명단 범위를 확인하지 못했습니다.');
        $ids=array_map('intval',$ids);$revision=self::hash(['assignment'=>$assignment,'target'=>$target,'students'=>$ids]);
        if(isset($context['rosterRevision'])&&$context['rosterRevision']!==$revision)throw new \DomainException('배포 명단이 바뀌었습니다. 다시 불러오세요.',409);
        $cursor=$context['rosterCursor']??'';$after=0;
        if($cursor!==''){if(!preg_match('/^local:([0-9]+):([a-f0-9]{64})$/D',$cursor,$m)||$m[2]!==$revision)throw new \DomainException('학생 명단 페이지가 바뀌었습니다.',409);$after=(int)$m[1];}
        $remaining=array_values(array_filter($ids,static fn(int $id):bool=>$id>$after));$page=array_slice($remaining,0,50);$students=[];
        foreach($page as $id){$user=get_userdata($id);$students[]=['id'=>$id,'name'=>$user?$user->display_name:'학생 #'.$id];}
        return ['students'=>$students,'rosterRevision'=>$revision,'nextRosterCursor'=>count($remaining)>50?'local:'.end($page).':'.$revision:''];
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
