<?php
declare(strict_types=1);
namespace FocusTracker\Addon;
use FocusTracker\Database\Activity_Repository;
use FocusTracker\Database\Teacher_Journal;
use FocusTracker\Support\Capabilities;
use FocusTracker\Scoring\Activity_Score_Service;
use FocusTracker\Privacy\Privacy_Guard;
final class Workflow_Source {
    public static function load(int $actor,array $context,string $operation): array {
        if(($context['source']??null)!=='focus-tracker')throw new \DomainException('평가 원본 식별자가 다릅니다.',403);
        if($actor!==get_current_user_id()||$actor<1)throw new \DomainException('로그인 정보를 확인하세요.',403);
        if(str_starts_with((string)($context['evaluation']??''),'focus.design:')){
            $ref=substr($context['evaluation'],strlen('focus.design:'));
            if($context['assignment']!==$context['evaluation']||(int)$context['student']!==0||!Capabilities::can_manage())throw new \DomainException('본인의 관찰 설계를 선택하세요.',403);
            $design=\FocusTracker\Database\Observation_Design::read($actor,$ref);if(!$design)throw new \DomainException('저장한 관찰 작업본이 없습니다.',403);
            return ['teacher'=>true,'gradingMode'=>'workflow','sourceRevision'=>self::hash($design),'rubricRevision'=>'observation-no-grade-v1','rubric'=>[],
                'aiEvidence'=>['design'=>array_intersect_key($design['scope']??[],array_flip(['name','weight_focus','weight_selfreg','weight_activity','observation_policy'])),
                    'interpretation'=>'관측 신호를 실제 집중·인성 점수로 단정하지 않습니다.'],
                'evidence'=>['design'=>$design,'interpretation'=>'관측 신호를 실제 집중·인성 점수로 단정하지 않습니다.'],
                'metadata'=>['canonicalRef'=>'focus.design:'.$ref,'title'=>$design['scope']['name'],'groupIds'=>[],'groupId'=>0,'students'=>[],'nextRosterCursor'=>'',
                    'sourceUrl'=>'/oj-console/addons/focus-tracker?design='.rawurlencode($ref).'&view=design','designContext'=>$context]];
        }
        $id=self::id($context['evaluation']??null,'focus.activity:');if(self::id($context['assignment']??null,'focus.activity:')!==$id)throw new \DomainException('평가와 관찰 활동이 다릅니다.',403);
        $activity=Activity_Repository::find($id);if(!$activity||$activity['status']===Activity_Repository::STATUS_DELETED)throw new \DomainException('현재 관찰 활동을 찾을 수 없습니다.',403);
        $student=(int)$context['student'];$teacher=Capabilities::can_manage()&&Capabilities::can_view()&&(int)$activity['owner_user_id']===$actor;
        if(!$teacher&&\FocusTracker\Database\Assessment_Archive::hidden($id))throw new \DomainException('현재 관찰 활동을 찾을 수 없습니다.',403);
        $revision=Context_Resolver::authorize($actor,$activity['context_type'],$activity['context_id'],$teacher?'report':'participate',$student?:null);
        if(!$revision||(!$teacher&&($operation!=='read'||$student!==$actor||!Capabilities::can_view_self())))throw new \DomainException('관찰 활동과 학생의 현재 권한을 확인하세요.',403);
        $group=preg_match('/^group:([1-9][0-9]*)$/D',$activity['context_id'],$m)?(int)$m[1]:0;
        $meta=['canonicalRef'=>'focus.activity:'.$id,'groupIds'=>$group?[$group]:[],'groupId'=>$group,'title'=>$activity['name'],
            'sourceUrl'=>'/oj-console/addons/focus-tracker?activity='.$id.'&view=roster','occurredAt'=>$activity['ends_at'],'students'=>[],'nextRosterCursor'=>''];
        if($teacher)$meta=array_replace($meta,self::roster(Runtime_Bridge::contexts(),$actor,$activity['context_type'],$activity['context_id'],$revision,$context['rosterCursor']??'',$student,$context['rosterRevision']??null));
        $source=[];$journal=[];$observation=[];
        if($student){$loaded=\FocusTracker\Privacy\Privacy_Guard::run($student,static function()use($activity,$student,$id){$raw=Activity_Score_Service::score_and_inputs_for_learner($activity,$student);return ['inputs'=>$raw['inputs'],'metrics'=>$raw['metrics'],'journal'=>Teacher_Journal::read($id,$student),'observation'=>\FocusTracker\Rest\Controllers\Scores_Controller::observation($activity,$student)];});if(is_wp_error($loaded))throw new \DomainException('삭제·보관 정책에 따라 관찰 원문을 읽을 수 없습니다.',403);$source=$loaded['inputs'];$journal=$teacher?$loaded['journal']:[];$observation=$loaded['observation'];}
        $hash=self::hash([$activity,$source,$journal]);
        return array_replace(['teacher'=>$teacher,'gradingMode'=>'workflow','sourceRevision'=>$hash,'rubricRevision'=>'observation-no-grade-v1','rubric'=>[],
            'aiEvidence'=>['activity'=>array_intersect_key($activity,array_flip(['name','starts_at','ends_at','observation_policy'])),
                'metrics'=>array_intersect_key($loaded['metrics']??[],array_flip(['total_active_seconds','total_hidden_seconds','focus_ratio','blur_count','avg_recovery_seconds','activity_window_ratio','data_status','needs_review','has_delivery_gaps','has_observation_gaps'])),
                'observation'=>array_intersect_key($observation,array_flip(['windowStartsAtMs','windowEndsAtMs','dataStatus','needsReview','finalized','hasDeliveryGaps','hasObservationGaps'])),
                'interpretation'=>'관측 신호와 수집 누락을 그대로 해석합니다. 교사 비공개 일지·접속 주소·학생 명단은 전송하지 않으며 실제 집중·인성의 판정이나 자동 성적으로 단정하지 않습니다.'],
            'evidence'=>['activity'=>$activity,'observation'=>$observation,'teacherJournal'=>$journal,
                'interpretation'=>'페이지 활성·입력·실행·제출은 관측 신호입니다. 실제 집중력·인성의 판정이나 자동 성적이 아니며, 알 수 없음과 수집 누락을 0점으로 바꾸지 마세요.'],
            'metadata'=>$meta+['sourceHash'=>$hash,'designRef'=>$activity['design_ref']??null,'designVersion'=>$activity['design_version']??null],
            'deploymentSnapshot'=>$activity['workflow_snapshot']??null],self::frozen($activity['workflow_snapshot']??null));
    }

    public static function deploymentSnapshot(int $actor,string $ref,array $design): ?array {
        $gateway=Runtime_Bridge::assessment_workflow();if(!$gateway)throw new \DomainException('평가 배포에는 공통 평가 연결이 필요합니다. 일반 관찰은 평가 선택을 해제해 주세요.',409);
        $ctx=['source'=>'focus-tracker','evaluation'=>'focus.design:'.$ref,'assignment'=>'focus.design:'.$ref,'student'=>0];
        $snapshot=$gateway->deploymentSnapshot($actor,$ctx);
        if(!hash_equals(self::hash($design),$snapshot['sourceRevision']??''))throw new \DomainException('검토한 관찰 설계 판이 바뀌었습니다.',409);
        return $snapshot;
    }
    private static function frozen(?array $snapshot): array {return !empty($snapshot['rubric'])?['rubric'=>$snapshot['rubric'],'rubricRevision'=>$snapshot['rubricRevision'],'rubricLocked'=>true]:[];}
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
