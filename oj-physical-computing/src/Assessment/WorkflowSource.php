<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonContextAccessRequestV1, AddonAssignmentRosterQueryV1};
use DomainException;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Support\PlatformAccess;

/** Read native immutable submissions; preserve objective engine rules in the common grading layer. */
final class WorkflowSource
{
    public static function load(int $actor,array $context,string $operation): array
    {
        if($operation==='publication.read.batch')return self::publicationBatch($actor,$context);
        $id=$context['assignment']??''; $student=(int)($context['student']??0);
        if ($actor<1 || $actor!==get_current_user_id() || $student<0 || ($context['source']??'')!=='oj-physical-computing'
            || !is_string($id) || !preg_match('/^[1-9][0-9]*$/D',$id) || filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false || ($context['evaluation']??'')!==$id) {
            throw new DomainException('피지컬 평가 문맥을 확인하세요.');
        }
        $access=new PlatformAccess(); $service=Module::service(); $store=Module::store();
        $teacher=user_can($actor,\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach'));
        if (!$teacher && ($operation!=='read' || $student!==$actor)) { throw new DomainException('본인의 공개 평가만 열람할 수 있습니다.'); }
        if ($teacher) {
            try {$access->requireTeacher();$deployment=$service->owned((int)$id,'deployment');}
            catch (\OjPhysicalComputing\Support\OperationError $error) {
                if ($operation!=='read' || $student!==$actor || !in_array($error->httpStatus,[403,404],true)) throw $error;
                $teacher=false;
            }
        }
        if (!$teacher) {$access->requireLearner();$deployment=$service->learnerSource((int)$id);}
        $type=$deployment['group_id']>0?'group':'class'; $target=(int)$deployment[$type.'_id'];
        if ($target<1) { throw new DomainException('배포 대상이 없는 평가는 연결할 수 없습니다.'); }
        $gateway=Plugin::runtime()?->contexts();
        $decision=$gateway?->authorize(new AddonContextAccessRequestV1($actor,$type,$type.':'.$target,$teacher?'evaluate':'participate',$student?:null));
        $scope=$decision?->snapshot();
        if ($decision?->isAllowed()!==true || !$scope || $scope->type()!==$type || $scope->id()!==$type.':'.$target) {
            throw new DomainException('이 평가의 대상 학생에 접근할 권한이 없습니다.');
        }
        $latest=$student>0?($store->latestForRoster((int)$id,[$student],$deployment)[$student]??null):null;
        $submission=$latest===null?null:$service->submission((int)$latest['id'],$teacher);
        if ($submission!==null && ($submission['parent_id']!==(int)$id || $submission['owner_id']!==$student)) {
            throw new DomainException('제출본과 평가 문맥이 다릅니다.');
        }
        $sheet=$deployment['data']['sheet']; $criteria=$fixed=[];
        foreach ($sheet['rubric'] as $r) {
            $criteria[]=['id'=>$r['id'],'title'=>$r['label'],'maximum'=>$r['maxScore'],'rule'=>'range','step'=>0.01,
                'levels'=>[],'evidenceRequired'=>true];
            if ($teacher && $r['type']==='execution') {
                if ($submission!==null && is_numeric($submission['data']['objective']['score']??null)) {
                    $score=round($submission['data']['objective']['score']*$r['maxScore']/100,2);
                    $fixed[$r['id']]=['score'=>$score,'source'=>'engine',
                        'evidence'=>'배포된 동작 검사 엔진의 원점수 '.$submission['data']['objective']['score'].'/100 × 배점 '.$r['maxScore'].'. 원본 수치 판정은 변경하지 않습니다.'];
                } elseif (str_starts_with($operation,'grade.')) { throw new DomainException('자동 동작 검사 근거가 있는 제출본이 필요합니다.'); }
            }
        }
        $evidence=$teacher?['project'=>$submission['data']['project']??null,'explanation'=>$submission['data']['explanation']??null,
            'objective'=>$submission['data']['objective']??null,'nativeGrade'=>isset($submission['data']['review'])?array_intersect_key($submission['data']['review'],array_flip(['criteria','totalScore','confirmedAt'])):null,
            'rubricRules'=>$sheet['rubric'],'limitations'=>['디지털 시뮬레이션의 객관 실행 결과와 교사 평가를 구분합니다. 실제 전기 안전성 검증이 아닙니다.']]:[];
        $students=$student>0?[['id'=>$student,'name'=>get_userdata($student)?->display_name??('#'.$student)]]:[]; $next=''; $rosterRevision=null;
        if ($teacher) {
            $page=$gateway->listAssignmentLearners(new AddonAssignmentRosterQueryV1($actor,$type,$scope->id(),$scope->revision(),
                $context['rosterRevision']??null,(string)($context['rosterCursor']??''),50));
            if (!$page->isSuccessful()) { throw new DomainException('학생 명단이 변경되었습니다. 처음부터 다시 확인하세요.'); }
            foreach ($page->items() as $learner) { $students[]=['id'=>$learner->learnerUserId(),'name'=>$learner->displayName()]; }
            $students=array_values(array_column($students,null,'id')); $next=$page->nextCursor(); $rosterRevision=$page->rosterRevision();
        }
        $rubricRevision=Schema::hash($sheet['rubric']);
        $confirmed=null; $review=$submission['data']['review']??null;
        if ($teacher && $submission!==null && in_array($submission['state'],['confirmed','reconfirmed','released'],true) && is_numeric($review['totalScore']??null)) {
            $items=[];
            foreach ($review['criteria'] as $r) $items[]=['id'=>$r['id'],'title'=>$r['label'],'score'=>$r['score'],
                    'maximum'=>$r['maxScore'],'evidence'=>$r['evidence']??($fixed[$r['id']]['evidence']??''),'source'=>$r['type']==='execution'?'engine':'teacher'];
            $confirmed=['revision'=>$submission['id'].':'.$submission['revision'],'at'=>$review['confirmedAt']??$submission['updated_at'],
                'actor'=>$review['reviewerId']??null,'grade'=>['total'=>$review['totalScore'],
                    'maximum'=>array_sum(array_column($review['criteria'],'maxScore')),'items'=>$items]];
        }
        $studentOriginal=$teacher && $submission!==null ? ['id'=>$submission['id'],'submittedAt'=>$submission['created_at'],
            'board'=>$deployment['board'],'project'=>self::reportProject($submission['data']['project']),'explanation'=>$submission['data']['explanation']] : null;
        $trusted=['teacher'=>$teacher,'gradingMode'=>'native','confirmedGrade'=>$confirmed,'submission'=>$studentOriginal,'sourceRevision'=>Schema::hash([Service::contentRevision($deployment),$deployment['data']['sheetRevision'],
                $submission['id']??null,$submission['revision']??null,$submission['data']['submissionHash']??null]),
            'rubricRevision'=>$rubricRevision,'rubric'=>['version'=>$rubricRevision,'criteria'=>$criteria],
            'fixedScores'=>$fixed,'evidence'=>$evidence,'metadata'=>['title'=>$deployment['title'],'studentName'=>$student>0?(get_userdata($student)?->display_name??('#'.$student)):'',
                'occurredAt'=>$submission['created_at']??$deployment['created_at'],
                'sourceUrl'=>'/oj-console/addons/oj-physical-computing/assessments?deployment_id='.$id.'&view=assessment&student_id='.$student,
                'groupIds'=>$type==='group'?[$target]:[],'canonicalRef'=>'physical.deployment:'.$id,
                'students'=>$students,'nextRosterCursor'=>$next,'rosterRevision'=>$rosterRevision,
                'assessmentVersion'=>$deployment['data']['sheetRevision'],'submissionVersion'=>$submission['id']??null]];
        if($teacher&&in_array($operation,['grade.ai','output.generate','task.review'],true)){
            if($submission===null)throw new DomainException('학생이 제출한 원문이 있어야 AI 문서를 요청할 수 있습니다.',409);
            $built=(new AiSource(Module::store()))->snapshot('submission:'.$submission['id'].':1',$actor);
            $trusted['aiEvidence']=array_intersect_key($built,array_flip(['assignment','answers','rubric','limitations']));
        }
        if(isset($trusted['aiEvidence'])&&$confirmed!==null)$trusted['aiEvidence']['confirmedAssessment']=$confirmed['grade'];
        if($teacher){
            $basis=[$trusted['sourceRevision'],$trusted['rubricRevision']];
            $trusted['authorizeAi']=static function(array $destination)use($actor,$context,$basis):bool{
                self::consent($context,$destination);$live=self::load($actor,$context,'read');
                if(!$live['teacher']||[$live['sourceRevision'],$live['rubricRevision']]!==$basis)throw new DomainException('AI 전송 전 원본 또는 루브릭 판이 바뀌었습니다.',409);
                return true;
            };
        }
        return $trusted;
    }

    /** Non-code files stay available in the original MakeCode viewer, not as base64/XML PDF text. */
    private static function reportProject(array $project): array
    {
        $files=[];foreach($project['files']??[] as $name=>$body){
            $extension=strtolower(pathinfo((string)$name,PATHINFO_EXTENSION));$text=is_string($body)?$body:json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $item=['name'=>$name,'type'=>$extension,'sha256'=>hash('sha256',$text),'hashBasis'=>'원본 project.files UTF-8 저장 내용'];
            if(in_array($extension,['ts','ino','py','js'],true))$item['text']=$text;
            else $item['exportStatus']='PDF 파일·블록·이미지 첨부 미지원: 원래 보드/MakeCode 제출 화면에서 확인하세요.';
            $files[]=$item;
        }
        return ['files'=>$files];
    }

    private static function consent(array $context,array $destination): bool
    {
        $consent=$context['aiConsent']??null;
        if(!is_array($consent)||($consent['approved']??false)!==true)throw new DomainException('현재 전송 대상에 대한 AI 동의가 필요합니다.',403);
        $scope=false;foreach($consent['contexts']??[] as $candidate){$same=true;foreach(['source','evaluation','assignment','student'] as $key)if(($candidate[$key]??null)!==($context[$key]??null))$same=false;if($same)$scope=true;}
        if(!$scope)throw new DomainException('동의한 학생 평가 범위를 확인하세요.',403);
        $keys=['task_key','provider_key','model_key','profile_fingerprint','profile_key','routing_revision','role'];
        if(count($destination)!==count($keys))throw new DomainException('AI 전송 대상 형식을 확인하세요.',403);
        foreach($consent['destinations']??[] as $candidate){if(!is_array($candidate)||count($candidate)!==count($keys))continue;$same=true;foreach($keys as $key)if(!array_key_exists($key,$candidate)||!array_key_exists($key,$destination)||$candidate[$key]!==$destination[$key])$same=false;if($same)return true;}
        throw new DomainException('AI 전송 배정이 바뀌었습니다. 다시 확인하고 동의하세요.',403);
    }

    private static function publicationBatch(int $actor,array $input): array
    {
        $contexts=$input['publicationContexts']??null;$ids=[];$access=new PlatformAccess();
        if($actor<1||$actor!==get_current_user_id()||!is_array($contexts)||!array_is_list($contexts)||!$contexts||count($contexts)>100)throw new DomainException('공개 결과 목록에 접근할 수 없습니다.',403);
        $access->requireLearner();
        foreach($contexts as $context){$id=$context['assignment']??null;
            if(($context['source']??null)!=='oj-physical-computing'||($context['student']??null)!==$actor||($context['evaluation']??null)!==$id
                ||!is_string($id)||!preg_match('/^[1-9][0-9]*$/D',$id)||filter_var($id,FILTER_VALIDATE_INT)===false)throw new DomainException('공개 평가 문맥을 확인하세요.',403);
            $ids[]=(int)$id;
        }
        $rows=Module::store()->publicationScopes(array_values(array_unique($ids)));
        if(count($rows)!==count(array_unique($ids)))throw new DomainException('배포 목록을 확인하지 못했습니다.',403);
        $groupIds=array_values(array_unique(array_filter(array_map(static fn($r)=>(int)$r['group_id'],$rows))));
        $classIds=array_values(array_unique(array_filter(array_map(static fn($r)=>(int)$r['group_id']>0?0:(int)$r['class_id'],$rows))));
        $groups=$groupIds?$access->learnerGroupIds():[];$classes=$classIds?$access->learnerClassIds():[];
        if($groups===null||$classes===null)throw new DomainException('현재 참여 그룹·수업을 확인하지 못했습니다.',403);
        foreach($groupIds as $id){if(!in_array($id,$groups,true))throw new DomainException('과제의 현재 참여 권한이 없습니다.',403);\OjPhysicalComputing\Support\GroupAudienceAccess::current()->recheckParticipant($actor,$id);}
        foreach($classIds as $id){if(!in_array($id,$classes,true))throw new DomainException('과제의 현재 참여 권한이 없습니다.',403);\OjPhysicalComputing\Support\ClassAudienceAccess::current()->recheckParticipant($actor,$id);}
        return ['teacher'=>false,'authorizedContexts'=>$contexts];
    }
}
