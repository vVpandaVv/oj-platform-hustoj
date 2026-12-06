<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use DomainException;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Support\{PlatformAccess,OperationError};

/** An indexed native participation record owns each timeless editor generation. */
final class Participation
{
    public const SOURCE='oj-physical-computing';
    public static function gateway(): ?object {return class_exists(Plugin::class,false)?Plugin::participation():null;}
    public static function scope(array $row,bool $draft=false): array
    {return ['source'=>self::SOURCE,'assignment'=>(string)($row['kind']==='sheet'?$row['id']:$row['parent_id']),'deployment'=>$draft||$row['kind']==='sheet'?'draft':(string)$row['id']];}
    public static function context(array $row,array $native): array {return self::scope($row)+['student'=>(int)$native['owner_id'],'attempt'=>$native['token']];}
    public static function required(array $row): bool {return ($row['data']['participationRequired']??false)===true;}
    private static function call(string $method,array $row,array $args): array
    {
        $g=self::gateway();if(!$g){if(self::required($row))throw new OperationError('participation_unavailable',503,'평가 참여 연결을 확인하세요.');return ['managed'=>false,'participation'=>null];}
        try{return $g->$method(...$args);}catch(DomainException $e){throw new OperationError('participation_rejected',in_array($e->getCode(),[400,403,409,423,503],true)?$e->getCode():503,$e->getMessage());}
    }
    public static function pin(array $row,int $actor): void
    {if(!self::required($row))return;$p=self::call('policy',$row,[$actor,self::scope($row,true)]);$rule=$p['policy'];$controlled=$rule['monitoring']||$rule['access']!=='unrestricted'||!$rule['aiHelp']||$rule['fullscreen']==='required';if($controlled&&empty($rule['restrictionExpiresAt'])&&!(false))throw new OperationError('participation_expiry_required',409,'배포 전에 참여 규칙 적용 기한을 저장하세요.');self::call('freezePolicy',$row,[$actor,self::scope($row),(int)($p['revision']??0),'pc-publish:'.$row['id'].':'.$row['revision']]);}
    public static function start(array $row,int $actor,array $options=[]): array
    {
        if(!self::required($row))return ['managed'=>false,'participation'=>null];
        $store=Module::store();$old=$store->participation((int)$row['id'],$actor);
        if($old&&$old['state']==='active')return self::call('resume',$row,[$actor,self::context($row,$old)]);
        $prepared=self::call('prepare',$row,[$actor,self::scope($row),'pc-start:'.$row['id'].':'.($old['id']??0),$options]);
        if(empty($prepared['managed']))throw new OperationError('participation_not_pinned',503,'새 평가의 참여 정책이 고정되지 않았습니다.');
        $native=$store->transaction(function()use($store,$row,$actor,$prepared){
            $store->lock($row);$current=$store->participation((int)$row['id'],$actor);
            if($current&&$current['state']==='active')return $current;
            return $store->insert('participation',['owner_id'=>$actor,'teacher_id'=>$row['teacher_id'],'parent_id'=>$row['id'],'class_id'=>$row['class_id'],'group_id'=>$row['group_id'],'title'=>$row['title'],'board'=>$row['board'],'state'=>'active','token'=>(string)$prepared['reservationId']],[]);
        });
        return self::call('begin',$row,[$actor,self::context($row,$native),(string)$prepared['reservationId'],'pc-bind:'.$native['token']]);
    }
    public static function requireStarted(array $row,int $actor): void
    {
        if(!self::required($row))return;$native=Module::store()->participation((int)$row['id'],$actor);
        if(!$native||$native['state']!=='active')throw new OperationError('participation_not_started',409,'과제 작성을 눌러 평가를 시작하거나 이어가세요.');
        self::call('resume',$row,[$actor,self::context($row,$native)]);
    }
    /** Called in the native receipt transaction. Only metadata is changed. */
    public static function finishNative(Store $store,array $row,int $actor): ?array
    {if(!self::required($row))return null;$native=$store->participation((int)$row['id'],$actor);return $native&&$native['state']==='active'?$store->update($native,'finished',[]):$native;}
    public static function finish(array $row,int $actor): void
    {if(!self::required($row))return;$native=Module::store()->participation((int)$row['id'],$actor);if($native)self::call('end',$row,[$actor,self::context($row,$native),'pc-receipt:'.$native['token']]);}

