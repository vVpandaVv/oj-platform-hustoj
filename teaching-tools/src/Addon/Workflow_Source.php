<?php
declare(strict_types=1);
namespace TeachingTools\Addon;
use TeachingTools\Addon\Seating\Runtime_Bridge;
use TeachingTools\Database\Installer;
use TeachingTools\Sessions\Assessment_Designs;
use TeachingTools\Support\Capabilities;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
final class Workflow_Source {
    public static function load(int $actor,array $context,string $operation): array {
        if(($context['source']??null)!=='teaching-tools')throw new \DomainException('평가 원본 식별자가 다릅니다.',403);
        global $wpdb;if($actor!==get_current_user_id()||$actor<1)throw new \DomainException('로그인을 확인하세요.',403);
        $student=(int)$context['student'];$ref=(string)$context['evaluation'];$teacher=Capabilities::can_host();
        if(preg_match('/^design:(quiz|timeattack):([a-f0-9]{32})$/D',$ref,$match)){
            if(!$teacher||$student!==0||$context['assignment']!==$ref)throw new \DomainException('본인의 평가 설계를 선택하세요.',403);$design=Assessment_Designs::one($actor,$match[1],$match[2]);
            return ['teacher'=>true,'gradingMode'=>'workflow','sourceRevision'=>self::hash($design),'rubricRevision'=>'teaching-unscored-v1','rubric'=>[],
                'aiEvidence'=>['design'=>array_intersect_key($design,array_flip(['title','tool','mode','questions','question','duration','problems','settings']))],
                'evidence'=>['design'=>$design],'metadata'=>['canonicalRef'=>$ref,'groupIds'=>[],'groupId'=>0,'title'=>$design['title'],'sourceUrl'=>'/oj-console/addons/teaching-tools/'.$match[1].'?design='.$match[2],'students'=>[],'nextRosterCursor'=>'']];
        }
        $id=preg_match('/^session:([1-9][0-9]*):g:([1-9][0-9]*)$/D',$ref,$match)?(int)$match[1]:self::id($ref,'session:');
        $assigned=(string)$context['assignment'];if($assigned!==$ref&&$assigned!==(string)$id)throw new \DomainException('평가와 수업 세션이 다릅니다.',403);
        $session=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Installer::sessions_table().' WHERE id=%d',$id),ARRAY_A);
        if(!$session||!in_array($session['tool_type'],['quiz','quickboard','timeattack','classroom'],true)||$session['context_type']!=='group')throw new \DomainException('수업 평가 원본을 찾을 수 없습니다.',403);
        $teacher=$teacher&&(int)$session['owner_user_id']===$actor;
        if(!$teacher&&($operation!=='read'||$student!==$actor||!Capabilities::can_join()))throw new \DomainException('수업 평가 권한을 확인하세요.',403);
        $gateway=Runtime_Bridge::contexts();$decision=$gateway?->authorize(new AddonContextAccessRequestV1($actor,'group',$session['context_id'],$teacher?'report':'participate',$student?:null));
        if(!$decision?->isAllowed()||$decision->snapshot()?->lifecycleState()!=='active')throw new \DomainException('현재 그룹과 학생 권한을 확인하세요.',403);
        preg_match('/^group:([1-9][0-9]*)$/D',$session['context_id'],$gm);$group=(int)($gm[1]??0);if(!$group)throw new \DomainException('그룹 식별자를 확인하세요.',403);
        $participant=$student?$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Installer::participants_table().' WHERE session_id=%d AND user_id=%d',$id,$student),ARRAY_A):null;
        // Current assigned members with no response remain explicitly unsubmitted, never zero-scored.

        $state=json_decode($session['state'],true,64,JSON_THROW_ON_ERROR);$data=$participant?json_decode($participant['data'],true,64,JSON_THROW_ON_ERROR):[];
        $responses=array_values(array_filter($state['responses']??$state['votes']??[],static fn($r):bool=>is_array($r)&&(int)($r['student']['id']??$r['userId']??0)===$student));
        $settings=array_intersect_key($state,array_flip(['questions','question','questionIndex','title','type','duration','mode']));
        $submission=['state'=>$participant?'participated':'not_submitted','responses'=>$responses,'quickboard'=>$data['quickboard']??null,'timeattack'=>$data['timeattack']??null];$hash=self::hash([$settings,$submission,$session['status']]);
        $meta=['canonicalRef'=>'session:'.$id.':g:'.$group,'groupIds'=>[$group],'groupId'=>$group,'title'=>($settings['title']??'수업 평가').' #'.$id,
            'sourceUrl'=>'/oj-console/addons/teaching-tools/'.$session['tool_type'].'?workspace=session:'.$id.':g:'.$group,
            'sourceHash'=>$hash,'occurredAt'=>$session['created_at']??null,'students'=>[],'nextRosterCursor'=>''];
        if($teacher)$meta=array_replace($meta,self::roster($gateway,$actor,'group',$session['context_id'],$decision->snapshot()->revision(),$context['rosterCursor']??'',$student,$context['rosterRevision']??null));
        $loaded = ['teacher'=>$teacher,'gradingMode'=>'workflow','sourceRevision'=>$hash,'rubricRevision'=>'teaching-unscored-v1','rubric'=>[],
            'evidence'=>['tool'=>$session['tool_type'],'assignment'=>$settings,'submission'=>$submission,'interpretation'=>'참여·접수 상태를 점수로 바꾸지 않습니다. 수치 평가는 교사가 명시한 루브릭 항목과 원문 근거로 채점합니다.'],'metadata'=>$meta];
        $ownResponses=array_map(static fn(array $response): array=>array_intersect_key($response,array_flip(['id','submittedAt','optionIndex','value','text','questionIndex'])), $responses);
        $ownBoard=is_array($data['quickboard']??null)?array_intersect_key($data['quickboard'],array_flip(['elements','revision','submittedAt'])):[];
        $ownTimed=is_array($data['timeattack']??null)?array_intersect_key($data['timeattack'],array_flip(['answers','responses','text','submittedAt'])):[];
        if($student>0&&($ownResponses||$ownBoard||$ownTimed))$loaded['submission']=['kind'=>'classroom-response','studentId'=>$student,'sessionId'=>$id,
            'tool'=>$session['tool_type'],'responses'=>$ownResponses,'quickboard'=>$ownBoard?:null,'timeattack'=>$ownTimed?:null];
        $loaded['aiEvidence']=['tool'=>$session['tool_type'],'assignment'=>$settings,'responses'=>$ownResponses,
            'quickboard'=>$ownBoard?:null,'timeattack'=>$ownTimed?:null,
            'interpretation'=>'참여나 접수를 자동 점수로 바꾸지 않습니다. 해당 학생의 실제 응답만 근거로 판단합니다.'];
        return $loaded;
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
