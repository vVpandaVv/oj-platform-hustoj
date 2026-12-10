<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Contract\ParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy,Observations,AllowedTools,AiSupportRequests};
use DomainException;

/** Account-bound policy control. It never writes a native answer, timer, grade or publication. */
final class ParticipationService
{
    private \Closure $clock;
    private ?\Closure $actorGuard;
    private ?\Closure $aiActorGuard;
    private ?\Closure $parentResourceAuthorizer=null;
    private array $lastRequest=[];
    private bool $aiSupportTransport=false;
    public function attachAiSupportTransport():void{$this->aiSupportTransport=true;}
    /** Trusted AI service call: actor is the original authenticated request/job owner, never model input. */
    public function studentAiPolicy(int $actor,?array $resource=null,array $navigation=[]):?string
    {
        if($actor<1){throw new DomainException('학습 도움의 원래 요청 계정을 확인하세요.',403);}$l=$this->store->actorLease($actor);if($l===null){return null;}$l=$this->expire($l);if(!in_array($l['status'],['prepared','active'],true)){return null;}
        if(!$l['policy']['aiHelp']){throw new DomainException('이 평가에서는 별도 AI 학습 도움을 사용할 수 없습니다.',403);}if($l['policy']['access']==='unrestricted'){return null;}
        if($resource!==null){
            $resource=Context::resource($resource);$allowed=null;$needed=($navigation['submission']??false)===true?'result':'view';foreach(array_merge($l['requiredResources'],$l['policy']['access']==='selected'?$l['policy']['resources']:[])as$r){if(array_intersect_key($r,array_flip(['source','kind','id','revision']))===array_intersect_key($resource,array_flip(['source','kind','id','revision']))&&in_array($needed,$r['operations'],true)){$allowed=$r;break;}}
            if($allowed===null){throw new DomainException('이 평가에 허용된 문제 문맥에서만 AI 도움을 사용할 수 있습니다.',403);}
            $binding=$l['resourceBindings'][Context::key($allowed)]??[];$class=$binding['classId']??($l['scope']['source']==='core-classes'?$l['scope']['assignment']:0);$contest=$binding['contestId']??($l['scope']['source']==='core-contests'?$l['scope']['assignment']:0);
            if(($navigation['classId']??0)!==$class||($navigation['contestId']??0)!==$contest||((($navigation['submission']??false)===true)&&($navigation['groupId']??0)!==($binding['groupId']??0))||(isset($navigation['student'])&&$navigation['student']!==$actor)){throw new DomainException('AI 도움의 학생·수업·대회·그룹 문맥이 현재 평가와 다릅니다.',403);}
        }return $l['id'];
    }
    public function attachParentResourceAuthorizer(callable $authorizer):void
    {if($this->parentResourceAuthorizer!==null){throw new \LogicException('Parent resource authorizer already attached.');}$this->parentResourceAuthorizer=\Closure::fromCallable($authorizer);}
    public function __construct(private readonly ParticipationRepository $store,private readonly SourceRegistry $sources,?callable $clock=null,?callable $actorGuard=null,?callable $aiActorGuard=null)
    {$this->clock=$clock===null?static fn():int=>time():\Closure::fromCallable($clock);$this->actorGuard=$actorGuard===null?null:\Closure::fromCallable($actorGuard);$this->aiActorGuard=$aiActorGuard===null?$this->actorGuard:\Closure::fromCallable($aiActorGuard);}
    private function now():int{return ($this->clock)();}
    private function actor(int $actor):void{if($actor<1){throw new DomainException('로그인이 필요합니다.',403);}if($this->actorGuard!==null){($this->actorGuard)($actor);}}
    private static function uuid():string{$s=bin2hex(random_bytes(16));return substr($s,0,8).'-'.substr($s,8,4).'-4'.substr($s,13,3).'-a'.substr($s,17,3).'-'.substr($s,20);}
    private static function unmanaged():array{return ['managed'=>false,'participation'=>null,'reservationId'=>null,'collectorOwner'=>'native'];}
    public function assertLeaseSource(string $id,string $source):void{if(($this->store->lease($id)['scope']['source']??null)!==$source){throw new DomainException('다른 제공자의 참여 작업입니다.',403);}}
    private function audit(int $actor,string $operation,array $data,string $request):void
    {$this->store->audit(['key'=>hash('sha256',$actor.':'.$operation.':'.$request),'actor'=>$actor,'operation'=>$operation,'at'=>$this->now()]+$data);}
    public function policy(int $actor,array $scope):array
    {
        $this->actor($actor);$scope=Context::scope($scope);$auth=$this->sources->load($actor,$scope,'policy.read');$key=Context::key($scope);$pin=$this->store->policy($key,true);$draft=$this->store->policy($key);
        if($draft===null&&isset($auth['policyScope'])&&$auth['teacher']){$parent=Context::scope($auth['policyScope']);$this->sources->load($actor,$parent,'policy.read');$draft=$this->store->policy(Context::key($parent));}
        $selected=$pin??$draft;
        return ['managed'=>$selected!==null,'scope'=>$scope,'revision'=>$draft['revision']??$pin['revision']??0,'policy'=>$selected['policy']??Policy::defaults(),'pinnedRevision'=>$pin['revision']??null];
    }
    public function savePolicy(int $actor,array $scope,array $policy,int $expectedRevision,string $requestId):array
    {
        $this->actor($actor);Context::requestId($requestId);$scope=Context::scope($scope);$this->sources->load($actor,$scope,'policy.save');$policy=Policy::normalize($policy);$key=Context::key($scope);$hash=Context::key([$scope,$policy,$expectedRevision]);
        $old=$this->store->policy($key);if(($old['requestId']??null)===$requestId){if($old['requestHash']!==$hash){throw new DomainException('같은 요청 ID의 내용이 다릅니다.',409);}return $this->policy($actor,$scope);}
        if($expectedRevision<0){throw new DomainException('저장 판을 확인하세요.',400);}
        foreach($policy['resources']as$r){$this->sources->resource($actor,$r,'resolve',$this->resourcePayload($actor,$scope,$r));}
        $this->store->savePolicy($key,$expectedRevision,['scope'=>$scope,'revision'=>$expectedRevision+1,'policy'=>$policy,'requestId'=>$requestId,'requestHash'=>$hash,'savedBy'=>$actor,'savedAt'=>$this->now()]);
        $this->audit($actor,'policy.save',['scope'=>$scope,'revision'=>$expectedRevision+1],$requestId);return $this->policy($actor,$scope);
    }
    public function freezePolicy(int $actor,array $scope,int $expectedRevision,string $requestId):array
    {
        $this->actor($actor);Context::requestId($requestId);$scope=Context::scope($scope);$auth=$this->sources->load($actor,$scope,'policy.freeze');$key=Context::key($scope);$pin=$this->store->policy($key,true);
        if($pin!==null){if($pin['revision']!==$expectedRevision&&($pin['freezeRequest']??null)!==$requestId){throw new DomainException('배포 규칙은 이미 다른 판으로 고정되어 있습니다.',409);}return $this->policy($actor,$scope);}
        $parent=isset($auth['policyScope'])?Context::scope($auth['policyScope']):$scope;
        $this->sources->load($actor,$parent,'policy.read');$parentKey=Context::key($parent);$draft=$this->store->policy($parentKey);
        if($draft===null&&$expectedRevision===0&&$auth['policyRequired']){$this->savePolicy($actor,$parent,Policy::defaults(),0,'default:'.$requestId);$draft=$this->store->policy($parentKey);}
        elseif($draft===null||$draft['revision']!==$expectedRevision){throw new DomainException('배포할 참여 규칙 판을 다시 확인하세요.',409);}
        $pin=['scope'=>$scope,'policyScope'=>$parent,'revision'=>$draft['revision'],'policy'=>$draft['policy'],'frozenBy'=>$actor,'frozenAt'=>$this->now(),'freezeRequest'=>$requestId];
        $this->store->pin($key,$pin);$this->audit($actor,'policy.freeze',['scope'=>$scope,'revision'=>$pin['revision']],$requestId);return $this->policy($actor,$scope);
    }
    private function expire(array $lease):array
    {
        if(in_array($lease['status'],['prepared','active'],true)&&$lease['expiresAt']!==null&&$this->now()>=$lease['expiresAt']){
            $next=$lease;$next['status']='expired';$next['endedAt']=$this->now();$next['endReason']='policy_expired';++$next['revision'];
            try{$lease=$this->store->updateLease($lease['id'],$lease['revision'],$next);$this->audit($lease['actor'],'lease.expired',['participationId'=>$lease['id'],'nativeUnchanged'=>true],$lease['id']);}catch(DomainException $e){if($e->getCode()!==409){throw $e;}$lease=$this->store->lease($lease['id'])??$lease;}
        }return $lease;
    }
    private function own(int $actor,string $id):array
    {$this->actor($actor);$lease=$this->store->lease($id);if($lease===null||$lease['actor']!==$actor){throw new DomainException('본인 참여를 확인하세요.',403);}return $this->expire($lease);}
    private function publicLease(array $l):array
    {
        return ['id'=>$l['id'],'status'=>$l['status'],'context'=>$l['context']??($l['scope']+['student'=>$l['actor']]),'scope'=>$l['scope'],'policyRevision'=>$l['policyRevision'],
            'policy'=>$l['policy'],'restrictionExpiresAt'=>$l['expiresAt']===null?null:Policy::stamp($l['expiresAt']),'requiredResources'=>$l['requiredResources'],
            'returnUrl'=>$l['returnUrl'],'title'=>$l['title'],'preparationRevision'=>$l['preparationRevision']??null,'toolFrames'=>$l['toolFrames']??[],'collectorOwner'=>'core','revision'=>$l['revision'],'serverCheckedAt'=>Policy::stamp($this->now())];
    }
    private function result(array $l):array{$managed=in_array($l['status'],['prepared','active'],true);return ['managed'=>$managed,'reservationId'=>$l['id'],'participation'=>$this->publicLease($l),'collectorOwner'=>$managed?'core':'native'];}
    public function prepare(int $actor,array $scope,string $requestId,array $options=[]):array
    {
        $this->actor($actor);Context::requestId($requestId);$scope=Context::scope($scope);$auth=$this->sources->load($actor,$scope+['student'=>$actor],'prepare',['options'=>array_intersect_key($options,array_flip(['fullscreenSupported','fullscreenReady']))]);
        if(!$auth['policyRequired']){return self::unmanaged();}
        if(isset($auth['native']['attempt'])&&($auth['native']['state']??null)==='active'){
            $existing=$this->store->contextLease(Context::key(Context::native($scope+['student'=>$actor,'attempt'=>$auth['native']['attempt']])));
            if($existing!==null){return $this->result($this->expire($existing));}
        }
        $pin=$this->store->policy(Context::key($scope),true);if($pin===null){throw new DomainException('배포 참여 규칙을 고정하지 못했습니다. 평가 시간은 시작하지 않았습니다.',503);}
        $policy=$pin['policy'];$controlled=$policy['monitoring']||$policy['access']!=='unrestricted'||!$policy['aiHelp']||$policy['fullscreen']==='required';if($policy['fullscreen']==='required'&&(($options['fullscreenSupported']??null)!==true||($options['fullscreenReady']??null)!==true)){throw new DomainException('전체화면 지원과 준비 상태를 확인한 뒤 시작하세요. 아직 평가 시간은 시작하지 않았습니다.',409);}
        $active=$this->store->actorLease($actor);if($active!==null){$active=$this->expire($active);
            if($active['status']==='active'&&$active['context']!==null){$prior=$this->sources->load($actor,$active['context'],'resume');if(($prior['native']['state']??null)==='finished'&&($prior['native']['attempt']??null)===$active['context']['attempt']){$active=$this->finishObserved($actor,$active);}}
            if(in_array($active['status'],['prepared','active'],true)){
                if($active['scope']===$scope){
                    if(($active['preparationRevision']??null)!==null&&($auth['preparationRevision']??null)!==$active['preparationRevision']){throw new DomainException('기존 준비 이후 응시 판이 변경되었습니다. 교사에게 기존 통제 해제를 요청하세요.',409);}
                    if($active['context']!==null&&($auth['native']['state']??null)==='active'&&$active['context']['attempt']!==($auth['native']['attempt']??null)){throw new DomainException('이전 회차의 참여를 먼저 확인하세요.',423);}return $this->result($active);
                }throw new DomainException('다른 평가의 참여 규칙이 적용 중입니다. 기존 평가로 돌아가 주세요.',423);
            }}
        $expires=$policy['restrictionExpiresAt']===null?null:Policy::epoch($policy['restrictionExpiresAt']);
        if(!empty($auth['restrictionExpiresAt'])){$nativeEnd=Policy::epoch($auth['restrictionExpiresAt']);$expires=$expires===null?$nativeEnd:min($expires,$nativeEnd);}
        elseif(isset($auth['durationSeconds'])&&is_int($auth['durationSeconds'])&&$auth['durationSeconds']>0){$nativeEnd=$this->now()+$auth['durationSeconds'];$expires=$expires===null?$nativeEnd:min($expires,$nativeEnd);}
        if(($controlled&&$expires===null)||($expires!==null&&$expires<=$this->now())){throw new DomainException('참여 규칙 적용 기한을 교사에게 확인해 주세요. 평가 시간은 시작하지 않았습니다.',409);}
        foreach($policy['resources']as$r){$this->sources->resource($actor,$r,'resolve',$this->resourcePayload($actor,$scope+['student'=>$actor],$r));}
        $id=self::uuid();$return=$auth['returnUrl']??'/assessments';if(!is_string($return)||!str_starts_with($return,'/')||str_starts_with($return,'//')||preg_match('/[\x00-\x20]/',$return)){throw new DomainException('본인 평가 복구 경로를 확인하세요.',503);}
        $lease=['id'=>$id,'actor'=>$actor,'scope'=>$scope,'scopeKey'=>Context::key($scope),'context'=>null,'contextKey'=>hash('sha256','prepared:'.$id),'status'=>'prepared','revision'=>1,
            'policy'=>$policy,'policyRevision'=>$pin['revision'],'controlled'=>$controlled,'requiredResources'=>$auth['requiredResources']??[],'expiresAt'=>$expires,'createdAt'=>$this->now(),'preparedRequest'=>$requestId,'returnUrl'=>$return,'title'=>substr((string)($auth['title']??'평가'),0,600),'sourceRevision'=>$auth['revision']];
        $lease['toolFrames']=AllowedTools::normalize($auth['toolFrames']??[],array_merge($lease['requiredResources'],$policy['resources']));
        $lease['resourceBindings']=$this->resourceBindings($actor,$scope+['student'=>$actor],array_merge($lease['requiredResources'],$policy['resources']));
        $lease['preparationRevision']=$auth['preparationRevision']??null;$lease['expectedNativeAttempt']=($auth['native']['state']??null)==='active'?($auth['native']['attempt']??null):null;
        $this->store->reserve($lease);$this->audit($actor,'lease.prepare',['participationId'=>$id,'scope'=>$scope,'policyRevision'=>$pin['revision']],$requestId);return $this->result($lease);
    }
    private static function reservation(array $l):array{return ['id'=>$l['id'],'scope'=>$l['scope'],'actor'=>$l['actor'],'createdAt'=>$l['createdAt'],'preparationRevision'=>$l['preparationRevision']??null,'expectedNativeAttempt'=>$l['expectedNativeAttempt']??null,'policyRevision'=>$l['policyRevision'],'restrictionExpiresAt'=>$l['expiresAt']===null?null:Policy::stamp($l['expiresAt'])];}
    public function begin(int $actor,array $context,string $reservationId,string $requestId):array
    {
        $this->actor($actor);Context::requestId($requestId);$context=Context::native($context);if($context['student']!==$actor){throw new DomainException('본인만 참여를 시작할 수 있습니다.',403);}
        $l=$this->own($actor,$reservationId);if(Context::scope($context)!==$l['scope']){throw new DomainException('다른 배포의 준비 기록입니다.',403);}
        $auth=$this->sources->load($actor,$context,'begin',['reservation'=>self::reservation($l)]);
        if(isset($auth['native']['reservationId'])&&$auth['native']['reservationId']!==$l['id']){throw new DomainException('원본 응시를 만든 준비 기록이 다릅니다.',409);}
        if($l['context']===null&&in_array($l['status'],['expired','released'],true)&&($auth['native']['reservationId']??null)!==$l['id']){throw new DomainException('종료된 준비와 원본 응시의 정확한 연결을 확인하세요.',409);}
        if(($l['preparationRevision']??null)!==null&&($auth['preparationRevision']??null)!==$l['preparationRevision']){throw new DomainException('시작 준비 이후 원본 응시 판이 변경되었습니다. 새로 확인하세요.',409);}
        if(($l['expectedNativeAttempt']??null)!==null&&$l['expectedNativeAttempt']!==$context['attempt']){throw new DomainException('준비한 응시와 다른 회차입니다.',409);}
        if(($auth['native']['student']??null)===$actor&&($auth['native']['attempt']??null)===$context['attempt']&&($auth['native']['state']??null)==='finished'){
            if($l['context']!==null&&$l['context']!==$context){throw new DomainException('다른 회차의 준비 기록입니다.',409);}
            if(!in_array($l['status'],['prepared','active'],true)){return $this->result($l);}
            $l['context']=$context;$l['contextKey']=Context::key($context);return $this->result($this->finishObserved($actor,$l));
        }
        if(($auth['native']['student']??null)!==$actor||($auth['native']['attempt']??null)!==$context['attempt']||($auth['native']['state']??null)!=='active'){throw new DomainException('실제로 시작된 본인 응시를 확인할 수 없습니다.',409);}
        if($l['status']==='active'){if($l['context']!==$context){throw new DomainException('다른 회차의 참여입니다.',409);}return $this->result($l);}
        if(in_array($l['status'],['expired','released'],true)&&$l['context']===null){$next=$l;$next['context']=$context;$next['contextKey']=Context::key($context);++$next['revision'];return $this->result($this->store->updateLease($l['id'],$l['revision'],$next));}
        if($l['status']!=='prepared'){throw new DomainException('참여 준비 기한이 종료되었습니다. 원래 응시 상태를 확인하세요.',409);}
        $next=$l;$next['context']=$context;$next['contextKey']=Context::key($context);$next['status']='active';$next['startedAt']=$this->now();++$next['revision'];$next['requiredResources']=$auth['requiredResources']??$l['requiredResources'];
        $next['toolFrames']=AllowedTools::normalize($auth['toolFrames']??$l['toolFrames']??[],array_merge($next['requiredResources'],$l['policy']['resources']));
        $next['resourceBindings']=$this->resourceBindings($actor,$context,array_merge($next['requiredResources'],$l['policy']['resources']));
        $l=$this->store->updateLease($l['id'],$l['revision'],$next);$this->audit($actor,'lease.begin',['participationId'=>$l['id'],'context'=>$context],$requestId);return $this->result($l);
    }
    public function resume(int $actor,array $context):array
    {
        $this->actor($actor);$context=Context::native($context);if($context['student']!==$actor){throw new DomainException('본인 응시만 재개할 수 있습니다.',403);}
        $auth=$this->sources->load($actor,$context,'resume');$boundReservation=$auth['native']['reservationId']??null;$bound=is_string($boundReservation)?$this->store->lease($boundReservation):null;
        if(($auth['native']['student']??null)!==$actor||($auth['native']['attempt']??null)!==$context['attempt']){throw new DomainException('원본의 본인 응시 회차를 확인하세요.',403);}
        if($bound!==null&&($bound['actor']!==$actor||$bound['scope']!==Context::scope($context))){throw new DomainException('원본 참여 준비 연결이 다릅니다.',403);}
        $l=$this->store->contextLease(Context::key($context))??$bound??$this->store->actorLease($actor);
        if($l===null){if(!$auth['policyRequired']||($auth['native']['state']??null)==='finished'){return self::unmanaged();}throw new DomainException('이 응시에 연결된 참여 준비를 복구해야 합니다.',409);}
        $l=$this->expire($l);if($l['scope']!==Context::scope($context)){throw new DomainException('다른 평가에 참여 중입니다.',423);}
        if($l['status']==='prepared'||($l['context']===null&&in_array($l['status'],['expired','released'],true))){return $this->begin($actor,$context,$l['id'],'resume:'.$l['id']);}
        if($l['context']!==$context){throw new DomainException('다른 응시 회차의 참여 기록입니다.',409);}
        if(($auth['native']['state']??null)==='finished'){return $this->end($actor,$context,'resume-end:'.$l['id']);}
        if(($auth['native']['state']??null)!=='active'){throw new DomainException('현재 응시 진행 상태를 확인하세요.',409);}return $this->result($l);
    }
    public function end(int $actor,array $context,string $requestId):array
    {
        $this->actor($actor);Context::requestId($requestId);$context=Context::native($context);if($context['student']!==$actor){throw new DomainException('본인 참여만 마칠 수 있습니다.',403);}
        $auth=$this->sources->load($actor,$context,'end');if(($auth['native']['student']??null)!==$actor||($auth['native']['state']??null)!=='finished'||($auth['native']['attempt']??null)!==$context['attempt']){throw new DomainException('최종 접수·종료된 원본 응시만 참여를 마칠 수 있습니다.',409);}
        $l=$this->store->contextLease(Context::key($context));
        if($l===null){$reservedId=$auth['native']['reservationId']??null;$reserved=is_string($reservedId)?$this->store->lease($reservedId):null;if($reserved!==null&&$reserved['actor']===$actor&&$reserved['status']==='prepared'&&$reserved['scope']===Context::scope($context)){$l=$reserved;}else{return self::unmanaged();}}
        if(($l['context']??null)!==null&&$l['context']!==$context){throw new DomainException('다른 응시의 참여를 종료할 수 없습니다.',409);}
        if(!in_array($l['status'],['prepared','active'],true)){return $this->result($l);}
        $next=$l;$next['context']=$context;$next['contextKey']=Context::key($context);$next['status']='ended';$next['endedAt']=$this->now();$next['endReason']='native_finished';++$next['revision'];$l=$this->store->updateLease($l['id'],$l['revision'],$next);
        $this->audit($actor,'lease.end',['participationId'=>$l['id'],'nativeUnchanged'=>true],$requestId);return $this->result($l);
    }
    public function state(int $actor):array
    {
        $this->actor($actor);$l=$this->store->actorLease($actor);if($l===null){return self::unmanaged();}$l=$this->expire($l);
        if($l['status']==='active'&&$l['context']!==null){$auth=$this->sources->load($actor,$l['context'],'resume');if(($auth['native']['state']??null)==='finished'&&($auth['native']['attempt']??null)===$l['context']['attempt']){$l=$this->finishObserved($actor,$l);}}
        return in_array($l['status'],['prepared','active'],true)?$this->result($l):self::unmanaged();
    }
    private function finishObserved(int $observer,array $l):array
    {$next=$l;$next['status']='ended';$next['endedAt']=$this->now();$next['endReason']='native_finished';++$next['revision'];$l=$this->store->updateLease($l['id'],$l['revision'],$next);$this->audit($observer,'lease.native_reconciled',['participationId'=>$l['id'],'nativeUnchanged'=>true],$l['id']);return $l;}
    public function command(int $actor,array $command):array
    {
        $this->actor($actor);$op=$command['operation']??$command['action']??'';$id=$command['participationId']??'';$request=Context::requestId($command['requestId']??'');$l=$this->store->lease($id);if($l===null){throw new DomainException('참여 기록을 확인하세요.',404);}$l=$this->expire($l);
        if($op==='recovery'){return $this->recovery($actor,$id);}
        $requestHash=Context::key([$op,$id,$command]);$replay=$l['commands'][$actor.':'.$request]??null;
        if($op==='prepare.cancel'){
            if($l['actor']!==$actor||($l['status']!=='prepared'&&$replay===null)){throw new DomainException('본인 시작 전 준비만 취소할 수 있습니다.',403);}$auth=$this->sources->load($actor,$l['scope']+['student'=>$actor],$op,['reservation'=>self::reservation($l)]);
            if($replay!==null){if(!hash_equals($replay['hash'],$requestHash)){throw new DomainException('같은 요청 ID의 내용이 다릅니다.',409);}return $this->result($l);}
            if(($auth['native']['state']??null)!=='not_started'){throw new DomainException('이미 시작된 원래 응시를 먼저 확인하세요.',409);}
        }elseif(in_array($op,['release','extend','ack'],true)){
            $auth=$this->sources->load($actor,$l['context']??($l['scope']+['student'=>$l['actor']]),$op,['reservation'=>self::reservation($l)]);
            if($op==='extend'&&(!in_array($l['status'],['prepared','active'],true)||($auth['native']['state']??null)!=='active')){throw new DomainException('현재 진행 중인 동일 회차만 연장할 수 있습니다.',409);}
        }else{throw new DomainException('지원하지 않는 참여 작업입니다.',400);}
        if($replay!==null){if(!hash_equals($replay['hash'],$requestHash)){throw new DomainException('같은 요청 ID의 내용이 다릅니다.',409);}return $this->result($l);}
        $reason=$command['reason']??'';if($op!=='ack'&&(!is_string($reason)||trim($reason)===''||strlen($reason)>1000)){throw new DomainException('변경 사유를 입력하세요.',400);}
        if($op==='release'&&!in_array($l['status'],['prepared','active'],true)){$this->audit($actor,'lease.release_noop',['participationId'=>$id,'reason'=>$reason,'nativeUnchanged'=>true],$request);return $this->result($l);}
        if($op==='ack'){$this->audit($actor,'lease.ack',['participationId'=>$id,'lastEventId'=>$command['lastEventId']??null],$request);return $this->result($l);}
        $next=$l;++$next['revision'];$next['commands'][$actor.':'.$request]=['hash'=>$requestHash];
        if($op==='extend'){$expires=Policy::epoch($command['restrictionExpiresAt']??null);if($expires<=$this->now()){throw new DomainException('연장 기한은 현재보다 뒤여야 합니다.',400);}$next['expiresAt']=$expires;}
        else{$next['status']='released';$next['endedAt']=$this->now();$next['endReason']=$op;}
        $l=$this->store->updateLease($id,$l['revision'],$next);$this->audit($actor,'lease.'.$op,['participationId'=>$id,'reason'=>$reason,'previousExpiresAt'=>$next['expiresAt']??null,'nativeUnchanged'=>true],$request);return $this->result($l);
    }
    public function recovery(int $actor,string $id):array
    {
        $l=$this->own($actor,$id);$context=$l['context']??($l['scope']+['student'=>$actor]);$actions=[];
        foreach(['release','extend','prepare.cancel']as$op){
            if($op==='extend'&&!in_array($l['status'],['prepared','active'],true)){continue;}if($op==='prepare.cancel'&&$l['status']!=='prepared'){continue;}
            try{$a=$this->sources->load($actor,$context,$op,['reservation'=>self::reservation($l)]);
                if($op==='prepare.cancel'&&($a['native']['state']??null)!=='not_started'){continue;}
                if($op==='extend'&&($a['native']['state']??null)!=='active'){continue;}$actions[]=$op;
            }catch(DomainException $e){if(!in_array($e->getCode(),[400,403,409],true)){throw $e;}}
        }
        return ['participationId'=>$id,'status'=>$l['status'],'actions'=>$actions,'returnUrl'=>$l['returnUrl'],'restrictionExpiresAt'=>$l['expiresAt']===null?null:Policy::stamp($l['expiresAt']),'nativeUnchanged'=>true];
    }
    public function monitor(int $actor,array $scope,array $query=[]):array
    {
        $this->actor($actor);$scope=Context::scope($scope);$auth=$this->sources->load($actor,$scope,'monitor',['query'=>$query]);$ids=[];
        $native=[];foreach($auth['students']??[]as$row){$student=is_array($row)?($row['student']??$row['id']??null):$row;if(!is_int($student)||$student<1){throw new DomainException('인가된 학생 명단을 확인하세요.',403);}$ids[]=$student;if(is_array($row)&&isset($row['attempt'])){$native[$student]=$row;}}
        $rows=$ids?$this->store->leases(Context::key($scope),$ids,101,(string)($query['cursor']??'')):[];$more=count($rows)>100;$rows=array_slice($rows,0,100);$items=[];
        $observations=$this->store->observationSets(array_column($rows,'id'));
        foreach($rows as$l){$l=$this->expire($l);$fact=$native[$l['actor']]??null;if($l['status']==='active'&&$fact!==null&&($fact['nativeState']??null)==='finished'&&$fact['attempt']===($l['context']['attempt']??null)){$l=$this->finishObserved($actor,$l);}$set=$observations[$l['id']];$focus=Observations::summary($set['events'],$set['collectors'],$this->now(),$l['status']==='active',$l['policy']['monitoring'],$set['handoffs']);$name=is_string($fact['name']??null)?mb_substr($fact['name'],0,120):'';$items[]=['student'=>$l['actor'],'studentName'=>$name,'participation'=>$this->publicLease($l),'focus'=>$focus];}
        return ['items'=>$items,'nextCursor'=>$more?end($rows)['id']:'','serverCheckedAt'=>Policy::stamp($this->now()),'nativeCursor'=>$auth['nextCursor']??''];
    }
    private function openedHandoffs(array $lease):array
    {
        $out=[];foreach($lease['handoffs']??[]as$hash){$h=$this->store->handoff($hash);if($h!==null&&$h['status']==='opened'){$out[$hash]=$h;}}return $out;
    }
    private function resourcePayload(int $actor,array $context,array $resource,?array $request=null):array
    {
        $payload=['scope'=>Context::scope($context),'parent'=>['context'=>$context,'resource'=>$resource]];
        if($request!==null){$payload['request']=$request;}
        try{$data=$this->sources->load($actor,$context,'resource.authorize',['resource'=>$resource]);
            if(isset($data['submissionContext'])){$binding=$data['submissionContext'];if(!is_array($binding)||array_diff(array_keys($binding),['classId','contestId','groupId'])){throw new DomainException('원본 제출 문맥을 확인하세요.',403);}foreach($binding as$id){if(!is_int($id)||$id<0){throw new DomainException('원본 제출 문맥 번호를 확인하세요.',403);}}$payload['authorizedSubmissionContext']=$binding;}
            $classId=$data['classId']??$data['authorizedParentResource']['classId']??null;
            if(is_int($classId)&&$classId>0&&$this->parentResourceAuthorizer!==null&&(($resource['kind']??null)==='workspace'||Context::privateWorkspaceRef($resource)!==null)){$data['authorizedParentResource']=($this->parentResourceAuthorizer)($actor,$context,$resource,$classId);}
            if(isset($data['authorizedParentResource'])){$proof=$data['authorizedParentResource'];
                if($this->parentResourceAuthorizer===null||!is_array($proof)||Context::resource($proof)!==$resource||($proof['parentContext']['student']??$actor)!==$actor||!is_int($proof['classId']??null)||$proof['classId']<1){throw new DomainException('원래 배정한 시작 자료를 확인하세요.',403);}
                $payload['authorizedParentResource']=$proof;
            }
        }catch(DomainException $e){if($e->getCode()!==400){throw $e;}}
        if(Context::privateWorkspaceRef($resource)!==null&&!isset($payload['authorizedParentResource'])){throw new DomainException('현재 평가에 실제 배정된 시작 자료만 선택할 수 있습니다.',403);}
        return $payload;
    }
    private function resourceBindings(int $actor,array $context,array $resources):array
    {
        $bindings=[];foreach($resources as$r){$payload=$this->resourcePayload($actor,$context,$r);if(isset($payload['authorizedSubmissionContext'])){$bindings[Context::key($r)]=$payload['authorizedSubmissionContext'];}}return $bindings;
    }
    public function events(int $actor,string $participationId,array $batch):array
    {
        $l=$this->own($actor,$participationId);$this->sources->load($actor,$l['context']??($l['scope']+['student'=>$actor]),'resume',['reservation'=>self::reservation($l)]);
        if(!$l['policy']['monitoring']){return ['collected'=>false,'state'=>'disabled'];}
        $collector=$batch['collector']??$batch['tabId']??null;if(!is_string($collector)||!preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$collector)){throw new DomainException('화면 관측 식별자를 확인하세요.',400);}
        $values=$batch['events']??[];if(!is_array($values)||!array_is_list($values)||count($values)>100){throw new DomainException('관측은 100개씩 전송하세요.',400);}
        $events=[];foreach($values as$value){if(!is_array($value)){throw new DomainException('관측 형식을 확인하세요.',400);}$event=$this->observation($l,$value,$collector);
            if($event['observedMicros']<($l['createdAt']-300)*1000000||(!in_array($l['status'],['prepared','active'],true)&&$event['observedMicros']>=(($l['endedAt']??$l['expiresAt']??0)+1)*1000000)){throw new DomainException('다른 참여 기간의 관측입니다.',409);}$events[]=$event;}
        foreach($events as$event){$this->store->appendEvent($participationId,$event);}
        if(isset($batch['heartbeat'])&&is_array($batch['heartbeat'])&&in_array($l['status'],['prepared','active'],true)){
            $heartbeat=$batch['heartbeat'];$heartbeat['kind']='snapshot';$e=$this->observation($l,$heartbeat,$collector);$prior=$this->store->events($participationId);$last=null;
            foreach($prior as$row){if($row['collector']===$collector&&$row['observedMicros']<=$e['observedMicros']&&($last===null||$last['observedMicros']<=$row['observedMicros'])){$last=$row;}}
            if($last===null||Observations::mask($last['state'])!==Observations::mask($e['state'])){$this->store->appendEvent($participationId,$e);}
            $this->store->saveCollector($participationId,$collector,['collector'=>$collector,'seenAt'=>$this->now(),'observedMicros'=>$e['observedMicros'],'observationOrder'=>$e['observationOrder']??0,'state'=>$e['state'],'toolAuthorized'=>$e['toolAuthorized']??false]);
        }
        return ['collected'=>true,'participationId'=>$participationId,'participation'=>$this->publicLease($l),'serverCheckedAt'=>Policy::stamp($this->now())];
    }
    private function observation(array $lease,array $value,string $collector):array
    {
        $reported=Observations::snapshot($value['state']??null);$value['state']=$reported;$value['state']['fullscreenRequired']=$lease['policy']['fullscreen']==='required';
        $event=Observations::event($value,$collector,$this->now());
        $tool=AllowedTools::observation($value['tool']??null,$lease['toolFrames']??[]);if($tool!==null){$event['tool']=$tool;$event['toolAuthorized']=true;$hash=$event;unset($hash['hash'],$hash['receivedMicros']);$event['hash']=Context::key($hash);}
        if($reported['fullscreenRequired']!==$value['state']['fullscreenRequired']){$event['reportedFullscreenRequired']=$reported['fullscreenRequired'];$hash=$event;unset($hash['hash'],$hash['receivedMicros']);$event['hash']=Context::key($hash);}
        return $event;
    }
    public function resources(int $actor,array $scope,array $query=[]):array
    {
        $this->actor($actor);$scope=Context::scope($scope);$this->sources->load($actor,$scope,'policy.read');$source=$query['source']??null;
        if(!is_string($source)){$items=[];$providers=$this->sources->resourceSources($actor);if(($query['providersOnly']??false)===true){return ['items'=>[],'nextCursor'=>'','providers'=>$providers];}foreach($providers as$provider){try{$page=$this->resources($actor,$scope,$query+['source'=>$provider]);array_push($items,...$page['items']);}catch(DomainException $e){if($e->getCode()!==403){throw $e;}}if(count($items)>=100){break;}}return ['items'=>array_slice($items,0,100),'nextCursor'=>'','providers'=>$providers];}
        $result=$this->sources->resource($actor,['source'=>$source],'choices',['scope'=>$scope,'query'=>$query]);$items=[];
        foreach($result['items']??[]as$item){$ref=Context::resource($item);if($ref['source']!==$source){throw new DomainException('자료 제공자 범위가 다릅니다.',403);}
            if(Context::privateWorkspaceRef($ref)!==null){try{$payload=$this->resourcePayload($actor,$scope,$ref);$this->sources->resource($actor,$ref,'resolve',$payload);}catch(DomainException $e){if($e->getCode()===403){continue;}throw $e;}}
            $items[]=$ref+['title'=>(string)($item['title']??$ref['id']),'url'=>(string)($item['url']??'')];if(count($items)>100){throw new DomainException('자료를 100개 이하로 조회하세요.',400);}}
        return ['items'=>$items,'nextCursor'=>$result['nextCursor']??''];
    }
    public function handoff(int $actor,string $participationId,array $resource,string $requestId):array
    {
        $l=$this->own($actor,$participationId);Context::requestId($requestId);if($l['status']!=='active'){throw new DomainException('진행 중인 평가에서 자료를 여세요.',409);}$sourceCollector=$resource['collector']??'';
        if(!is_string($sourceCollector)||!preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$sourceCollector)){throw new DomainException('현재 평가 화면에서 자료를 여세요.',400);}
        $resource=Context::resource($resource);$allowed=array_merge($l['requiredResources'],$l['policy']['access']==='selected'?$l['policy']['resources']:[]);
        if(!in_array($resource,$allowed,true)){throw new DomainException('이 평가에 허용한 자료가 아닙니다.',403);}
        $payload=$this->resourcePayload($actor,$l['context'],$resource);
        $resolved=$this->sources->resource($actor,$resource,'resolve',$payload);$token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
        // Collector ID is filled by the core browser context, never an authorization grant.
        $h=['participationId'=>$l['id'],'actor'=>$actor,'resource'=>$resource,'policyRevision'=>$l['policyRevision'],'status'=>'issued','issuedAt'=>$this->now(),'expiresAt'=>$this->now()+30,'revision'=>0,'sourceCollector'=>$sourceCollector];
        $this->store->saveHandoff($hash,$h);$next=$l;$next['handoffs'][]=$hash;++$next['revision'];$this->store->updateLease($l['id'],$l['revision'],$next);
        $external=!str_starts_with($resolved['url'],'/');$this->audit($actor,$external?'resource.external_requested':'resource.handoff',['participationId'=>$l['id'],'resource'=>$resource,'actualExternalVisitVerified'=>false],$requestId);
        return ['url'=>$external?$resolved['url']:$resolved['url'].(str_contains($resolved['url'],'?')?'&':'?').'_ojp_handoff='.rawurlencode($token),'handoff'=>$hash,'external'=>$external,'actualVisitVerified'=>false,'expiresAt'=>Policy::stamp($h['expiresAt'])];
    }
    public function guard(int $actor,array $request):array
    {
        $this->lastRequest=array_intersect_key($request,array_flip(['kind','key','path','method','parameters']));
        $this->actor($actor);$l=$this->store->actorLease($actor);if($l===null){return ['allowed'=>true,'managed'=>false];}$l=$this->expire($l);if(!in_array($l['status'],['prepared','active'],true)){return ['allowed'=>true,'managed'=>false];}
        $kind=$request['kind']??'';$key=$request['key']??'';
        if($kind==='participation'&&in_array($key,['policy','native'],true)&&isset($request['scope'])&&Context::scope($request['scope'])===$l['scope']){return ['allowed'=>true,'managed'=>true];}
        if($kind==='participation'&&in_array($key,['state','events','prepare','begin','command','handoff','prepare.cancel','release','extend','ack','resume','end','recovery'],true)){return ['allowed'=>true,'managed'=>true];}
        if(($kind==='route'&&in_array($key,['auth.login','auth.logout','auth.password_reset','auth.password_change'],true))||($kind==='action'&&in_array($key,['auth.logout','auth.password_reset','auth.password_change'],true))){return ['allowed'=>true,'managed'=>true];}
        $context=$l['context']??($l['scope']+['student'=>$actor]);$auth=$this->sources->load($actor,$context,'request',['request'=>$request,'reservation'=>self::reservation($l)]);
        if(($auth['native']['state']??null)==='finished'&&$l['context']!==null){$this->end($actor,$l['context'],'guard-end:'.$l['id']);return ['allowed'=>true,'managed'=>false];}
        if(!$l['policy']['aiHelp']&&!(($auth['requestAllowed']??false)===true&&($auth['requestPurpose']??'')==='assessment_task')&&AiSupportRequests::matches($request)){return $this->denied($actor,$l,$request,'ai_help');}
        if(($auth['requestAllowed']??null)===true){return ['allowed'=>true,'managed'=>true,'classification'=>'assessment_required'];}
        if($this->aiSupportTransport&&$l['policy']['aiHelp']&&$kind==='action'&&in_array($key,['oj_learning_assistance','oj_ai_feedback_generate'],true)){return ['allowed'=>true,'managed'=>true,'classification'=>'ai_support_context_checked'];}
        if($l['policy']['access']==='unrestricted'){return ['allowed'=>true,'managed'=>true];}
        foreach(array_merge($l['requiredResources'],$l['policy']['access']==='selected'?$l['policy']['resources']:[])as$resource){
            try{$payload=$this->resourcePayload($actor,$context,$resource,$request);
                $resolved=$this->sources->resource($actor,$resource,'request',$payload);
                if(($resolved['requestAllowed']??null)!==true||!in_array($resolved['operation']??'', $resource['operations'],true)){continue;}
                $token=$request['query']['_ojp_handoff']??null;$confirmed=false;
                if(is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)){$hash=hash('sha256',$token);$h=$this->store->handoff($hash);if($h!==null&&$h['status']==='issued'&&$h['actor']===$actor&&$h['participationId']===$l['id']&&$h['resource']===$resource&&$h['policyRevision']===$l['policyRevision']&&$h['expiresAt']>$this->now()){$h['status']='opened';$h['openedAt']=$this->now();++$h['revision'];$this->store->saveHandoff($hash,$h);$confirmed=true;$this->audit($actor,'resource.open',['participationId'=>$l['id'],'resource'=>$resource],$hash);}}
                return ['allowed'=>true,'managed'=>true,'classification'=>'allowed_resource','resource'=>$resource,'handoffConfirmed'=>$confirmed];
            }catch(DomainException){continue;}
        }
        return $this->denied($actor,$l,$request,'outside_policy');
    }
    private function denied(int $actor,array $lease,array $request,string $reason):array
    {
        $key=(string)($request['key']??'');$this->audit($actor,'access.denied',['participationId'=>$lease['id'],'requestKind'=>(string)($request['kind']??''),'requestKey'=>substr($key,0,191),'reason'=>$reason],bin2hex(random_bytes(16)));
        return ['allowed'=>false,'managed'=>true,'status'=>423,'reason'=>$reason,'returnUrl'=>$lease['returnUrl'],'participationId'=>$lease['id'],'message'=>'평가 참여 중에는 이 작업을 이용할 수 없습니다. 평가 화면으로 돌아가 주세요.'];
    }
    public function assertAiTask(int $actor,string $taskKey,?string $mode=null):void
    {
        if($actor<1){throw new DomainException('로그인이 필요합니다.',403);}if($this->aiActorGuard!==null){($this->aiActorGuard)($actor);}$l=$this->store->actorLease($actor);if($l===null){return;}$l=$this->expire($l);
        if(!in_array($l['status'],['prepared','active'],true)||$l['policy']['aiHelp']){return;}
        $a=$this->sources->load($actor,$l['context']??($l['scope']+['student'=>$actor]),'ai.authorize',['taskKey'=>$taskKey,'mode'=>$mode,'reservation'=>self::reservation($l),'request'=>$this->lastRequest]);
        if(($a['aiTaskAllowed']??null)!==true||($a['requestPurpose']??null)!=='assessment_task'){
            $this->audit($actor,'ai.denied',['participationId'=>$l['id'],'taskKey'=>$taskKey],bin2hex(random_bytes(16)));throw new DomainException('이 평가에서는 별도 AI 학습 도움을 사용할 수 없습니다.',403);
        }
    }
}
