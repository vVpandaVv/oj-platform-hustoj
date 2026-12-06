<?php
declare(strict_types=1);
namespace OjPrimm\Addon;

use DomainException;
use OjPrimm\Core\Plugin;
use OjPrimm\Support\PlatformGateway;

/** The stored PRIMM attempt, never its zero-ID read projection, owns participation. */
final class Participation
{
    public const SOURCE='oj-primm';
    public static function gateway(): ?object { return class_exists(Plugin::class,false)?RuntimeBridge::participation():null; }
    public static function scope(array $a,bool $draft=false): array
    {return ['source'=>self::SOURCE,'assignment'=>(string)$a['id'],'deployment'=>$draft||!in_array($a['status']??'active',['active','withdrawn'],true)?'draft':(string)$a['id']];}
    public static function context(array $a,array $attempt): array
    {if((int)($attempt['id']??0)<1)throw new DomainException('진행 기록을 시작한 뒤 참여를 연결하세요.',409);return self::scope($a)+['student'=>(int)$attempt['user_id'],'attempt'=>(string)$attempt['id']];}
    private static function call(string $method,array $a,array $args): array
    {$g=self::gateway();if(!$g){if(!empty($a['participation_required']))throw new DomainException('평가 참여 연결을 확인하세요.',503);return ['managed'=>false,'participation'=>null];}return $g->$method(...$args);}
    public static function pin(array $a,int $actor): void
    {if(empty($a['participation_required']))return;$p=self::call('policy',$a,[$actor,self::scope($a,true)]);$rule=$p['policy'];$controlled=$rule['monitoring']||$rule['access']!=='unrestricted'||!$rule['aiHelp']||$rule['fullscreen']==='required';if($controlled&&empty($rule['restrictionExpiresAt'])&&!(false))throw new DomainException('배포 전에 참여 규칙 적용 기한을 저장하세요.',409);self::call('freezePolicy',$a,[$actor,self::scope($a),(int)($p['revision']??0),'primm-publish:'.$a['id'].':'.$a['revision']]);}
    public static function prepare(array $a,int $actor,string $request,array $options=[]): array
    {if(empty($a['participation_required']))return ['managed'=>false,'participation'=>null];return self::call('prepare',$a,[$actor,self::scope($a),'primm-start:'.hash('sha256',$request),$options]);}
    public static function bind(array $a,array $attempt,array $prepared): array
    {if(empty($prepared['managed']))return $prepared;return self::call('begin',$a,[(int)$attempt['user_id'],self::context($a,$attempt),(string)$prepared['reservationId'],'primm-bind:'.$attempt['id']]);}
    public static function resume(array $a,array $attempt): array
    {if(empty($a['participation_required'])||(int)($attempt['id']??0)<1)return ['managed'=>false,'participation'=>null];return self::call('resume',$a,[(int)$attempt['user_id'],self::context($a,$attempt)]);}
    public static function end(array $a,array $attempt): void
    {if(!empty($a['participation_required'])&&(int)($attempt['id']??0)>0)self::call('end',$a,[(int)$attempt['user_id'],self::context($a,$attempt),'primm-complete:'.$attempt['id']]);}