    public static function authorize(int $actor,array $ctx,string $op,array $payload=[]): array
    {
        try{return self::authorizeNative($actor,$ctx,$op,$payload);}
        catch(OperationError $e){throw new DomainException($e->getMessage(),$e->httpStatus,$e);}
    }
    private static function authorizeNative(int $actor,array $ctx,string $op,array $payload=[]): array
    {
        if($actor<1||$actor!==get_current_user_id()||($ctx['source']??null)!==self::SOURCE)throw new DomainException('피지컬 평가 참여 문맥이 다릅니다.',403);
        $assignment=self::id($ctx['assignment']??null);$draft=($ctx['deployment']??null)==='draft';$id=$draft?$assignment:self::id($ctx['deployment']??null);
        $service=Module::service();$teacher=in_array($op,['policy.read','policy.save','policy.freeze','monitor','release','extend','ack'],true)||($op==='resource.authorize'&&!isset($ctx['student']));
        try{if($teacher)$row=$service->owned($id,$draft?'sheet':'deployment');
        else{$service->deployment($id);$row=Module::store()->get($id,'deployment');if(($ctx['student']??$actor)!==$actor)throw new DomainException('다른 학생의 평가 참여입니다.',403);}
        }catch(DomainException $e){$status=$e instanceof OperationError?$e->httpStatus:$e->getCode();if($op!=='policy.read'||$draft||$status!==403)throw $e;$service->deployment($id);$row=Module::store()->get($id,'deployment');$teacher=false;}
        if((int)($row['kind']==='sheet'?$row['id']:$row['parent_id'])!==$assignment)throw new DomainException('평가지와 배포본이 다릅니다.',403);
        $out=['authorized'=>true,'teacher'=>$teacher,'scope'=>self::scope($row,$draft),'revision'=>(string)$row['revision'],'policyRequired'=>self::required($row),'title'=>$row['title'],
            'returnUrl'=>'/oj-addons/oj-physical-computing/assessments?deployment='.$id,
            'requiredResources'=>[['source'=>self::SOURCE,'kind'=>'deployment','id'=>(string)$id,'revision'=>(string)$row['revision'],'operations'=>['view','execute','import','export']]]];
        if($row['board']==='microbit')$out['toolFrames']=[['resource'=>$out['requiredResources'][0],'origin'=>'https://makecode.microbit.org','label'=>'MakeCode 편집기']];
        if(!$draft)$out['policyScope']=self::scope($row,true);
        if(!$teacher){
            $attempt=$ctx['attempt']??null;$native=Module::store()->participation($id,$actor,is_string($attempt)?$attempt:null);
            if($attempt!==null&&(!is_string($attempt)||!$native||$native['token']!==$attempt))throw new DomainException('실제 편집 세대를 확인하세요.',403);
            $state=$native['state']??'not_started';if($op==='prepare'&&$state==='finished')$state='not_started';
            $out['native']=['student'=>$actor,'attempt'=>$state==='not_started'?null:$native['token'],'state'=>$state]+(is_string($native['token']??null)?['reservationId'=>$native['token']]:[]);
            if(in_array($op,['prepare','begin','resume'],true)&&$row['state']!=='open'&&$state!=='finished')throw new DomainException('마감된 평가입니다.',409);
            if($op==='begin'){$r=$payload['reservation']??[];if(($r['id']??null)!==($native['token']??null)||($r['actor']??null)!==$actor||($r['scope']??null)!==$out['scope'])throw new DomainException('서버 시작 예약과 실제 편집 기록이 다릅니다.',403);}
        }
        $type=$row['group_id']>0?'group':'class';$contextId=$type.':'.($row['group_id']>0?$row['group_id']:$row['class_id']);
        if($teacher&&isset($ctx['student'])){
            $student=self::studentAccess(Plugin::runtime()->contexts(),$actor,$type,$contextId,$ctx['student']);if(!isset($ctx['attempt'])&&in_array($op,['release','ack'],true)){$out['native']=['student'=>$student,'attempt'=>null,'state'=>'not_started'];return $out;}$attempt=$ctx['attempt']??null;
            $native=is_string($attempt)?Module::store()->participation($id,$student,$attempt):null;if(!$native)throw new DomainException('실제 학생 편집 이력이 아닙니다.',403);
            $current=Module::store()->participation($id,$student);if($op==='extend'&&($native['state']!=='active'||$native['token']!==($current['token']??null)))throw new DomainException('현재 진행 중인 편집 세대만 연장할 수 있습니다.',409);
            $out['native']=['student'=>$student,'attempt'=>$native['token'],'state'=>$native['state']];
        }
        if($op==='monitor'){
            $page=self::rosterPage(Plugin::runtime()->contexts(),$actor,$type,$contextId,$payload['query']??[]);
            foreach($page['students']as&$student){$native=Module::store()->participation($id,$student['student']);if($native)$student+=['attempt'=>$native['token'],'nativeState'=>$native['state']];}unset($student);$out+=$page;
        }
        if($op==='request'){$r=$payload['request']??[];$path=(string)($r['path']??'');$method=strtoupper((string)($r['method']??''));$out['requestAllowed']=in_array($method,['GET','POST'],true)&&preg_match('~^/oj-physical-computing/v1/assessments/deployments/'.$id.'(?:/(start|compile|submit|submissions|workflow))?$~D',$path)===1;}
        return $out;
    }
    public static function resources(int $actor,array $r,string $op,array $payload=[]): array
    {
        if($op==='choices'){$query=$payload['query']??[];$candidate=$query['id']??$query['q']??null;if(is_int($candidate))$candidate=(string)$candidate;if(!is_string($candidate)||!preg_match('/^[1-9][0-9]{0,17}$/D',$candidate))$candidate=($payload['scope']['source']??null)===self::SOURCE?($payload['scope']['deployment']??null):null;if(!is_string($candidate)||$candidate==='draft')return ['authorized'=>true,'items'=>[],'nextCursor'=>''];$r['id']=$candidate;}
        $id=self::id($r['id']??null);$row=Module::store()->get($id,'deployment');$ctx=self::scope($row);
        try{self::authorize($actor,$ctx,'policy.read');}catch(DomainException|OperationError){self::authorize($actor,$ctx,'resume');}
        $ref=['source'=>self::SOURCE,'kind'=>'deployment','id'=>(string)$id,'revision'=>(string)$row['revision'],'operations'=>['view','execute','import','export']];$item=$ref+['title'=>$row['title'],'url'=>'/oj-addons/oj-physical-computing/assessments?deployment='.$id];
        if($op==='choices')return ['authorized'=>true,'items'=>[$item],'nextCursor'=>''];
        if(($r['source']??null)!==self::SOURCE||($r['kind']??null)!=='deployment'||($r['revision']??null)!==$ref['revision'])throw new DomainException('허용한 과제 자료 판이 다릅니다.',409);
        $out=['authorized'=>true,'resource'=>$ref,'title'=>$item['title'],'url'=>$item['url']];if($op==='request'){$request=$payload['request']??[];$out['operation']=strtoupper((string)($request['method']??''))==='GET'?'view':'execute';$out['requestAllowed']=self::authorize($actor,$ctx,'request',['request'=>$request])['requestAllowed'];}return $out;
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
    {if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,17}$/D',$id)||filter_var($id,FILTER_VALIDATE_INT)===false)throw new DomainException('피지컬 평가 식별자를 확인하세요.',400);return (int)$id;}
}
