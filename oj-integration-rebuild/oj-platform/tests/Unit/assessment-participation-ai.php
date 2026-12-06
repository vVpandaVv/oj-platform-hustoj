<?php
declare(strict_types=1);
$base=dirname(__DIR__,2);require_once $base.'/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy};
use CodingPanda\OjPlatform\Shared\Ai\{AiTaskRouterRegistry,AiTaskRequest,AiTaskAssignmentSnapshot,AiTaskResponse,DestinationGuardedAiTaskRouter,TextAiTaskRouter};
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SettingsManager,SettingsSnapshot,SecretVault,SecretReference,AddonAiRequestLedger};
use CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderSettingsService;
use CodingPanda\OjPlatform\Kernel\Addon\{AddonAiTaskRuntimeGateway,AddonManifest,AddonCatalogEntry,AddonCorrelationIdFactory};
use CodingPanda\OjPlatform\AddonApi\V1\{AddonAiTaskDefinitionV1,AddonAiTaskRequestV1};
$checks=0;$ok=static function(bool $v,string $s)use(&$checks):void{if(!$v){throw new RuntimeException('FAIL '.$s);}++$checks;echo 'OK '.$s."\n";};
$reject=static function(callable $f,string $s)use($ok):void{try{$f();}catch(DomainException $e){$ok($e->getCode()===403,$s);return;}throw new RuntimeException('Missing denial '.$s);};
$state='not_started';$aiAllowed=true;$scope=['source'=>'source-a','assignment'=>'one','deployment'=>'one'];$draft=$scope;$draft['deployment']='draft';$sources=new SourceRegistry();
$sources->register('source-a',static function(int $actor,array $c,string $op,array $p=[])use(&$state,&$aiAllowed,$draft):array{
    $essential=$op==='ai.authorize'&&$aiAllowed&&($p['taskKey']??'')==='addon.source_a.engine'&&($p['mode']??'')==='question'&&($p['request']['key']??'')==='/source/v1/advance';
    return ['authorized'=>in_array($actor,[5,7],true),'teacher'=>true,'scope'=>Context::scope($c),'revision'=>'one','policyRequired'=>true,'policyScope'=>$draft,'durationSeconds'=>600,'returnUrl'=>'/source/one','native'=>['student'=>7,'attempt'=>1,'state'=>$state],
        'requestAllowed'=>($p['request']['key']??'')==='/source/v1/advance','requestPurpose'=>$essential||($p['request']['key']??'')==='/source/v1/advance'?'assessment_task':'','aiTaskAllowed'=>$essential];
});
$repository=new MemoryParticipationRepository();$service=new ParticipationService($repository,$sources);$policy=Policy::defaults();$policy['access']='unrestricted';$service->savePolicy(5,$draft,$policy,0,'ai:save-policy');$service->freezePolicy(5,$scope,1,'ai:freeze-policy');$p=$service->prepare(7,$scope,'ai:prepare-01');$state='active';$ctx=$scope+['student'=>7,'attempt'=>1];$service->begin(7,$ctx,$p['reservationId'],'ai:begin-01');
$leaf=new class implements DestinationGuardedAiTaskRouter,TextAiTaskRouter {
    public int $calls=0;public function canRoute(string $taskType,bool $requiresSubmissionSource=false):bool{return true;}
    public function snapshot(string $taskType,bool $requiresSubmissionSource=false):AiTaskAssignmentSnapshot{return new AiTaskAssignmentSnapshot($taskType,1,'provider',null,str_repeat('a',64));}
    public function execute(AiTaskAssignmentSnapshot $a,AiTaskRequest $r):AiTaskResponse{++$this->calls;return new AiTaskResponse(['answer'=>'성공'],'provider','fixture','model',str_repeat('a',64));}
    public function routingDestination(AiTaskAssignmentSnapshot $a):array{return ['provider'=>'fixture'];}
    public function executeGuarded(AiTaskAssignmentSnapshot $a,AiTaskRequest $r,callable $authorize):AiTaskResponse{$authorize([]);return $this->execute($a,$r);}
    public function executeText(AiTaskAssignmentSnapshot $a,AiTaskRequest $r,callable $delta):AiTaskResponse{$delta('원문');return $this->execute($a,$r);}
};
$router=new AiTaskRouterRegistry();$router->register($leaf);$router->attachExecutionGuard(static function(AiTaskRequest $r)use($service):void{$service->assertAiTask(7,$r->taskType(),$r->input()['mode']??null);});
$request=new AiTaskRequest('generic_tutor','v1',[]);$assignment=$router->snapshot('generic_tutor');
$reject(fn()=>$router->execute($assignment,$request),'non-chat generic tutor execution denied at actual router');$ok($leaf->calls===0,'denied AI has zero provider transmissions');
$consent=0;$reject(fn()=>$router->executeGuarded($assignment,$request,static function()use(&$consent):void{++$consent;}),'destination-guarded AI also has policy admission');$ok($consent===0&&$leaf->calls===0,'policy denial has no fallback or consent/send side effect');
$delta=0;$reject(fn()=>$router->executeText($assignment,$request,static function()use(&$delta):void{++$delta;}),'streaming AI also has policy admission');$ok($delta===0&&$leaf->calls===0,'denied streaming emits no text');
foreach(['/ai/tutor','/submissions/123/feedback','/learning/chat/status']as$path){$r=$service->guard(7,['kind'=>'rest','key'=>$path,'method'=>'POST']);$ok(!$r['allowed'],'unrestricted access still blocks semantic support '.$path);}
$service->guard(7,['kind'=>'rest','key'=>'/source/v1/advance','method'=>'POST','body'=>['answer'=>'절대 감사에 저장하지 않는 원문']]);$r=$router->execute($router->snapshot('addon.source_a.engine'),new AiTaskRequest('addon.source_a.engine','v1',['mode'=>'question']));$ok($leaf->calls===1,'exact native engine task and mode remain available');
$reject(fn()=>$router->execute($router->snapshot('addon.source_a.engine'),new AiTaskRequest('addon.source_a.engine','v1',['mode'=>'authoring'])),'teacher self-assessment does not grant authoring AI');
$service->guard(7,['kind'=>'rest','key'=>'/ai/tutor','method'=>'POST']);$reject(fn()=>$router->execute($router->snapshot('addon.source_a.engine'),new AiTaskRequest('addon.source_a.engine','v1',['mode'=>'question'])),'later unrelated route cannot reuse earlier native request purpose');
$settings=new class implements SettingsManager {public function read(string $key,mixed $default=null):SettingsSnapshot{return new SettingsSnapshot(0,null);}public function save(string $key,mixed $value,int $expectedRevision):SettingsSnapshot{return new SettingsSnapshot(1,$value);}};
$vault=new class implements SecretVault {public function store(mixed $value):SecretReference{throw new RuntimeException('No secrets in test.');}public function reveal(SecretReference $reference):mixed{throw new RuntimeException('No secrets in test.');}public function discard(SecretReference $reference):void{}};
$ledger=new class implements AddonAiRequestLedger {public int $reads=0;public ?Closure $beforeReturn=null;public function execute(string $addonId,int $actor,string $key,string $hash,Closure $op):array{++$this->reads;if($this->beforeReturn!==null){($this->beforeReturn)();}return ['output'=>['cached'=>'비공개 기존 응답'],'provider'=>'fixture','model'=>'model','fingerprint'=>str_repeat('a',64)];}public function cleanup():array{return [];}public function eraseActor(int $actor):void{}public function hasActor(int $actor):bool{return false;}};
$manifest=new AddonManifest('source_a','1.0.0','source-a.php','^2.18.0','^1.17.0','검사','',[],[],[],[],[],[],[new AddonAiTaskDefinitionV1('addon.source_a.reply','응답','v1','addon_payload'),new AddonAiTaskDefinitionV1('addon.source_a.engine','평가 발문','v1','addon_payload')]);
$gateway=new AddonAiTaskRuntimeGateway('source-a',new AddonCatalogEntry('source-a',$manifest,'accepted',''),$router,new AiProviderSettingsService($settings,$vault),new AddonCorrelationIdFactory(),null,$ledger,static function(AddonAiTaskRequestV1 $r)use($service):void{$service->assertAiTask(7,$r->taskKey(),$r->input()['mode']??null);});
$result=$gateway->execute(new AddonAiTaskRequestV1('addon.source_a.reply','v1',7,'cached-response',[]));$ok(!$result->isSuccessful()&&$ledger->reads===0,'SDK policy denial happens before cached response lookup');
$service->guard(7,['kind'=>'rest','key'=>'/source/v1/advance','method'=>'POST']);$ledger->beforeReturn=static function()use(&$aiAllowed):void{$aiAllowed=false;};$result=$gateway->execute(new AddonAiTaskRequestV1('addon.source_a.engine','v1',7,'engine-cached',['mode'=>'question']));$ok(!$result->isSuccessful()&&$ledger->reads===1,'SDK rechecks native permission before delivering cached response');
$state='finished';$service->end(7,$ctx,'ai:end-native');$router->execute($assignment,$request);$ok($leaf->calls===2,'finished control leaves original AI routing behavior unchanged');
$audit=json_encode($repository->audits($p['reservationId']),JSON_UNESCAPED_UNICODE);$ok(!str_contains($audit,'절대 감사')&&!str_contains($audit,'비공개 기존 응답'),'AI audit excludes request text and cached output');
echo 'PASS '.$checks." participation AI checks\n";