    public static function authorize(int $actor,array $ctx,string $op,array $payload=[]): array
    {
        if($actor<1||$actor!==get_current_user_id()||($ctx['source']??null)!==self::SOURCE)throw new DomainException('PRIMM 참여 문맥이 다릅니다.',403);
        $id=self::id($ctx['assignment']??null);$a=Plugin::repository()->findActivity($id);
        $draftPolicy=($ctx['deployment']??null)==='draft'&&(str_starts_with($op,'policy.')||$op==='resource.authorize');
        if(!$a||(!$draftPolicy&&($ctx['deployment']??null)!==self::scope($a)['deployment']))throw new DomainException('이 PRIMM 배포를 찾을 수 없습니다.',403);
        $access=new PlatformGateway(Plugin::runtime(...));$teacher=in_array($op,['policy.read','policy.save','policy.freeze','monitor','release','extend','ack'],true)||($op==='resource.authorize'&&!isset($ctx['student']));
        try{if($teacher){$access->assertRole('teach');if($a['context_type']==='design'){if((int)$a['creator_user_id']!==$actor)throw new DomainException('본인의 활동 설계만 설정할 수 있습니다.',403);}else $access->authorize($a['context_type'],$a['context_id'],$op==='monitor'?'report':'assign');}
        else{$access->assertRole('learn');$access->authorize($a['context_type'],$a['context_id'],'participate',$actor);if(($ctx['student']??$actor)!==$actor)throw new DomainException('다른 학생의 참여입니다.',403);if(!in_array($a['status'],['active','withdrawn'],true))throw new DomainException('현재 공개된 PRIMM 활동이 아닙니다.',409);}
        }catch(DomainException $e){if($op!=='policy.read'||$draftPolicy||!in_array($e->getCode(),[0,403],true))throw $e;$access->assertRole('learn');$access->authorize($a['context_type'],$a['context_id'],'participate',$actor);if(!in_array($a['status'],['active','withdrawn'],true))throw $e;$teacher=false;}
        $out=['authorized'=>true,'teacher'=>$teacher,'scope'=>self::scope($a,$draftPolicy),'revision'=>(string)($a['revision']??1),'policyRequired'=>!empty($a['participation_required']),
            'title'=>$a['title'],'returnUrl'=>'/oj-addons/oj-primm/learn?activity='.$id,'requiredResources'=>self::required($a)];
        if(self::scope($a)['deployment']!=='draft')$out['policyScope']=self::scope($a,true);
        if($op==='resource.authorize'){
            $problem=self::required($a)[1]??null;
            if($problem!==null&&($payload['resource']??null)===$problem){
                $raw=$a['context_id'];$prefix=$a['context_type'].':';if(str_starts_with($raw,$prefix))$raw=substr($raw,strlen($prefix));
                if(!preg_match('/^[1-9][0-9]{0,17}$/D',$raw)||filter_var($raw,FILTER_VALIDATE_INT)===false)throw new DomainException('원래 제출 배포 범위를 확인하세요.',403);
                $out['submissionContext']=[$a['context_type']==='group'?'groupId':'classId'=>(int)$raw];
            }
        }
        if(!$teacher){$attempt=Plugin::repository()->findAttempt($id,$actor);if(isset($ctx['attempt'])&&(!$attempt||(string)$attempt['id']!==$ctx['attempt']))throw new DomainException('현재 본인의 진행 기록이 아닙니다.',403);
            if($a['status']==='withdrawn'&&(!$attempt||in_array($op,['prepare','begin'],true)))throw new DomainException('회수된 활동은 기존 본인 기록만 읽을 수 있습니다.',409);
            $out['native']=['student'=>$actor,'attempt'=>$attempt?(string)$attempt['id']:null,'state'=>!$attempt?'not_started':(($attempt['status']??'')==='process_complete'?'finished':'active')];
            $reservation=$attempt?Plugin::repository()->participationReservation($id,$actor,(int)$attempt['id']):null;if($reservation!==null)$out['native']['reservationId']=$reservation;
            if($op==='begin'&&($reservation===null||($payload['reservation']['id']??null)!==$reservation))throw new DomainException('이 PRIMM 진행 기록의 실제 시작 예약이 다릅니다.',403);}
        if($teacher&&isset($ctx['student'])){
            $student=self::studentAccess(Plugin::runtime()->contexts(),$actor,$a['context_type'],$a['context_id'],$ctx['student']);if(!isset($ctx['attempt'])&&in_array($op,['release','ack'],true)){$out['native']=['student'=>$student,'attempt'=>null,'state'=>'not_started'];return $out;}$attempt=Plugin::repository()->findAttempt($id,$student);
            if(!$attempt||(string)$attempt['id']!==($ctx['attempt']??null))throw new DomainException('실제 학생 진행 기록이 아닙니다.',403);
            $state=$attempt['status']==='process_complete'?'finished':'active';if($op==='extend'&&$state!=='active')throw new DomainException('진행 중인 동일 회차만 연장할 수 있습니다.',409);$out['native']=['student'=>$student,'attempt'=>(string)$attempt['id'],'state'=>$state];
        }
        if($op==='monitor'){
            $page=self::rosterPage(Plugin::runtime()->contexts(),$actor,$a['context_type'],$a['context_id'],$payload['query']??[]);
            foreach($page['students']as&$student){$attempt=Plugin::repository()->findAttempt($id,$student['student']);if($attempt)$student+=['attempt'=>(string)$attempt['id'],'nativeState'=>$attempt['status']==='process_complete'?'finished':'active'];}unset($student);$out+=$page;
        }
        if($op==='request'){$r=$payload['request']??[];$path=(string)($r['path']??'');$method=strtoupper((string)($r['method']??''));
            $out['requestAllowed']=($method==='GET'&&$path==='/oj-addons/oj-primm/learn'&&(string)($r['query']['activity']??'')===(string)$id)
                ||(in_array($method,['GET','POST'],true)&&preg_match('~^/oj-primm/v1/activities/'.$id.'(?:/(start|progress|submission-watch|submission-launch|submission-check|support|support/assemble|practice))?$~D',$path)===1);}
        return $out;
    }
    private static function required(array $a): array
    {
        $items=[['source'=>self::SOURCE,'kind'=>'activity','id'=>(string)$a['id'],'revision'=>(string)($a['revision']??1),'operations'=>['view','execute']]];
        // The original platform problem/submission source still decides its own ACL. These refs name the native Make dependency.
        if((int)($a['target_problem_id']??0)>0)$items[]=['source'=>'oj-platform','kind'=>'problem','id'=>(string)$a['target_problem_id'],'revision'=>(string)$a['target_hash'],'operations'=>['view','submit','result']];
        return $items;
    }
    public static function resources(int $actor,array $r,string $op,array $payload=[]): array
    {
        $scope=$payload['scope']??[];if($op==='choices'){$query=$payload['query']??[];$candidate=$query['id']??$query['q']??null;if(is_int($candidate))$candidate=(string)$candidate;if(!is_string($candidate)||!preg_match('/^[1-9][0-9]{0,17}$/D',$candidate))$candidate=($scope['source']??null)===self::SOURCE&&($scope['deployment']??null)!=='draft'?($scope['assignment']??null):null;if(!is_string($candidate))return ['authorized'=>true,'items'=>[],'nextCursor'=>''];$r['id']=$candidate;}$id=self::id($r['id']??null);$a=Plugin::repository()->findActivity($id);if(!$a)throw new DomainException('활동을 찾을 수 없습니다.',403);
        if($op==='choices'&&$a['status']!=='active')return ['authorized'=>true,'items'=>[],'nextCursor'=>''];$ctx=self::scope($a);try{self::authorize($actor,$ctx,'policy.read');}catch(DomainException){self::authorize($actor,$ctx,'resume');}
        $ref=self::required($a)[0];$item=$ref+['title'=>$a['title'],'url'=>'/oj-addons/oj-primm/learn?activity='.$id];
        if($op==='choices')return ['authorized'=>true,'items'=>[$item],'nextCursor'=>''];
        if(($r['source']??null)!==self::SOURCE||($r['kind']??null)!=='activity'||($r['revision']??null)!==$ref['revision'])throw new DomainException('PRIMM 자료 판이 변경되었습니다.',409);
        $out=['authorized'=>true,'resource'=>$ref,'title'=>$item['title'],'url'=>$item['url']];
        if($op==='request'){$req=$payload['request']??[];$out['operation']=strtoupper((string)($req['method']??''))==='GET'?'view':'execute';$out['requestAllowed']=self::authorize($actor,$ctx,'request',['request'=>$req])['requestAllowed'];}
        return $out;
    }

