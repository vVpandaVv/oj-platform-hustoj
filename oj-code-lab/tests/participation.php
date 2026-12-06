<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);
// Native SQLite repositories/controllers + actual core participation service. SDK/account and storage dialect are explicit fixtures.
define('OJ_CODE_LAB_PROJECT_FIXTURE_ONLY',true);
require __DIR__.'/projects.php';
$core=getenv('OJ_PLATFORM_PATH')?:dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform';
spl_autoload_register(static function(string $class)use($core):void{$prefix='CodingPanda\\OjPlatform\\Modules\\';if(str_starts_with($class,$prefix)){$path=$core.'/modules/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($path))require_once $path;}});
use CodingPanda\OjPlatform\AddonApi\V1\{AddonParticipationRuntimeContextV1,AddonParticipationGatewayV1,AddonAssessmentWorkflowRuntimeContextV1,AddonAssessmentWorkflowGatewayV1,AddonRuntimeSnapshotV1,AddonContextGatewayV1,AddonAiTaskGatewayV1};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{SourceRegistry,ParticipationService};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use OjCodeLab\Addon\{Participation,Runtime_Bridge};
use OjCodeLab\Projects\{Project_Repository,Work_Repository,Project_Schema,Sample_Projects};
use OjCodeLab\Rest\Controllers\{Project_Teacher_Controller as Teacher,Project_Student_Controller as Student};
final class ParticipationRuntimeFixture implements AddonParticipationRuntimeContextV1,AddonAssessmentWorkflowRuntimeContextV1 {
    private \OjCodeLabProjectsTest\FakeRuntime $base;
    public function __construct(private AddonContextGatewayV1 $context,private AddonParticipationGatewayV1 $participation){$this->base=new \OjCodeLabProjectsTest\FakeRuntime($context);}
    public function snapshot():AddonRuntimeSnapshotV1 {return $this->base->snapshot();}
    public function contexts():AddonContextGatewayV1 {return $this->context;}
    public function aiTasks():AddonAiTaskGatewayV1 {return $this->base->aiTasks();}
    public function participation():AddonParticipationGatewayV1 {return $this->participation;}
    public function assessmentWorkflow():AddonAssessmentWorkflowGatewayV1 {return $this->base->assessmentWorkflow();}
}
function rejected(callable $fn,int $status,string $message):void {try{$r=$fn();if(is_wp_error($r)){check(status($r)===$status,$message);return;}}catch(DomainException $e){check($e->getCode()===$status,$message);return;}throw new RuntimeException('FAIL: '.$message);}
$GLOBALS['caps']=[1=>['oj_code_lab_projects','oj_code_lab_use'],2=>['oj_code_lab_projects'],10=>['oj_code_lab_use'],11=>['oj_code_lab_use'],12=>['oj_code_lab_use']];
foreach($GLOBALS['caps']as&$actorCaps)$actorCaps=array_map(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(...),$actorCaps);unset($actorCaps);
$contexts=new \OjCodeLabProjectsTest\FakeGateway();$registry=new SourceRegistry();$registry->register(Participation::SOURCE,Participation::authorize(...));$registry->registerResources(Participation::SOURCE,Participation::resources(...));
$sqlMode=in_array('--sql',$argv,true);$sqlDatabase=null;
if($sqlMode){require __DIR__.'/fixtures/participation-sql.php';$sqlDatabase=new CodeLabParticipationSql($wpdb->pdo);$memory=new \CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\SqlParticipationRepository($sqlDatabase);}else $memory=new MemoryParticipationRepository();
$testEpoch=time();$service=new ParticipationService($memory,$registry,static function()use(&$testEpoch):int{return $testEpoch;});$gateway=new AddonParticipationGateway(Participation::SOURCE,$service);
(new ReflectionProperty(Runtime_Bridge::class,'runtime'))->setValue(null,new ParticipationRuntimeFixture($contexts,$gateway));
if(defined('OJ_CODE_LAB_PARTICIPATION_FIXTURE_ONLY')&&OJ_CODE_LAB_PARTICIPATION_FIXTURE_ONLY)return;
as_user(1);check(Sample_Projects::restore_missing()===true,'Native sample template remains unchanged and available');$template=Project_Repository::find_sample('number-guess-v1');check(is_array($template),'Actual native template');
$scope=Participation::scope($template,true);$before=(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_oj_code_lab_projects WHERE kind='assignment'");
Participation::authorize(1,$scope,'policy.read');
$bad=Teacher::assign(req(['id'=>$template['id'],'contextType'=>'group','contextId'=>'7','templateRevision'=>$template['revision'],'settings'=>['dueAt'=>null]]));
if(status($bad)!==409)fwrite(STDERR,json_encode(['publicationStatus'=>status($bad),'error'=>is_wp_error($bad)?$bad->get_error_message():null],JSON_UNESCAPED_UNICODE)."\n");
check(status($bad)===409&&(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_oj_code_lab_projects WHERE kind='assignment'")===$before,'Timeless controlled publication fails atomically before a native assignment becomes visible');
$policy=Policy::defaults();$policy['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',$testEpoch+3600);$gateway->savePolicy(1,$scope,$policy,0,'test-policy');
if($sqlDatabase){$sqlDatabase->failPin=true;$failed=Teacher::assign(req(['id'=>$template['id'],'contextType'=>'group','contextId'=>'7','settings'=>['dueAt'=>null]]));$sqlDatabase->failPin=false;check(status($failed)===409&&(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_oj_code_lab_projects WHERE kind='assignment'")===$before&&(int)$wpdb->get_var('SELECT COUNT(*) FROM assessment_participation_policies WHERE pinned=1')===0,'Actual shared SQL pin failure rolls back native assignment and leaves no orphan pin');}
$assigned=data(Teacher::assign(req(['id'=>$template['id'],'contextType'=>'group','contextId'=>'7','templateRevision'=>$template['revision'],'settings'=>['dueAt'=>null,'maxSubmissions'=>3]])));$p=Project_Repository::find($assigned['id']);$scope=Participation::scope($p);
check(Participation::required($p)&&$gateway->policy(1,$scope)['pinnedRevision']===1,'Native publication pins the exact draft policy');
as_user(10);check($gateway->policy(10,$scope)['pinnedRevision']===1,'Authorized learner preflight can read a frozen policy');
rejected(fn()=>Participation::requireStarted($p,10),409,'Direct write before explicit native generation fails closed');
$first=data(Student::start(req(['id'=>$p['id']])));$generation=$first['participation']['context']['attempt'];check($first['managed']&&$first['participation']['status']==='active','Actual REST start prepares then binds a native work generation');
$work=Work_Repository::find($p['internalId'],10);check($work['participation']['generation']===$generation,'Reservation-generated ID is stored in the native work row');
$again=data(Student::start(req(['id'=>$p['id']])));check($again['participation']['id']===$first['participation']['id'],'Reload resumes the same generation without a second lease');
check($gateway->guard(10,['kind'=>'route','key'=>'native-project','method'=>'GET','path'=>'/oj-addons/oj-code-lab/project','query'=>['id'=>$p['id']]])['allowed'],'Actual core guard allows the exact native project route');
check(!$gateway->guard(10,['kind'=>'route','key'=>'other','method'=>'GET','path'=>'/unrelated','query'=>[]])['allowed'],'Actual core guard denies an unrelated page without changing the notebook');
as_user(12);rejected(fn()=>Student::start(req(['id'=>$p['id']])),403,'Another group cannot start this native assignment');as_user(1);
$monitor=$gateway->monitor(1,$scope);check(count($monitor['items'])===1&&$monitor['items'][0]['student']===10,'Actual common monitor consumes current authorized native roster');
$extended=$gateway->command(1,['operation'=>'extend','participationId'=>$first['participation']['id'],'requestId'=>'extend-current','reason'=>'교사 확인','restrictionExpiresAt'=>gmdate('Y-m-d\TH:i:s\Z',$testEpoch+7200)]);
check($extended['participation']['restrictionExpiresAt']===gmdate('Y-m-d\TH:i:s\Z',$testEpoch+7200),'Teacher extends only the exact current native generation');
as_user(10);$answers=[];foreach($p['settings']['reflection']as$item)$answers[$item['id']]='실제 작성한 회고';
$receipt=data(Student::submit(req(['id'=>$p['id'],'revision'=>$work['revision'],'reflection'=>$answers])));
check($receipt['submission']['attemptNo']===1&&$service->state(10)['participation']===null,'Durable native submit ends participation without waiting for asynchronous grading');
$next=data(Student::start(req(['id'=>$p['id']])));check($next['participation']['context']['attempt']!==$generation,'Explicit reattempt uses a different stored native generation');
$ctx=Participation::context($p,10,$generation);
// An old successful receipt retry cannot mutate the newly started lease.
$oldReceipt=$gateway->end(10,$ctx,'old-receipt-retry');check($oldReceipt['participation']['status']==='ended','Old completed native receipt retries return its own terminal participation');
check($service->state(10)['participation']['id']===$next['participation']['id'],'Old receipt retry leaves the new current lease active');
as_user(1);$gateway->command(1,['operation'=>'ack','participationId'=>$first['participation']['id'],'requestId'=>'ack-history']);check(true,'Teacher may acknowledge exact historical native receipt');
rejected(fn()=>$gateway->command(1,['operation'=>'extend','participationId'=>$first['participation']['id'],'requestId'=>'extend-history','reason'=>'invalid','restrictionExpiresAt'=>gmdate('Y-m-d\TH:i:s\Z',$testEpoch+7200)]),409,'Finished historical generation cannot be extended');
$released=$gateway->command(1,['operation'=>'release','participationId'=>$next['participation']['id'],'requestId'=>'release-current','reason'=>'교사 조치']);
as_user(10);check(Participation::requireStarted($p,10)['managed']===false,'Release removes common restrictions while preserving native edit permission');
as_user(11);$pending=$gateway->prepare(11,$scope,'prepare-second-student');as_user(1);$gateway->command(1,['operation'=>'ack','participationId'=>$pending['participation']['id'],'requestId'=>'ack-pending-student']);$releasedPending=$gateway->command(1,['operation'=>'release','participationId'=>$pending['participation']['id'],'requestId'=>'release-pending-student','reason'=>'시작 전 교사 조치']);check($releasedPending['participation']['status']==='released'&&Work_Repository::participation($p['internalId'],11)===null,'Teacher may acknowledge/release prepared learner without creating a native generation');
$draftScope=Participation::scope($template,true);$freePolicy=['version'=>1,'monitoring'=>false,'access'=>'unrestricted','resources'=>[],'aiHelp'=>true,'fullscreen'=>'off','restrictionExpiresAt'=>null];$gateway->savePolicy(1,$draftScope,$freePolicy,1,'uncontrolled-policy');$uncontrolled=data(Teacher::assign(req(['id'=>$template['id'],'contextType'=>'group','contextId'=>'7','settings'=>['dueAt'=>null]])));$freeProject=Project_Repository::find($uncontrolled['id']);
as_user(11);$freeStart=data(Student::start(req(['id'=>$freeProject['id']])));check($freeStart['participation']['restrictionExpiresAt']===null&&$gateway->guard(11,['kind'=>'route','key'=>'outside','method'=>'GET','path'=>'/outside'])['allowed'],'Fully uncontrolled explicit policy works without an artificial native deadline');
check($gateway->events(11,$freeStart['participation']['id'],['collector'=>'no-monitor-fixture','events'=>[]])['collected']===false,'Monitoring off sends no assessment observations');
as_user(2);rejected(fn()=>$gateway->policy(2,$draftScope),403,'Another teacher cannot change the shared template assigning teacher policy');$otherDraft=Participation::scope($template,true);$gateway->savePolicy(2,$otherDraft,$policy,0,'second-teacher-policy');check($otherDraft['assignment']!==$draftScope['assignment']&&$gateway->policy(2,$otherDraft)['revision']===1,'Shared read-only template policies are isolated per assigning teacher without granting source edit permission');
echo json_encode(['passed'=>true,'checks'=>$passed,'fixture'=>$sqlMode?'actual native SQLite + actual core SQL repository/service on same connection; scripted original SDK/account boundary':'actual native SQLite + actual core service; scripted original SDK/account boundary'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
