<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);
namespace OjCodeLab\Addon;

use DomainException;
use OjCodeLab\Projects\{Project_Access,Project_Repository,Work_Repository,Project_Schema};
use OjCodeLab\Support\Capabilities;

/** Native working generation is stored separately from notebook answers and revisions. */
final class Participation
{
    public const SOURCE='oj-code-lab';
    public static function gateway(): ?object {return Runtime_Bridge::participation();}
    private static function checked(mixed $value): mixed
    {if(is_wp_error($value))throw new DomainException($value->get_error_message(),(int)($value->get_error_data()['status']??503));return $value;}
    private static function source(array $p): array
    {$source=!empty($p['sourceId'])?self::checked(Project_Repository::find_by_id($p['sourceId'])):$p;return is_array($source)?$source:$p;}
    public static function scope(array $p,bool $draft=false): array
    {$source=self::source($p);$teacher=$p['kind']==='template'?(int)get_current_user_id():(int)$p['ownerUserId'];return ['source'=>self::SOURCE,'assignment'=>$source['id'].':'.$teacher,'deployment'=>$draft||$p['kind']==='template'?'draft':$p['id']];}
    public static function context(array $p,int $student,string $generation): array {return self::scope($p)+['student'=>$student,'attempt'=>$generation];}
    public static function required(array $p): bool {return ($p['settings']['participationRequired']??false)===true;}
    private static function call(string $method,array $p,array $args): array
    {$g=self::gateway();if(!$g){if(self::required($p))throw new DomainException('평가 참여 연결을 확인하세요.',503);return ['managed'=>false,'participation'=>null];}return $g->$method(...$args);}
    public static function pin(array $p,int $actor): void
    {if(!self::required($p))return;$policy=self::call('policy',$p,[$actor,self::scope($p,true)]);$rule=$policy['policy'];$controlled=$rule['monitoring']||$rule['access']!=='unrestricted'||!$rule['aiHelp']||$rule['fullscreen']==='required';if($controlled&&empty($rule['restrictionExpiresAt'])&&!(!empty($p['settings']['dueAt'])))throw new DomainException('배포 전에 참여 규칙 적용 기한을 저장하세요.',409);self::call('freezePolicy',$p,[$actor,self::scope($p),(int)($policy['revision']??0),'ocl-publish:'.$p['id'].':'.$p['revision']]);}
    public static function prepare(array $p,int $actor,string $request,array $options=[]): array
    {return self::call('prepare',$p,[$actor,self::scope($p),'ocl-start:'.hash('sha256',$request),$options]);}
    public static function bind(array $p,int $actor,string $generation,array $prepared): array
    {if(empty($prepared['managed']))return $prepared;return self::call('begin',$p,[$actor,self::context($p,$actor,$generation),(string)$prepared['reservationId'],'ocl-bind:'.$generation]);}
    public static function requireStarted(array $p,int $actor): array
    {
        if(!self::required($p))return ['managed'=>false,'participation'=>null];
        $work=self::checked(Work_Repository::find($p['internalId'],$actor));$native=$work['participation']??null;
        if(!$native||$native['state']!=='active'||!is_string($native['generation']))throw new DomainException('평가 시작·이어하기를 선택한 뒤 저장하세요.',409);
        return self::call('resume',$p,[$actor,self::context($p,$actor,$native['generation'])]);
    }
    public static function finish(array $p,int $actor): void
    {if(!self::required($p))return;$work=self::checked(Work_Repository::find($p['internalId'],$actor));$generation=$work['participation']['generation']??null;if(is_string($generation)&&$generation!=='')self::call('end',$p,[$actor,self::context($p,$actor,$generation),'ocl-submit:'.$generation]);}
    public static function error(\Throwable $e): \WP_Error
    {return new \WP_Error('oj_code_lab_participation',$e instanceof DomainException?$e->getMessage():'평가 참여 연결을 확인하세요. 기존 내용은 보존됩니다.',['status'=>in_array($e->getCode(),[400,403,409,423,503],true)?$e->getCode():503]);}