    /** One SDK page, with both roster/context revisions bound into the opaque native cursor. */
    private static function rosterPage(object $gateway,int $actor,string $type,string $id,array $query): array
    {
        if(!$gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterGatewayV1)throw new \DomainException('공식 학생 명단 연결이 필요합니다.',503);
        $raw=$query['nativeCursor']??'';if(!is_string($raw)||strlen($raw)>1600)throw new \DomainException('학생 명단 커서를 확인하세요.',400);
        $saved=$raw===''?null:json_decode(base64_decode($raw,true)?:'null',true);
        if($raw!==''&&(!is_array($saved)||array_keys($saved)!==['cursor','context','roster']||!is_string($saved['cursor'])||!is_string($saved['context'])||!is_string($saved['roster'])))throw new \DomainException('학생 명단 커서를 확인하세요.',400);
        $decision=$gateway->authorize(new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1($actor,$type,$id,'report'));
        $snapshot=$decision->snapshot();if(!$decision->isAllowed()||!$snapshot||$snapshot->type()!==$type||$snapshot->id()!==$id||$snapshot->lifecycleState()!=='active')throw new \DomainException('현재 명단 조회 권한을 확인하세요.',403);
        if($saved&&$saved['context']!==$snapshot->revision())throw new \DomainException('그룹이 변경되었습니다. 처음부터 다시 확인하세요.',409);
        $page=$gateway->listAssignmentLearners(new \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterQueryV1($actor,$type,$id,$snapshot->revision(),$saved['roster']??null,$saved['cursor']??'',50));
        if(!$page->isSuccessful()||count($page->items())>50||$page->rosterRevision()===null)throw new \DomainException('학생 명단을 다시 확인하세요.',409);
        $students=[];foreach($page->items()as$item)$students[]=['student'=>$item->learnerUserId(),'name'=>$item->displayName()];
        $next=$page->nextCursor();return ['students'=>$students,'nextCursor'=>$next===''?'':base64_encode(json_encode(['cursor'=>$next,'context'=>$snapshot->revision(),'roster'=>$page->rosterRevision()],JSON_THROW_ON_ERROR))];
    }
    private static function studentAccess(object $gateway,int $actor,string $type,string $id,mixed $student): int
    {
        if(!is_int($student)||$student<1)throw new \DomainException('대상 학생을 확인하세요.',403);
        $decision=$gateway->authorize(new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1($actor,$type,$id,'report',$student));$snapshot=$decision->snapshot();
        if(!$decision->isAllowed()||!$snapshot||$snapshot->type()!==$type||$snapshot->id()!==$id||$snapshot->lifecycleState()!=='active')throw new \DomainException('현재 담당 학생의 회차만 관리할 수 있습니다.',403);return $student;
    }

    private static function id(mixed $id): int
    {if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,17}$/D',$id)||filter_var($id,FILTER_VALIDATE_INT)===false)throw new DomainException('활동 식별자를 확인하세요.',400);return (int)$id;}
}
