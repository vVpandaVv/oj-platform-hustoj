<?php
declare(strict_types=1);
if(!extension_loaded('pdo_sqlite')){$p=proc_open([PHP_BINARY,'-d','extension=pdo_sqlite',__FILE__],[STDIN,STDOUT,STDERR],$pipes);exit(proc_close($p));}
require __DIR__.'/learning-chat.php';
require_once dirname(__DIR__).'/Fixtures/ParticipationSqlDatabase.php';
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\SqlParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy};
use CodingPanda\OjPlatform\Kernel\Addon\ParticipationAiSupport;
use CodingPanda\OjPlatform\Modules\AI\Application\{LearningChatService,LearningAssistanceSettingsService,FeedbackOutputValidator};
use CodingPanda\OjPlatform\Modules\AI\Infrastructure\Filesystem\PrivateLearningAssistanceStore;
use CodingPanda\OjPlatform\Modules\AI\Domain\LearningAssistanceSettings;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\PrivateDataRootProvider;

$checks=0;$assert=static function(bool $ok,string $label)use(&$checks):void{if(!$ok){throw new RuntimeException('FAIL '.$label);}++$checks;echo 'OK '.$label."\n";};
$reject=static function(callable $fn,string $label)use($assert):void{try{$fn();}catch(DomainException){$assert(true,$label);return;}throw new RuntimeException('Expected rejection '.$label);};
$directory=dirname($pluginRoot,2).'/_notes/tmp/participation-chat-'.bin2hex(random_bytes(5));mkdir($directory,0700,true);
$roots=new class($directory)implements PrivateDataRootProvider{public function __construct(private string $path){}public function root():string{return $this->path;}};
$store=new PrivateLearningAssistanceStore($roots);$settings=new LearningAssistanceSettingsService(new AiFeedbackTestSettings((new LearningAssistanceSettings(true,false,false))->toArray()));
$chatRouter->calls=0;$chatRouter->onExecute=null;$chatRouter->bad=false;$chatRouter->customText=null;$chatRouter->contextFailures=0;$chatJobs->calls=[];$chatProblems->problem=$chatProblem;$chatSubmissions->allowed=true;
$chat=new LearningChatService($settings,$store,$contexts,$chatRouter,new FeedbackOutputValidator(),$chatJobs,new AiFeedbackTestJobQuery([]),new AiFeedbackTestJobController(),$chatUsers);
$db=new \CodingPanda\OjPlatform\Tests\Fixtures\ParticipationSqlDatabase();$repository=new SqlParticipationRepository($db);$registry=new SourceRegistry();$nativeState='not_started';$attempt='chat:1';$teacher=$uid+100;
$scope=['source'=>'chat-assessment','assignment'=>'actual:1','deployment'=>'target:1'];$draft=$scope;$draft['deployment']='draft';$resource=['source'=>'oj-platform','kind'=>'problem','id'=>1101,'revision'=>$chatProblem->contentHash(),'operations'=>['view','submit','result']];
$registry->register('chat-assessment',static function(int $actor,array $c,string $op,array $p=[])use($uid,$teacher,$draft,$resource,&$nativeState,&$attempt):array{
    if(!in_array($actor,[$uid,$teacher],true)){throw new DomainException('원래 명단 밖',403);}return ['authorized'=>true,'teacher'=>$actor===$teacher,'scope'=>Context::scope($c),'revision'=>'v1','policyScope'=>$draft,'policyRequired'=>true,'durationSeconds'=>3600,'returnUrl'=>'/assessment','requiredResources'=>[$resource],'native'=>['student'=>$uid,'attempt'=>$attempt,'state'=>$nativeState],'requestAllowed'=>false];
});
$service=new ParticipationService($repository,$registry);$chat->attachParticipationPolicy(new ParticipationAiSupport($service,$chatProblems));$service->attachAiSupportTransport();
try{
    $chat->bootstrap($uid,'chat-student',[]);$store->transact($uid,static function(array &$s):void{$s['conversations']['site']=[['role'=>'user','text'=>'PRIVATE_PREVIOUS_CONTEXT','context_scope'=>'old']];});$chat->endSession($uid);$chat->bootstrap($uid,'chat-student',[]);
    $store->transact($uid,static function(array &$s):void{$s['conversations']['site']=[['role'=>'user','text'=>'PRIVATE_OTHER_PROBLEM','context_scope'=>'other']];});
    $assert(count($chat->archives($uid)['archives'])===1,'original pre-participation archive exists');
    $policy=Policy::defaults();$policy['access']='required';$policy['aiHelp']=true;$service->savePolicy($teacher,$draft,$policy,0,'chat:save');$service->freezePolicy($teacher,$scope,1,'chat:pin');$prepared=$service->prepare($uid,$scope,'chat:prepare');$nativeState='active';$context=$scope+['student'=>$uid,'attempt'=>$attempt];$service->begin($uid,$context,$prepared['reservationId'],'chat:begin');
    $assert($service->guard($uid,['kind'=>'action','key'=>'oj_learning_assistance','method'=>'POST'])['classification']==='ai_support_context_checked','only actual registered chat transport admitted for later normalized-context check');
    $boot=$chat->bootstrap($uid,'chat-student',['problem_id'=>1101]);$assert($boot['messages']===[]&&$chat->archives($uid)['archives']===[],'restricted allowed problem hides old conversation and archives without deleting them');
    $reject(fn()=>$chat->archived($uid,'any'),'direct archive lookup does not bypass current evaluation scope');
    $reject(fn()=>$chat->bootstrap($uid,'chat-student',[]),'generic or fallback context is not silently admitted under required access');
    $outside=new \CodingPanda\OjPlatform\Modules\Problems\Contract\LearningProblem(1102,'다른 문제','','','','',null,[],0,0,true,str_repeat('c',64));$chatProblems->problem=$outside;$reject(fn()=>$chat->bootstrap($uid,'chat-student',['problem_id'=>1102]),'originally visible but unlisted problem rejected after native factory authorization');$chatProblems->problem=$chatProblem;
    $chat->send($uid,'chat-student',['problem_id'=>1101],'허용된 문제 질문',hash('sha256','allowed'));$job=end($chatJobs->calls)['targets'][0]->payload();$assert($job['participationId']===$prepared['reservationId'],'server-owned job records exact participation partition');
    $chat->run($uid,$job);$status=$chat->status($uid);$assert(count($status['messages'])===2&&$chatRouter->calls===1&&!str_contains(json_encode($chatRouter->input),'PRIVATE_OTHER_PROBLEM'),'actual worker uses allowed evidence and excludes pre-participation model history');
    $assert($chat->progress($uid)['active']['status']==='completed','stream progress keeps current participation result');
    $store->transact($uid,static function(array &$s):void{$s['last_sent_at']=time()-3;});$chat->send($uid,'chat-student',['problem_id'=>1101],'지연 질문',hash('sha256','queued'));$old=end($chatJobs->calls)['targets'][0]->payload();
    $nativeState='finished';$service->end($uid,$context,'chat:end1');$scope['deployment']='target:2';$policy['aiHelp']=false;$service->savePolicy($teacher,$draft,$policy,1,'chat:save-off');$service->freezePolicy($teacher,$scope,2,'chat:pin-off');$attempt='chat:2';$nativeState='not_started';$new=$service->prepare($uid,$scope,'chat:prepare2');$nativeState='active';$newContext=$scope+['student'=>$uid,'attempt'=>$attempt];$service->begin($uid,$newContext,$new['reservationId'],'chat:begin2');
    $calls=$chatRouter->calls;$reject(fn()=>$chat->run($uid,$old),'queued old-context worker checks actual owner current policy even without WordPress browser identity');$assert($chatRouter->calls===$calls,'AI disabled policy prevents background provider transmission');
    $assert(!$service->guard($uid,['kind'=>'rest','key'=>'/student/v1/submissions/1/feedback','method'=>'POST'])['allowed'],'non-chat generic AI support endpoint remains denied');
    $feedbackSubmission=new \CodingPanda\OjPlatform\Modules\Submissions\Contract\AiFeedbackSubmission(500,1000,$uid,6,6,10,1024,'2026-07-29 00:00:00','원 제출','','',true,false);
    $feedbackJobs=new AiFeedbackTestJobs();$feedbackRouter=new AiFeedbackTestRouter();$feedbackService=aiFeedbackService($feedbackSubmission,['enabled'=>true,'result_scope'=>'all','active_guides'=>['insufficient'=>'test-guide']],$feedbackJobs,$feedbackRouter);$feedbackService->attachParticipationPolicy(new ParticipationAiSupport($service,$chatProblems));
    $feedbackRepo=(new ReflectionProperty($feedbackService,'feedback'))->getValue($feedbackService);$feedbackRepo->save($storedFeedback);
    $reject(fn()=>$feedbackService->enqueue($uid,'chat-student',500),'stored-feedback generation admission checks actual owner policy');
    $reject(fn()=>$feedbackService->findForDisplayForActor($uid,'chat-student',500),'cached stored feedback cannot leak through an otherwise allowed own result page');
    $controls=new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity,\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider{public function hiddenFields(string $k):string{return '';}public function verify(string $k,\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $r):bool{return true;}public function actionUrl():string{return '/action';}public function ajaxUrl():string{return '/ajax';}};
    $section=new \CodingPanda\OjPlatform\Modules\AI\Presentation\SubmissionFeedbackExtension($feedbackService,$chatProblems,$controls,$controls,new \CodingPanda\OjPlatform\Modules\AI\Presentation\AiHtml());$assert($section->render($uid,'chat-student',$feedbackSubmission)===''&&$feedbackJobs->call===[],'actual result renderer hides cached AI help and offers no disabled-policy generation control');
    $unusedLevels=(new ReflectionClass(\CodingPanda\OjPlatform\Modules\AI\Application\LearnerLevelService::class))->newInstanceWithoutConstructor();
    $worker=new \CodingPanda\OjPlatform\Modules\AI\Application\SubmissionAiFeedbackJobHandler($chatUsers,new AiFeedbackTestSubmissions($feedbackSubmission),$chatProblems,$unusedLevels,new AiFeedbackTestGuides(),new \CodingPanda\OjPlatform\Modules\AI\Application\AiFeedbackSettingsService(new AiFeedbackTestSettings(['enabled'=>true,'result_scope'=>'all'])),new \CodingPanda\OjPlatform\Modules\AI\Application\FeedbackInputFactory(),new FeedbackOutputValidator(),$feedbackRepo,new \CodingPanda\OjPlatform\Modules\AI\Application\SubmissionFeedbackReusePolicy(),$feedbackService,$chatRouter,new \CodingPanda\OjPlatform\Shared\Clock\SystemClock());
    $claim=new \CodingPanda\OjPlatform\Modules\Jobs\Contract\ClaimedJobItem(1,1,'submission_ai_feedback_generate','submission','500',null,null,str_repeat('a',64),new \CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftReference('draft:v1:00000000-0000-4000-a000-000000000001'),1,1,$uid,str_repeat('b',64));
    $workerResult=$worker->handle(new \CodingPanda\OjPlatform\Modules\Jobs\Contract\JobWorkItem($claim,['submission_id'=>500]));$assert($workerResult->outcome()==='needs_attention'&&$workerResult->resultCode()==='ai_feedback.contract_failed'&&$chatRouter->calls===$calls,'actual feedback worker rejects disabled owner before model, reuse or grade-level analysis');
    $nativeState='finished';$service->end($uid,$newContext,'chat:end2');$status=$chat->status($uid);$assert(str_contains(json_encode($status),'PRIVATE_OTHER_PROBLEM')&&count($chat->archives($uid)['archives'])===1,'participation end restores original private history and archives without alteration');
    $assert($feedbackService->findForDisplayForActor($uid,'chat-student',500)===$storedFeedback,'original cached feedback remains intact and returns after participation ends');
    echo 'PASS '.$checks." participation AI context checks\n";
}finally{
    foreach(glob($directory.'/learning-assistance/*')?:[]as$file){if(is_file($file)){unlink($file);}}@rmdir($directory.'/learning-assistance');@rmdir($directory);
}