    public static function authorize(int $actor,array $ctx,string $op,array $payload=[]): array
    {
        if($actor<1||$actor!==get_current_user_id()||($ctx['source']??null)!==self::SOURCE)throw new DomainException('프로젝트 참여 문맥이 다릅니다.',403);
        $assignment=$ctx['assignment']??null;if(!is_string($assignment)||!preg_match('/^([0-9a-f-]{36}):([1-9][0-9]{0,17})$/D',$assignment,$parts)||filter_var($parts[2],FILTER_VALIDATE_INT)===false)throw new DomainException('교사별 프로젝트 정책 범위를 확인하세요.',400);
        $sourceId=self::uuid($parts[1]);$policyTeacher=(int)$parts[2];$deployment=$ctx['deployment']??null;$draft=$deployment==='draft';
        $p=self::checked(Project_Repository::find($draft?$sourceId:self::uuid($deployment)));
        if(!$p||self::scope($p,$draft)['assignment']!==$assignment||(!$draft&&$p['kind']!=='assignment'))throw new DomainException('이 배포를 찾을 수 없습니다.',403);
        $teacher=in_array($op,['policy.read','policy.save','policy.freeze','monitor','release','extend','ack'],true)||($op==='resource.authorize'&&!isset($ctx['student']));
        try{if($teacher){if($draft){if($policyTeacher!==$actor||!Capabilities::can_manage_projects()||!Project_Access::can_view_template($p,$actor))throw new DomainException('본인에게 허용된 템플릿의 배포 규칙만 설정할 수 있습니다.',403);}else self::checked(Project_Access::authorize($p,$actor,$op==='monitor'?Project_Access::REPORT:Project_Access::ASSIGN));}
        else{if(!Capabilities::can_use()||$draft||($ctx['student']??$actor)!==$actor)throw new DomainException('본인의 평가에만 참여할 수 있습니다.',403);self::checked(Project_Access::authorize($p,$actor,Project_Access::PARTICIPATE));if($op!=='end'&&$p['status']!=='published')throw new DomainException('현재 배포 중인 프로젝트가 아닙니다.',409);}
        }catch(DomainException $e){if($op!=='policy.read'||$draft||$e->getCode()!==403)throw $e;if(!Capabilities::can_use())throw $e;self::checked(Project_Access::authorize($p,$actor,Project_Access::PARTICIPATE));$teacher=false;}
        $scope=self::scope($p,$draft);$out=['authorized'=>true,'teacher'=>$teacher,'scope'=>$scope,'revision'=>(string)$p['revision'],'policyRequired'=>self::required($p),
            'title'=>$p['title'],'returnUrl'=>'/oj-addons/oj-code-lab/project?id='.$p['id'],'restrictionExpiresAt'=>empty($p['settings']['dueAt'])?null:(new \DateTimeImmutable($p['settings']['dueAt'],function_exists('wp_timezone')?wp_timezone():new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'requiredResources'=>[['source'=>self::SOURCE,'kind'=>'project','id'=>$p['id'],'revision'=>(string)$p['revision'],'operations'=>['view','execute','import','export']]]];
        if(!$draft)$out['policyScope']=self::scope($p,true);
        if(!$teacher){$run=self::checked(Work_Repository::participation($p['internalId'],$actor));
            if(isset($ctx['attempt'])&&(!$run||$run['generation']!==$ctx['attempt'])){
                if(!is_string($ctx['attempt'])||!in_array($op,['end','resume'],true)||!self::checked(\OjCodeLab\Projects\Submission_Repository::participation_finished($p['internalId'],$actor,$ctx['attempt'])))throw new DomainException('현재 편집 세대가 다릅니다.',403);
                $run=['generation'=>$ctx['attempt'],'state'=>'finished'];
            }
            $state=$run['state']??'not_started';if($op==='prepare'&&$state==='finished')$state='not_started';
            $out['native']=['student'=>$actor,'attempt'=>$state==='not_started'?null:$run['generation'],'state'=>$state]+(is_string($run['generation']??null)?['reservationId'=>$run['generation']]:[]);
            if($op==='begin'){$r=$payload['reservation']??null;if(!is_array($r)||($r['id']??null)!==($run['generation']??null)||($r['actor']??null)!==$actor||($r['scope']??null)!==$scope)throw new DomainException('서버 시작 예약과 실제 편집 세대가 다릅니다.',403);}
        }
        if($teacher&&isset($ctx['student'])){
            $student=self::studentAccess(Runtime_Bridge::contexts(),$actor,$p['context']['type'],$p['context']['id'],$ctx['student']);
            if(!isset($ctx['attempt'])&&in_array($op,['release','ack'],true)){$out['native']=['student'=>$student,'attempt'=>null,'state'=>'not_started'];return $out;}
            $run=self::checked(Work_Repository::participation($p['internalId'],$student));$attempt=$ctx['attempt']??null;
            if(!is_string($attempt))throw new DomainException('실제 편집 세대를 확인하세요.',403);
            $current=$run&&$run['generation']===$attempt;$finished=self::checked(\OjCodeLab\Projects\Submission_Repository::participation_finished($p['internalId'],$student,$attempt));
            if(!$current&&!$finished)throw new DomainException('이 학생의 실제 편집 이력이 아닙니다.',403);
            $state=$current?$run['state']:'finished';if($op==='extend'&&$state!=='active')throw new DomainException('현재 진행 중인 편집 세대만 연장할 수 있습니다.',409);
            $out['native']=['student'=>$student,'attempt'=>$attempt,'state'=>$state];
        }
        if($op==='monitor'){
            $page=self::rosterPage(Runtime_Bridge::contexts(),$actor,$p['context']['type'],$p['context']['id'],$payload['query']??[]);
            foreach($page['students']as&$student){$run=self::checked(Work_Repository::participation($p['internalId'],$student['student']));if(is_string($run['generation']??null))$student+=['attempt'=>$run['generation'],'nativeState'=>$run['state']];}unset($student);$out+=$page;
        }
        if($op==='request'){$r=$payload['request']??[];$path=(string)($r['path']??'');$method=strtoupper((string)($r['method']??''));$out['requestAllowed']=($method==='GET'&&$path==='/oj-addons/oj-code-lab/project'&&($r['query']['id']??null)===$p['id'])
            ||(in_array($method,['GET','POST','PUT'],true)&&preg_match('~^/oj-code-lab/v1/my-projects/'.preg_quote($p['id'],'~').'(?:/(start|submissions|workflow))?$~D',$path)===1);}
        return $out;
    }
    public static function resources(int $actor,array $r,string $op,array $payload=[]): array
    {
        if($op==='choices'){$query=$payload['query']??[];$candidate=$query['id']??$query['q']??null;if(!is_string($candidate)||!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D',$candidate))$candidate=($payload['scope']['source']??null)===self::SOURCE?($payload['scope']['deployment']??null):null;if(!is_string($candidate)||$candidate==='draft')return ['authorized'=>true,'items'=>[],'nextCursor'=>''];$r['id']=$candidate;}
        $id=self::uuid($r['id']??null);$p=self::checked(Project_Repository::find($id));if(!$p||$p['kind']!=='assignment'||$p['status']!=='published'){if($op==='choices')return ['authorized'=>true,'items'=>[],'nextCursor'=>''];throw new DomainException('게시된 프로젝트 배포만 자료로 열 수 있습니다.',403);}
        $ctx=self::scope($p);try{self::authorize($actor,$ctx,'policy.read');}catch(DomainException){self::authorize($actor,$ctx,'resume');}
        $ref=['source'=>self::SOURCE,'kind'=>'project','id'=>$id,'revision'=>(string)$p['revision'],'operations'=>['view','execute','import','export']];$item=$ref+['title'=>$p['title'],'url'=>'/oj-addons/oj-code-lab/project?id='.$id];
        if($op==='choices')return ['authorized'=>true,'items'=>[$item],'nextCursor'=>''];
        if(($r['source']??null)!==self::SOURCE||($r['kind']??null)!=='project'||($r['revision']??null)!==$ref['revision'])throw new DomainException('프로젝트 자료 판이 다릅니다.',409);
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

    private static function uuid(mixed $id): string
    {if(!is_string($id)||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',$id))throw new DomainException('프로젝트 식별자를 확인하세요.',400);return $id;}
}
