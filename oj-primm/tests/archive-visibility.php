<?php
declare(strict_types=1);
// Actual PRIMM SQLite repositories and common workflow ledger; host identity/context DTOs are fixtures.
require_once dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform');
require_once dirname(__DIR__).'/src/Core/Autoloader.php';\OjPrimm\Core\Autoloader::register();
require_once __DIR__.'/Support/SqlWpdb.php';require_once __DIR__.'/Support/ReleaseFixture.php';
require_once dirname(__DIR__,2).'/_notes/verification/assessment-native-rollout-20261203/labs/workflow-fixture.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjPrimm\Addon\WorkflowSource;
defined('ARRAY_A')||define('ARRAY_A','ARRAY_A');
$archiveActor=10;$checks=0;
function get_current_user_id():int{return $GLOBALS['archiveActor'];}
function current_user_can(string $cap):bool{return $cap===Api\AddonCapabilityKeyV1::wordpress(get_current_user_id()===10?'oj_primm_teach':'oj_primm_learn');}
function get_userdata(int $id):object{return(object)['display_name'=>'학생 '.$id];}
function archiveCheck(bool $ok,string $label):void{++$GLOBALS['checks'];if(!$ok)throw new RuntimeException($label);}
function archiveDenied(callable $read,string $label):void{try{$read();}catch(DomainException){archiveCheck(true,$label);return;}throw new RuntimeException($label);}
$contexts=new class implements Api\AddonAssignmentRosterGatewayV1,Api\AddonLearningContextGatewayV1 {
    public function authorize(Api\AddonContextAccessRequestV1 $q):Api\AddonContextAccessDecisionV1{
        $allow=$q->actorUserId()===get_current_user_id()&&$q->contextType()==='group'&&$q->contextId()==='group:7'&&($q->operation()==='participate'?$q->actorUserId()===20&&$q->learnerUserId()===20:$q->actorUserId()===10);
        return new Api\AddonContextAccessDecisionV1($allow,'',$allow?new Api\AddonContextSnapshotV1('group','group:7','평가 그룹','active','r1','owner'):null,'archive-fixture');
    }
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q):Api\AddonAssignmentLearnerPageV1{return new Api\AddonAssignmentLearnerPageV1(true,[new Api\AddonAssignmentLearnerV1(20,'m1','학생')],'','roster1',null);}
    private function page():Api\AddonContextPageV1{return new Api\AddonContextPageV1(true,[new Api\AddonContextSummaryV1('group','group:7','평가 그룹','active','r1')],'',null);}
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1{return $this->page();}
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q):Api\AddonContextPageV1{return $this->page();}
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1{throw new LogicException('unused');}
};
$runtime=new class($contexts) implements Api\AddonRuntimeContextV1 {
    public function __construct(private Api\AddonContextGatewayV1 $contexts){}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return new Api\AddonRuntimeSnapshotV1('oj-primm','1.3.1','^2.0','2.18.3','^1.17','1.17.0','accepted','','catalog:archive',[],'archive-fixture');}
    public function contexts():Api\AddonContextGatewayV1{return $this->contexts;}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
};
\OjPrimm\Core\Plugin::connect($runtime);$wpdb=\OjPrimmTests\SqlWpdb::create();$repo=new \OjPrimm\Storage\WpdbRepository($wpdb,true);$store=new \OjPrimm\Storage\WpdbManagementStore($wpdb,$repo);$platform=new \OjPrimmTests\Platform();
$manager=new \OjPrimm\Application\ActivityManagement($repo,$store,$platform);$service=new \OjPrimm\Application\PrimmService($repo,$platform,$store);
$rubric=['version'=>'r1','criteria'=>[['id'=>'reason','title'=>'근거 설명','maximum'=>10,'rule'=>'fixed','required'=>true,'evidenceRequired'=>true,'levels'=>[['id'=>'base','label'=>'기본','score'=>0],['id'=>'full','label'=>'충분','score'=>10]]]]];
$base=\OjPrimmTests\activity(\OjPrimmTests\lesson());$base['context_type']='group';$base['context_id']='group:7';$base['assessment_mode']=true;$base['workflow_snapshot']=['rubric'=>$rubric,'rubricRevision'=>'r1'];
$activity=$store->version(null,$base,'archive-visibility');$id=$activity['id'];$platform->actor=20;$service->progress($id,['stage'=>'predict','expected_version'=>0,'responses'=>['predict'=>'입력과 출력의 관계를 생각했습니다.']]);
$ctx=['source'=>'oj-primm','evaluation'=>(string)$id,'assignment'=>(string)$id,'student'=>20];
$actor=static function(int $id)use($platform):void{$GLOBALS['archiveActor']=$id;$platform->actor=$id;};$actor(10);
$sql=new LabsWorkflowSqliteDatabase(':memory:');$sql->schema();$registry=new \CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\SourceRegistry();$registry->register('oj-primm',WorkflowSource::load(...));
$workflow=new \CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService(new \CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress\WordPressWorkflowRepository($sql),$registry);
$gateway=new \CodingPanda\OjPlatform\Kernel\Addon\AddonAssessmentWorkflowGateway('oj-primm',$workflow,['script'=>'/workflow.js','style'=>'/workflow.css','pdfScript'=>'/report-pdf.js']);$sequence=0;
$send=static function(string $action,array $payload=[])use($workflow,$ctx,&$sequence):array{$v=$workflow->read(10,$ctx);return $workflow->execute(10,['action'=>$action,'context'=>$ctx,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision'],'commandId'=>'primm-archive-'.(++$sequence),'payload'=>$payload]);};
$send('grade.save',['items'=>['reason'=>['level'=>'base','evidence'=>'시간 안에 충분한 근거를 확인하지 못함']]]);$send('grade.confirm');$draft=$send('output.save',['kind'=>'report','body'=>'원래 공개한 학생별 평가 보고서']);$send('output.approve',['kind'=>'report','outputRevision'=>$draft['outputs']['report']['draft']['revision']]);$send('publication.save',['fields'=>['score','rubric','report']]);
$snapshot=static fn()=>array_map(static fn($table)=>$sql->rows('SELECT * FROM '.$table.' ORDER BY id'),['assessment_workflow_records','assessment_workflow_history','assessment_workflow_commands']);$before=$snapshot();$attemptBefore=$repo->findAttempt($id,20);$sourceBefore=WorkflowSource::load(10,$ctx,'read')['sourceRevision'];
$actor(20);$public=$gateway->publishedResult(20,$ctx);$pdfCtx=$ctx+['reportRevision'=>$public['publication']['report']['revision']];$pdf=$gateway->reportSnapshot(20,$pdfCtx,'published');archiveCheck((float)$public['publication']['score']['total']===0.0,'Published rubric base zero is a real score');
$actor(10);$withdrawn=$manager->withdraw($id,['expected_revision'=>$activity['revision']]);archiveCheck(WorkflowSource::load(10,$ctx,'read')['sourceRevision']===$sourceBefore,'Withdrawal keeps the teacher source basis');archiveCheck($workflow->read(10,$ctx)['outputs']['report']['approved']['body']===$pdf['report']['body'],'Teacher retains approved report');
$actor(20);archiveCheck($service->studentActivities()===[],'Withdrawn assessment leaves student list');
foreach([fn()=>$service->activity($id),fn()=>$service->activity($id,'predict'),fn()=>$service->support($id),fn()=>WorkflowSource::load(20,$ctx,'read'),fn()=>$gateway->publishedResult(20,$ctx),fn()=>$gateway->publishedResults(20,[$ctx]),fn()=>$gateway->reportSnapshot(20,$pdfCtx,'published')] as $read)archiveDenied($read,'Withdrawal denies direct source, work, public result and PDF');
archiveDenied(fn()=>WorkflowSource::load(20,array_replace($ctx,['student'=>21]),'read'),'Another student cannot read this evaluation');
$actor(10);$manager->restore($id,['expected_revision'=>$withdrawn['revision']]);archiveCheck($snapshot()===$before&&$repo->findAttempt($id,20)===$attemptBefore&&WorkflowSource::load(10,$ctx,'read')['sourceRevision']===$sourceBefore,'Restore preserves all workflow ledger bytes, learner evidence and source basis');
$actor(20);archiveCheck($gateway->publishedResult(20,$ctx)===$public&&$gateway->reportSnapshot(20,$pdfCtx,'published')===$pdf,'Same-ID restore revives original public zero and PDF without approving again');archiveCheck(count($service->studentActivities())===1,'Restored assessment reappears in student list');
$actor(10);$send('publication.save',['revoke'=>true]);$current=$repo->findActivity($id);$withdrawn=$manager->withdraw($id,['expected_revision'=>$current['revision']]);$manager->restore($id,['expected_revision'=>$withdrawn['revision']]);$actor(20);archiveCheck($gateway->publishedResult(20,$ctx)['publication']===null,'Restoring does not publish an unpublished report');
echo "PRIMM archive visibility: $checks checks passed (actual SQLite repositories and common workflow ledger).\n";
