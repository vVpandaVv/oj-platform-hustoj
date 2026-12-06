<?php
declare(strict_types=1);
// Reuse the existing real SDK DTO/learning-check fixture, then connect production SQL and participation.
require __DIR__.'/platform-integration.php';require_once __DIR__.'/Support/SqlWpdb.php';require_once __DIR__.'/Support/ReleaseFixture.php';
defined('ARRAY_A')||define('ARRAY_A','ARRAY_A');
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{SourceRegistry,ParticipationService};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use OjPrimm\Addon\Participation;
use OjPrimm\Storage\{WpdbRepository,WpdbManagementStore};
$priorRuntime=$runtime;$contexts->active=true;
$participationContexts=new class($contexts) implements Api\AddonLearningContextGatewayV1,Api\AddonAssignmentRosterGatewayV1 {
    public function __construct(private Api\AddonLearningContextGatewayV1 $base){}
    public function authorize(Api\AddonContextAccessRequestV1 $q):Api\AddonContextAccessDecisionV1{return $this->base->authorize($q);}
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1{return $this->base->listTeachingContexts($q);}
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q):Api\AddonContextPageV1{return $this->base->listLearningContexts($q);}
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1{return $this->base->snapshot($q);}
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q):Api\AddonAssignmentLearnerPageV1{return new Api\AddonAssignmentLearnerPageV1(true,[new Api\AddonAssignmentLearnerV1(7,'m1','학생 7'),new Api\AddonAssignmentLearnerV1(8,'m1','학생 8')],'','r1',null);}
};
$registry=new SourceRegistry();$registry->register(Participation::SOURCE,Participation::authorize(...));$registry->registerResources(Participation::SOURCE,Participation::resources(...));$epoch=time();$common=new ParticipationService(new MemoryParticipationRepository(),$registry,static function()use(&$epoch):int{return $epoch;});$gateway=new AddonParticipationGateway(Participation::SOURCE,$common);
$runtime=new class($priorRuntime,$participationContexts,$gateway) implements Api\AddonParticipationRuntimeContextV1,Api\AddonLearningCheckRuntimeContextV1 {
    public function __construct(private object $base,private Api\AddonContextGatewayV1 $context,private Api\AddonParticipationGatewayV1 $gateway){}
    public function contexts():Api\AddonContextGatewayV1{return $this->context;}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return new Api\AddonRuntimeSnapshotV1('oj-primm','1.0.0','^2.18','2.18.0','^1.17','1.17.0','accepted','','catalog',[],'participation');}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('No AI in this regression');}
    public function participation():Api\AddonParticipationGatewayV1{return $this->gateway;}
    public function learningChecks():Api\AddonLearningCheckGatewayV1{return $this->base->learningChecks();}
};
\OjPrimm\Core\Plugin::connect($runtime);\OjPrimm\Addon\RuntimeBridge::connect($runtime);$wpdb=\OjPrimmTests\SqlWpdb::create();$records=new WpdbRepository($wpdb,true);$management=new WpdbManagementStore($wpdb,$records);$native=new \OjPrimm\Application\PrimmService($records,new \OjPrimm\Support\PlatformGateway(\OjPrimm\Core\Plugin::runtime(...)),$management);
$GLOBALS['integration_actor']=10;$definition=\OjPrimmTests\activity(\OjPrimmTests\lesson());$definition['context_type']='group';$definition['context_id']='group:6';$definition['target_hash']=hash('sha256','100');$definition['status']='draft';$activity=$management->version(null,$definition,'participation-draft');$scope=Participation::scope($activity,true);
try{$management->updateAndPin($activity['id'],$activity['revision'],['status'=>'active','participation_required'=>true]);throw new RuntimeException('Expected expiry guard');}catch(DomainException $e){$check($e->getCode()===409,'Timeless assessment publication rejects a missing controlled-policy expiry');}
$check($records->findActivity($activity['id'])['status']==='draft','Native publication rolls back on participation validation failure');
$policy=Policy::defaults();$policy['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',$epoch+3600);$gateway->savePolicy(10,$scope,$policy,0,'primm-policy');$activity=$management->updateAndPin($activity['id'],$activity['revision'],['status'=>'active','participation_required'=>true]);$scope=Participation::scope($activity);
$check($gateway->policy(10,$scope)['pinnedRevision']===1,'Actual publication repository pins the teacher policy');
$GLOBALS['integration_actor']=7;$view=$native->activity($activity['id']);$check($view['attempt']['id']===0&&$records->findAttempt($activity['id'],7)===null,'Empty learner GET projection never creates a fake zero-ID attempt');
$canceled=$gateway->prepare(7,$scope,'old-primm-prepare');$gateway->command(7,['operation'=>'prepare.cancel','participationId'=>$canceled['participation']['id'],'requestId'=>'cancel-primm-prepare','reason'=>'학생 취소']);
$started=$native->startParticipation($activity['id']);$attempt=$records->findAttempt($activity['id'],7);$pid=$started['participation']['participation']['id'];$check($attempt['id']>0&&$started['participation']['managed'],'Explicit start saves an actual PRIMM attempt before common begin');
try{$gateway->begin(7,Participation::context($activity,$attempt),$canceled['participation']['id'],'replace-primm-attempt');throw new RuntimeException('Expected reservation mismatch');}catch(DomainException $e){$check($e->getCode()===403,'Old canceled reservation cannot bind a different native first-event receipt');}
$check($native->startParticipation($activity['id'])['participation']['participation']['id']===$pid,'Repeated start resumes the same stored attempt');
$proof=Participation::authorize(7,Participation::context($activity,$attempt),'resource.authorize',['resource'=>['source'=>'oj-platform','kind'=>'problem','id'=>'100','revision'=>$activity['target_hash'],'operations'=>['view','submit','result']]]);
$check($proof['submissionContext']===['groupId'=>6],'Server-only Make resource proof binds the actual deployment group');
foreach(['predict','run','investigate','modify','make']as$stage){$attempt=$records->findAttempt($activity['id'],7);$input=['stage'=>$stage,'expected_version'=>$attempt['version'],'responses'=>[$stage=>'실제 비교와 이유'],'draft_code'=>'print(1)','advance'=>true];if($stage==='make')$input['submission_id']=903;$native->progress($activity['id'],$input);}
$finished=$records->findAttempt($activity['id'],7);$check($finished['status']==='process_complete'&&$finished['submission_id']===903&&$finished['first_prediction']==='실제 비교와 이유','Original stages, immutable first prediction and own actual submission survive managed completion');
$check($common->state(7)['participation']===null,'Native completion ends common controls without altering result or score');
$GLOBALS['integration_actor']=10;$monitor=$gateway->monitor(10,$scope);$states=array_count_values(array_map(fn($row)=>$row['participation']['status'],$monitor['items']));$check(count($monitor['items'])===2&&($states['released']??0)===1&&($states['ended']??0)===1,'Teacher sees canceled preparation separately from the actual completed native attempt');
$GLOBALS['integration_actor']=8;$pending=$gateway->prepare(8,$scope,'primm-pending-learner');$GLOBALS['integration_actor']=10;$gateway->command(10,['operation'=>'ack','participationId'=>$pending['participation']['id'],'requestId'=>'primm-ack-pending']);$releasedPending=$gateway->command(10,['operation'=>'release','participationId'=>$pending['participation']['id'],'requestId'=>'primm-release-pending','reason'=>'시작 전 교사 조치']);$check($releasedPending['participation']['status']==='released'&&$records->findAttempt($activity['id'],8)===null,'Teacher can release a prepared learner while zero-ID projection stays nonpersistent');
echo json_encode(['passed'=>true,'checks'=>$checks,'boundaries'=>'actual PRIMM SQL/repositories/service + real core participation; existing SDK/learning-check fixture; reviewed lesson fixture'],JSON_UNESCAPED_UNICODE)."\n";
