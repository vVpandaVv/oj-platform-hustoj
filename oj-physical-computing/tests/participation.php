<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';require __DIR__.'/lib/SqliteWpdb.php';require __DIR__.'/lib/AssessmentActors.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{SourceRegistry,ParticipationService};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Assessment\{Module,Participation,Service};
use OjPhysicalComputing\Support\{PlatformAccess,OperationError};
final class ParticipationSchool implements Api\AddonAssignmentRosterGatewayV1,Api\AddonLearningContextGatewayV1 {
    public array $members=[20,21];
    public function authorize(Api\AddonContextAccessRequestV1 $q):Api\AddonContextAccessDecisionV1 {
        $ok=$q->actorUserId()===get_current_user_id()&&$q->contextType()==='group'&&$q->contextId()==='group:7'&&($q->operation()==='participate'?in_array($q->actorUserId(),$this->members,true)&&$q->learnerUserId()!==10:$q->actorUserId()===10&&($q->learnerUserId()===null||in_array($q->learnerUserId(),$this->members,true)));
        return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group','group:7','평가 그룹','active','ctx1','owner',['enabled'=>true]):null,'participation');
    }
    private function page():Api\AddonContextPageV1 {return new Api\AddonContextPageV1(true,[new Api\AddonContextSummaryV1('group','group:7','평가 그룹','active','ctx1',['enabled'=>true])],'',null);}
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1 {return $this->page();}
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q):Api\AddonContextPageV1 {return $this->page();}
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1 {throw new LogicException('not used');}
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q):Api\AddonAssignmentLearnerPageV1 {return new Api\AddonAssignmentLearnerPageV1(true,array_map(fn($id)=>new Api\AddonAssignmentLearnerV1($id,'m1','학생 '.$id),$this->members),'','roster1',null);}
}
final class ParticipationRuntime implements Api\AddonParticipationRuntimeContextV1,Api\AddonAssessmentWorkflowRuntimeContextV1 {
    use \PcCompatiblePublicationRuntime;
    public function __construct(private ParticipationSchool $school,private Api\AddonParticipationGatewayV1 $gateway){}
    public function contexts():Api\AddonContextGatewayV1{return $this->school;}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return new Api\AddonRuntimeSnapshotV1('oj-physical-computing',OJ_PHYSICAL_COMPUTING_VERSION,'^2.18.0','2.18.0','^1.17','1.17.0','accepted','','catalog',[],'participation');}
    public function aiTasks():Api\AddonAiTaskGatewayV1 {throw new LogicException('No AI or HTTP in this regression');}
    public function participation():Api\AddonParticipationGatewayV1{return $this->gateway;}
}
$wpdb=new SqliteWpdb();$registry=new SourceRegistry();$registry->register(Participation::SOURCE,Participation::authorize(...));$registry->registerResources(Participation::SOURCE,Participation::resources(...));$epoch=time();
$common=new ParticipationService(new MemoryParticipationRepository(),$registry,static function()use(&$epoch):int{return $epoch;});$gateway=new AddonParticipationGateway(Participation::SOURCE,$common);$school=new ParticipationSchool();Plugin::connect(new ParticipationRuntime($school,$gateway));
$testUserId=10;$teach=Api\AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach');$learn=Api\AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn');$testCapabilities=[$teach=>true,$learn=>true];$runner=new PcRunner();$native=new Service(Module::store(),new PlatformAccess(),Plugin::repository(),$runner);
$sheet=['exercise'=>fixtureExercise(),'rubric'=>[['id'=>'execution','label'=>'동작 검사','description'=>'실행','maxScore'=>60,'type'=>'execution'],['id'=>'reasoning','label'=>'원리','maxScore'=>40,'type'=>'teacher','description'=>'설명']]];
$draft=$native->save(['sheet'=>$sheet]);$validated=$native->validate($draft['id'],['revision'=>1]);$scope=Participation::scope($validated,true);
try{$native->distribute($draft['id'],['revision'=>2,'groupId'=>7,'confirmed'=>true]);throw new RuntimeException('Expected missing expiry');}catch(OperationError $e){verify($e->httpStatus===409,'Timeless controlled distribution fails before a deployment is exposed');}
verify(Module::store()->list('deployment',['teacher_id'=>10])['items']===[],'Missing-expiry distribution rolls back the native row');
$policy=Policy::defaults();$policy['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',$epoch+3600);$gateway->savePolicy(10,$scope,$policy,0,'pc-policy');$deployment=$native->distribute($draft['id'],['revision'=>2,'groupId'=>7,'confirmed'=>true]);$scope=Participation::scope($deployment);
verify($gateway->policy(10,$scope)['pinnedRevision']===1,'Actual native deployment pins the saved draft revision');
$testUserId=20;$testCapabilities=[$learn=>true];$public=$native->deployment($deployment['id']);verify($public['participationRequired']&&!$public['participationStarted'],'Reading a deployment creates no native generation');
try{$native->compile($deployment['id'],['project'=>fixtureProject()]);throw new RuntimeException('Expected direct compile denial');}catch(OperationError $e){verify($e->httpStatus===409&&$runner->runs===0,'Direct compile before native start is denied');}
$first=$native->startParticipation($deployment['id']);$pid=$first['participation']['id'];$generation=$first['participation']['context']['attempt'];verify($first['managed']&&$first['participation']['status']==='active','Native explicit start prepares and binds stored metadata');
verify($native->startParticipation($deployment['id'])['participation']['id']===$pid,'Reload resumes exactly one native generation');
verify($first['participation']['toolFrames'][0]['origin']==='https://makecode.microbit.org','Only authoritative MakeCode origin receives tool-frame classification');
verify(!$gateway->guard(20,['kind'=>'route','key'=>'unrelated','path'=>'/other','method'=>'GET'])['allowed'],'Real core denies an unrelated page during controlled work');
$receipt=$native->submit($deployment['id'],['project'=>fixtureProject(),'explanation'=>'센서 조건 비교','submissionKey'=>'participation-submit-0001']);verify($receipt['score']===null&&$common->state(20)['participation']===null,'Durable native receipt ends controls without publishing a score');
$second=$native->startParticipation($deployment['id']);verify($second['participation']['context']['attempt']!==$generation,'A later edit starts a separate native generation');
$gateway->end(20,Participation::context($deployment,['owner_id'=>20,'token'=>$generation]),'repeat-old');verify($common->state(20)['participation']['id']===$second['participation']['id'],'Historical receipt retry cannot end the new generation');
$testUserId=10;$testCapabilities=[$teach=>true,$learn=>true];$monitor=$gateway->monitor(10,$scope);verify(count($monitor['items'])===2,'Teacher monitor sees actual native history through the current SDK roster');
$gateway->command(10,['operation'=>'release','participationId'=>$second['participation']['id'],'reason'=>'교사 조치','requestId'=>'release-current']);
$testUserId=20;$testCapabilities=[$learn=>true];verify($native->startParticipation($deployment['id'])['managed']===false,'Released common controls do not restart or block native editing');
$school->members=[21];try{$native->startParticipation($deployment['id']);throw new RuntimeException('Expected revoke');}catch(OperationError $e){verify($e->httpStatus===403,'Current SDK membership revocation still blocks native resume');}
try{$gateway->resume(20,$second['participation']['context']);throw new RuntimeException('Expected common revocation');}catch(DomainException $e){verify($e->getCode()===403,'Actual common callback preserves native revoked-membership HTTP 403');}
$testUserId=21;$pending=$gateway->prepare(21,$scope,'pc-pending-learner');$testUserId=10;$testCapabilities=[$teach=>true,$learn=>true];$gateway->command(10,['operation'=>'ack','participationId'=>$pending['participation']['id'],'requestId'=>'pc-ack-pending']);$releasedPending=$gateway->command(10,['operation'=>'release','participationId'=>$pending['participation']['id'],'requestId'=>'pc-release-pending','reason'=>'시작 전 교사 조치']);verify($releasedPending['participation']['status']==='released'&&Module::store()->participation($deployment['id'],21)===null,'Teacher prepared controls do not fabricate a native editor record');
echo json_encode(['passed'=>true,'checks'=>$testChecks,'boundaries'=>'native SQLite/Service/PlatformAccess + real common service; scripted SDK account and compiler'],JSON_UNESCAPED_UNICODE)."\n";
