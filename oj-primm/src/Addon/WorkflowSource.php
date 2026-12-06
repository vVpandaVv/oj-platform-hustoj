<?php
declare(strict_types=1);
namespace OjPrimm\Addon;
use OjPrimm\Core\Plugin;
use OjPrimm\Support\PlatformGateway;
use OjPrimm\Application\ObservationReport;
final class WorkflowSource {
    public static function load(int $actor,array $context,string $operation): array {
        if(($context['source']??null)!=='oj-primm')throw new \DomainException('평가 원본 식별자가 다릅니다.',403);
        if($actor!==get_current_user_id()||$actor<1)throw new \DomainException('로그인 정보를 확인하세요.',403);
        if($operation==='publication.read.batch')return WorkflowPublication::authorizeBatch($actor,$context);
        $id=self::id($context['evaluation']??null,'primm.activity:');
        if(self::id($context['assignment']??null,'primm.activity:')!==$id)throw new \DomainException('평가와 활동이 다릅니다.',403);
        $activity=Plugin::repository()->findActivity($id);if(!$activity)throw new \DomainException('활동을 찾을 수 없습니다.',403);
        $student=(int)$context['student'];$access=new PlatformGateway(Plugin::runtime(...));$teacher=false;
        try {$access->assertRole('teach');if($activity['context_type']==='design'){if((int)$activity['creator_user_id']!==$actor||$student!==0)throw new \DomainException('내 설계가 아닙니다.',403);}else{$access->authorize($activity['context_type'],$activity['context_id'],'report',$student?:null);}$teacher=true;}catch(\DomainException $error){if($operation!=='read'||$student!==$actor)throw $error;$access->assertRole('learn');$access->authorize($activity['context_type'],$activity['context_id'],'participate',$actor);if($activity['status']!=='active')throw new \DomainException('공개 중인 활동이 아닙니다.',403);}
        $attempt=$student?Plugin::repository()->findAttempt($id,$student):null;
        $group=preg_match('/^group:([1-9][0-9]*)$/D',$activity['context_id'],$m)?(int)$m[1]:0;
        $meta=['canonicalRef'=>'primm.activity:'.$id,'groupIds'=>$group?[$group]:[],'groupId'=>$group,'title'=>$activity['title'],
            'sourceUrl'=>'/oj-console/addons/oj-primm?activity='.$id,'occurredAt'=>$attempt['updated_at']??null,'students'=>[],'nextRosterCursor'=>''];
        if($teacher && $activity['context_type']!=='design'){$authorized=$access->authorize($activity['context_type'],$activity['context_id'],'report',$student?:null);$gateway=Plugin::runtime()->contexts();$revision=$gateway->authorize(new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1($actor,$activity['context_type'],$activity['context_id'],'report',$student?:null))->snapshot()?->revision();if(!$revision)throw new \DomainException('현재 대상 판을 확인하세요.',403);$meta+=[];$meta=array_replace($meta,self::roster($gateway,$actor,$activity['context_type'],$activity['context_id'],$revision,$context['rosterCursor']??'',$student,$context['rosterRevision']??null));}
        $source=['activity'=>self::authoring($activity),'attempt'=>$attempt];
        $submission = $student && $attempt ? ['submission'=>['kind'=>'primm-response','activityId'=>$id,'studentId'=>$student,
            'version'=>$attempt['version']??0,'responses'=>$attempt['responses']??[],'code'=>$attempt['draft_code']??'',
            'completedStages'=>$attempt['completed_stages']??[],'currentStage'=>$attempt['current_stage']??null]] : [];
        return array_replace(['teacher'=>$teacher,'gradingMode'=>'workflow','sourceRevision'=>self::hash($source),'rubricRevision'=>'primm-process-v1','rubric'=>[],
            'aiEvidence'=>['activity'=>array_intersect_key($activity,array_flip(['title','language','code','input','expected_output','assessment_criteria'])),
                'lesson'=>array_intersect_key($activity['lesson']??[],array_flip(['language','title','objectives','demo','stages','support'])),
                'responses'=>$attempt['responses']??[],'code'=>$attempt['draft_code']??'',
                'completedStages'=>$attempt['completed_stages']??[],
                'interpretation'=>'PRIMM 단계 완료율을 자동 성적으로 환산하지 않습니다. 학생의 응답과 작성 코드를 근거로 판단합니다.'],
            'evidence'=>['activity'=>$activity,'responses'=>$attempt['responses']??[],'code'=>$attempt['draft_code']??'',
                'processResult'=>$attempt?ObservationReport::result($attempt):null,'interpretation'=>'과정 완료율은 성적이 아닙니다. 수치 채점은 교사가 명시한 학습 루브릭으로 확정합니다.'],
            'metadata'=>$meta+['sourceHash'=>self::hash($source),'designContext'=>['source'=>'oj-primm','evaluation'=>(string)$id,'assignment'=>(string)$id,'student'=>0]],'deploymentSnapshot'=>$activity['workflow_snapshot']??null],$submission,!empty($activity['workflow_snapshot']['rubric'])?['rubric'=>$activity['workflow_snapshot']['rubric'],'rubricRevision'=>$activity['workflow_snapshot']['rubricRevision'],'rubricLocked'=>true]:[]);
    }

    private static function authoring(array $activity): array {return array_diff_key($activity,array_flip(['created_at','updated_at','status','reviewed_by','reviewed_at','revision','workflow_snapshot','assessment_mode']));}
    public static function deploymentSnapshot(int $actor,array $activity): ?array {
        $runtime=Plugin::runtime();if(!$runtime||!method_exists($runtime,'assessmentWorkflow'))throw new \DomainException('평가 배포에는 공통 평가 연결이 필요합니다. 일반 수업 배포는 평가 선택을 해제해 주세요.');
        $ctx=['source'=>'oj-primm','evaluation'=>(string)$activity['id'],'assignment'=>(string)$activity['id'],'student'=>0];
        $snapshot=$runtime->assessmentWorkflow()->deploymentSnapshot($actor,$ctx);
        if(!hash_equals(self::hash(['activity'=>self::authoring($activity),'attempt'=>null]),$snapshot['sourceRevision']??''))throw new \DomainException('검토한 PRIMM 자료 판이 바뀌었습니다.',409);
        return $snapshot;
    }
    public static function requiresWorkflowReview(array $profile=[]): bool {return ($profile['assessment_mode']??false)===true;}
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
