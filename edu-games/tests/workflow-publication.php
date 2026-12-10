<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
spl_autoload_register(static function(string $class):void {$prefix='CodingPanda\\OjPlatform\\Modules\\';if(str_starts_with($class,$prefix)){$file=dirname(EDU_GAMES_PATH).'/oj-integration-rebuild/oj-platform/modules/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($file))require $file;}});
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{SourceRegistry,WorkflowService};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract\{WorkflowRepository,BatchWorkflowRepository};
use EduGames\Addon\{Workflow_Source,Workflow_Publication};
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Typing\{Repository,Rules};

function check_publication(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];$wpdb=new Typing_Test_DB();$groupChecks=0;
typing_test_runtime(static function(Api\AddonContextAccessRequestV1 $q)use(&$groupChecks):Api\AddonContextAccessDecisionV1{
    ++$groupChecks;$ok=($GLOBALS['allow_publication_group']??true)&&$q->actorUserId()===7&&$q->learnerUserId()===7&&$q->operation()==='participate'&&$q->contextId()==='group:1';
    return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group','group:1','1반','active','r1','member'):null,'publication-test');
});
for($id=1;$id<=20;$id++){
    $wpdb->insert(Repository::table('evaluations'),['id'=>$id,'owner_id'=>1,'title'=>'실제 평가 '.$id,'status'=>'open','config_json'=>json_encode(['contexts'=>[['type'=>'group','id'=>'group:1','label'=>'1반','revision'=>'r1']],'version'=>Rules::VERSION])]);
    $wpdb->insert(Repository::table('targets'),['evaluation_id'=>$id,'user_id'=>7,'groups_json'=>'{"group:1":"1반"}']);
}
$repo=new class implements WorkflowRepository,BatchWorkflowRepository {
    public array $states=[];public int $batchReads=0;
    public function load(string $key): ?array{return $this->states[$key]??null;}
    public function loadMany(array $keys): array{++$this->batchReads;return array_intersect_key($this->states,array_flip($keys));}
    public function replay(string $key,int $actor,string $commandId,string $requestHash): ?array{return null;}
    public function commit(string $key,int $expectedRevision,array $next,array $event,int $actor,string $commandId,string $requestHash): array{throw new LogicException('Read-only publication must never commit.');}
};
$sources=new SourceRegistry();$sourceCalls=0;
$sources->register('edu-games',static function(int $actor,array $context,string $operation)use(&$sourceCalls):array{++$sourceCalls;return Workflow_Source::load($actor,$context,$operation);});
$service=new WorkflowService($repo,$sources);
foreach(range(1,20)as$id){$context=Workflow_Publication::context($id,7);$repo->states[WorkflowService::key($context)]=['context'=>$context,'revision'=>1,'publicationManaged'=>true,'publication'=>$id===1?['score'=>['total'=>0,'maximum'=>20],'note'=>['body'=>'선택 공개된 특기사항','data'=>[],'revision'=>1]]:null];}
$gateway=new class($service) implements Api\AddonAssessmentWorkflowGatewayV1 {
    public int $batches=0;
    public function __construct(private WorkflowService $service){}
    public function deploymentSnapshot(int $actor,array $context): array{throw new LogicException('unused');}
    public function publishedResult(int $actor,array $context): array{return array_intersect_key($this->service->read($actor,$context),array_flip(['publicationManaged','publication','published']));}
    public function publishedResults(int $actor,array $contexts): array{++$this->batches;return $this->service->publishedResults($actor,$contexts);}
};
$base=(new ReflectionProperty(Runtime_Bridge::class,'runtime'))->getValue();
$runtime=new class($base,$gateway)implements Api\AddonAssessmentWorkflowRuntimeContextV1 {
    public function __construct(private Api\AddonRuntimeContextV1 $base,private Api\AddonAssessmentWorkflowGatewayV1 $gateway){}
    public function contexts():Api\AddonContextGatewayV1{return $this->base->contexts();}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return $this->base->snapshot();}
    public function aiTasks():Api\AddonAiTaskGatewayV1{return $this->base->aiTasks();}
    public function assessmentWorkflow():Api\AddonAssessmentWorkflowGatewayV1{return $this->gateway;}
};Runtime_Bridge::reset($runtime);
$rows=array_map(static fn(int$id):array=>['ref'=>'typing:'.$id.':1','state'=>'published','score'=>100,'max_score'=>100,'approved_feedback'=>'공개하지 않은 문구','approved_note'=>'이전 문구'],range(1,20));
$wpdb->queries=[];$out=Workflow_Publication::workspace($rows,7,false);
check_publication($gateway->batches===1&&$sourceCalls===1&&$repo->batchReads===1&&$groupChecks===1,'20 results use one source callback, bounded native read, group decision and shared batch read.');
check_publication(count($wpdb->queries)===1,'Native publication proof must use one bounded SQL query.');
check_publication($out[0]['score']===0&&$out[0]['max_score']===20&&$out[0]['state']==='published','Published zero must remain zero.');
check_publication(!isset($out[0]['approved_feedback'])&&$out[0]['approved_note']==='선택 공개된 특기사항','Only selected approved fields reach the learner.');
check_publication($out[1]['state']==='submitted'&&!isset($out[1]['score'],$out[1]['approved_note']),'Managed revocation never falls back to native score or wording.');
$GLOBALS['allow_publication_group']=false;$denied=Workflow_Publication::workspace($rows,7,false);
check_publication(!isset($denied[0]['score'])&&$denied[0]['state']==='submitted','Revoked current group permission fails closed.');
$GLOBALS['allow_publication_group']=true;
try{$service->publishedResults(7,[Workflow_Publication::context(1,8)]);throw new RuntimeException('Another student was accepted.');}catch(DomainException $e){check_publication($e->getCode()===403,'Other learner must be denied.');}
try{Workflow_Publication::authorizeBatch(7,['publicationContexts'=>[Workflow_Publication::context(999,7)]]);throw new RuntimeException('Missing assignment was accepted.');}catch(DomainException $e){check_publication($e->getCode()===403,'Unassigned evaluation must be denied.');}
$originalStates=$repo->states;
$context=Workflow_Publication::context(1,7);
$wpdb->db->exec("UPDATE wp_edu_games_typing_evaluations SET status='closed' WHERE id IN (1,2)");
foreach([fn()=>$service->read(7,$context),fn()=>$service->publishedResults(7,[$context]),fn()=>$service->reportSnapshot(7,$context,'published')]as$read){
    $denied=false;try{$read();}catch(DomainException $e){$denied=$e->getCode()===403;}check_publication($denied,'Archived source denies single publication, batch, and direct published report reads.');
}
check_publication($repo->states===$originalStates,'Archive visibility never rewrites approval or publication snapshots.');
$wpdb->db->exec("UPDATE wp_edu_games_typing_evaluations SET status='open' WHERE id IN (1,2)");
$restored=$service->publishedResults(7,[$context,Workflow_Publication::context(2,7)]);
check_publication($restored[0]['publication']['score']['total']===0&&$restored[1]['publication']===null,'Restore reveals the original published zero while unpublished work remains private.');
$GLOBALS['allow_publication_group']=false;
$denied=false;try{$service->publishedResults(7,[$context]);}catch(DomainException $e){$denied=$e->getCode()===403;}check_publication($denied,'Restoring does not bypass revoked group membership.');
$GLOBALS['allow_publication_group']=true;
echo "EDU publication: real source SQL + shared service batch; 20 rows/one proof/read, zero, selected fields, revocation and scope denial passed.\n";
