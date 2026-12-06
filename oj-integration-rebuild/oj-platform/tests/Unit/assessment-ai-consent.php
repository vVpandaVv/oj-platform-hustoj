<?php
declare(strict_types=1);
// The real stored router uses an isolated secret vault, endpoint policy and in-memory client.
require __DIR__.'/ai-routing.php';
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{WorkflowService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\{WorkflowRepository,CommandLeaseRepository};
use CodingPanda\OjPlatform\Shared\Ai\{AssessmentAiExecutor,AiDestinationDenied,AiTaskRouterRegistry};
use CodingPanda\OjPlatform\Modules\Settings\Domain\{AiProviderProfile,AiTaskAssignment};

$count=0;$check=static function(bool $ok,string $why)use(&$count):void{++$count;if(!$ok){throw new RuntimeException($why);}};
$proxy=new AiTaskRouterRegistry();$proxy->register($router);
$check($proxy->routingDestination($guarded)===$router->routingDestination($guarded),'등록된 실제 주·대체 전송 대상을 그대로 전달');
$client->failPrimary=true;$beforeProxy=$client->calls;
try{$proxy->executeGuarded($guarded,$request,static fn(array $destination):bool=>$destination['role']==='primary');throw new RuntimeException('Unapproved fallback reached provider');}
catch(AiDestinationDenied $error){$check($error->dispatched(),'실제 주 전송 뒤 대체 목적지 거부 상태 보존');}
$check($client->calls===$beforeProxy+1,'라우터 등록 계층에서도 승인되지 않은 대체 전송 차단');
$beforeProxy=$client->calls;$fallback=$proxy->executeGuarded($guarded,$request,static fn(array $destination):bool=>true);
$check($fallback->profileKey()==='secondary'&&$client->calls===$beforeProxy+2,'동의한 실제 대체 공급자만 등록 계층을 통해 실행');
$client->failPrimary=false;
$legacy=new class($guarded) implements \CodingPanda\OjPlatform\Shared\Ai\AiTaskRouter{
    public int $calls=0;
    public function __construct(private \CodingPanda\OjPlatform\Shared\Ai\AiTaskAssignmentSnapshot $assignment){}
    public function canRoute(string $taskType,bool $requiresSubmissionSource=false):bool{return true;}
    public function snapshot(string $taskType,bool $requiresSubmissionSource=false):\CodingPanda\OjPlatform\Shared\Ai\AiTaskAssignmentSnapshot{return $this->assignment;}
    public function execute(\CodingPanda\OjPlatform\Shared\Ai\AiTaskAssignmentSnapshot $assignment,\CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest $request):\CodingPanda\OjPlatform\Shared\Ai\AiTaskResponse{++$this->calls;throw new RuntimeException('Unsafe unguarded fallback');}
};
$unsupported=new AiTaskRouterRegistry();$unsupported->register($legacy);
foreach([fn()=>$unsupported->routingDestination($guarded),fn()=>$unsupported->executeGuarded($guarded,$request,static fn(array $destination):bool=>true)] as $call){
    try{$call();throw new RuntimeException('Unsupported router accepted');}catch(AiDestinationDenied $error){$check(!$error->dispatched(),'동의 확인 미지원 라우터는 전송 전에 거부');}
}
$check($legacy->calls===0,'미지원 라우터를 일반 execute로 우회하지 않음');
$emptyRouter=new AiTaskRouterRegistry();
try{$emptyRouter->routingDestination($guarded);throw new RuntimeException('Missing router accepted');}catch(DomainException $error){$check(str_contains($error->getMessage(),'AI 연결 프로필'),'연결 미설정은 설정 안내와 함께 안전하게 거부');}
$task='assessment_feedback';
$profile=AiProviderProfile::tested('assessment','평가','openai_compatible_gateway','https://ai.example.com','bearer','fixture-secret','assessment-model','r1',[$task],true,30,['203.0.113.10']);
$settings->put('ai_provider',5,$vault->store(['profiles'=>[$profile->toArray()]]));
$settings->put('ai_task_routing',5,['assignments'=>[(new AiTaskAssignment($task,'assessment',null,1200,'none'))->toArray()]]);
$client->output=['feedback'=>'제출 근거를 설명했습니다.','strengths'=>'조건 해석','next'=>'경계값 확인','overall'=>'관찰 근거에 한정한 초안'];
$runtimeRouter=new AiTaskRouterRegistry();
$executor=new AssessmentAiExecutor($runtimeRouter);
$runtimeRouter->register($router);
$nativeAllowed=true;$nativeChecks=0;$readGrading=true;
$registry=new SourceRegistry();$registry->register('consent',static function(int $actor,array $context,string $operation)use(&$nativeAllowed,&$nativeChecks,&$readGrading):array{
    if($actor!==10){throw new DomainException('담당 교사 권한',403);}
    return ['teacher'=>true,'sourceRevision'=>'s1','rubricRevision'=>'r1','rubric'=>['version'=>'r1','criteria'=>[['id'=>'explain','title'=>'비공개루브릭명','maximum'=>5,'rule'=>'range','step'=>1,'required'=>true,'evidenceRequired'=>true]]],
        'evidence'=>['answer'=>'조건 분기 설명','privateTeacherMemo'=>'비공개교사메모'],
        'aiEvidence'=>$readGrading?['answer'=>'조건 분기 설명']:[],'aiRubric'=>$readGrading?null:[],
        'metadata'=>['canReadGrading'=>$readGrading,'canReadSubmission'=>$readGrading,'canGrade'=>$readGrading,'studentName'=>'비공개학생이름','students'=>[['id'=>20,'name'=>'비공개학생이름']],'sourceUrl'=>'/private/student/20','groupIds'=>[7]],
        'authorizeAi'=>static function(array $destination)use(&$nativeAllowed,&$nativeChecks):bool{++$nativeChecks;return $nativeAllowed;}];
});
$repository=new class implements WorkflowRepository,CommandLeaseRepository{
    public array $states=[],$requests=[];
    public array $leases=[];
    public function acquire(string $key,int $actor,string $id,string $hash):?array{$name=$key.':'.$actor.':'.$id;if(isset($this->leases[$name])){throw new DomainException('이미 처리 중',409);}$this->leases[$name]=$hash;return null;}
    public function fail(string $key,int $actor,string $id,string $hash,bool $uncertain):void{if(!$uncertain){unset($this->leases[$key.':'.$actor.':'.$id]);}}
    public function load(string $key):?array{return $this->states[$key]??null;}
    public function replay(string $key,int $actor,string $id,string $hash):?array{return $this->requests[$key.':'.$actor.':'.$id]??null;}
    public function commit(string $key,int $expected,array $next,array $event,int $actor,string $id,string $hash):array{if(($this->states[$key]['revision']??0)!==$expected){throw new DomainException('CAS',409);}$this->requests[$key.':'.$actor.':'.$id]=$next;return $this->states[$key]=$next;}
};
$workflow=new WorkflowService($repository,$registry,$executor);$context=['source'=>'consent','evaluation'=>'e1','assignment'=>'a1','student'=>20];$n=0;
$send=static function(string $action,array $payload=[])use($workflow,$context,&$n):array{$view=$workflow->read(10,$context);return $workflow->execute(10,['action'=>$action,'context'=>$context,'payload'=>$payload,'expectedRevision'=>$view['revision'],'sourceRevision'=>'s1','rubricRevision'=>'r1','commandId'=>'consent-check-'.++$n]);};
$deny=static function(callable $call,bool $sent=false)use($check):void{try{$call();throw new RuntimeException('Expected consent denial');}catch(AiDestinationDenied $error){$check($error->dispatched()===$sent,'전송 여부를 보존한 동의 거부');}};
$send('grade.save',['items'=>['explain'=>['score'=>0,'evidence'=>'실제 관찰 근거']]]);$send('grade.confirm');
$before=$client->calls;$route=$workflow->aiRouting(10,$context,$task);$check($client->calls===$before,'전송 대상 조회는 AI를 호출하지 않음');
$deny(fn()=>$send('output.generate',['kind'=>'feedback']));$check($client->calls===$before,'요청 동의 없는 전송 차단');
$consent=['approved'=>true,'destinations'=>[$route],'contexts'=>[$context]];
$nativeAllowed=false;$deny(fn()=>$send('output.generate',['kind'=>'feedback','aiConsent'=>$consent]));$check($client->calls===$before,'원본의 추가 동의 거부도 실제 전송 전 차단');$nativeAllowed=true;
$saved=$send('output.generate',['kind'=>'feedback','aiConsent'=>$consent]);
$check($client->calls===$before+1&&$nativeChecks>=3,'실제 생성에서 원본 승인 직전·직후 확인');
$encoded=json_encode($client->lastMessages,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
foreach(['비공개학생이름','비공개교사메모','/private/student/20','"students"','"student":20'] as $private){$check(!str_contains($encoded,$private),'AI 입력에서 화면 식별정보/비공개 메모 제외');}
$check(str_contains($encoded,'조건 분기 설명')&&str_contains($encoded,'confirmedGrade'),'학생 원문과 확정 채점 근거는 보존');
$wrong=$consent;$wrong['contexts'][0]['student']=21;$deny(fn()=>$send('output.generate',['kind'=>'feedback','replaceDraft'=>true,'reason'=>'새 검토','aiConsent'=>$wrong]));
$wrong=$consent;$wrong['destinations'][0]['profile_fingerprint']=str_repeat('f',64);$deny(fn()=>$send('output.generate',['kind'=>'feedback','replaceDraft'=>true,'reason'=>'새 검토','aiConsent'=>$wrong]));
$before=$client->calls;$prior=$workflow->read(10,$context)['outputs']['feedback']['draft'];
$client->duringGenerate=static function()use(&$nativeAllowed):void{$nativeAllowed=false;};
$deny(fn()=>$send('output.generate',['kind'=>'feedback','replaceDraft'=>true,'reason'=>'새 검토','aiConsent'=>$consent]),true);
$check($client->calls===$before+1&&$workflow->read(10,$context)['outputs']['feedback']['draft']===$prior,'전송 중 철회된 AI 응답은 기존 초안을 덮어쓰지 않음');
$client->duringGenerate=null;
$nativeAllowed=true;$readGrading=false;
$send('output.generate',['kind'=>'feedback','replaceDraft'=>true,'reason'=>'보고서 역할 범위','aiConsent'=>$consent]);
$messages=implode("\n",array_column($client->lastMessages,'content'));
$check(!str_contains($messages,'비공개루브릭명')&&!str_contains($messages,'실제 관찰 근거')&&!str_contains($messages,'조건 분기 설명'),'보고서 역할의 숨긴 원문·루브릭·채점 근거는 AI로 우회하지 않음');
$check(preg_match('/"total"\s*:\s*0/',$messages)===1,'보고서 역할 AI에는 확정 점수 요약이 유지됨');
echo 'Assessment AI consent: '.$count." checks passed (real router, no external transmission).\n";
