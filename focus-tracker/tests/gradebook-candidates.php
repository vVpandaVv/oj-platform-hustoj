<?php
declare(strict_types=1);
require __DIR__.'/test-bootstrap.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use FocusTracker\Addon\{Learning_Workspace,Runtime_Bridge};
use FocusTracker\Database\Activity_Repository;

$contexts=new class implements Api\AddonAssignmentRosterGatewayV1 {
    public array $members=[2,3,4,5];public int $rosterReads=0;public bool $allowed=true;
    public function authorize(Api\AddonContextAccessRequestV1 $r):Api\AddonContextAccessDecisionV1 {
        $ok=$this->allowed&&$r->actorUserId()===1&&$r->contextType()==='group'&&$r->contextId()==='group:1'&&$r->operation()==='report';
        return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group','group:1','현재 학교 그룹','active','v1','owner'):null,'gradebook-test');
    }
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q):Api\AddonContextSnapshotResultV1 { throw new LogicException('unused'); }
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q):Api\AddonContextPageV1 { throw new LogicException('unused'); }
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q):Api\AddonAssignmentLearnerPageV1 {
        ++$this->rosterReads;
        return new Api\AddonAssignmentLearnerPageV1(true,array_map(fn($id)=>new Api\AddonAssignmentLearnerV1($id,'m1','학생'),$this->members),'','r1',null);
    }
};
$workflow=new class implements Api\AddonAssessmentWorkflowCommandGatewayV1 {
    public int $reads=0;
    public function read(int $actor,array $context):array {
        if ($actor!==1||$context['source']!=='focus-tracker'||$context['evaluation']!==$context['assignment']) throw new LogicException('Invalid teacher context');
        ++$this->reads;$state=['source'=>['teacher'=>true],'stale'=>false];
        return match ($context['student']) {
            2=>$state+['confirmedGrade'=>['grade'=>['total'=>0,'maximum'=>10,'items'=>[]]],'publication'=>['score'=>['total'=>0,'maximum'=>10]]],
            4=>$state+['gradeDraft'=>['grade'=>['total'=>8,'maximum'=>10]]],
            5=>array_replace($state,['stale'=>true,'confirmedGrade'=>['grade'=>['total'=>9,'maximum'=>10]]]),
            default=>$state,
        };
    }
    public function deploymentSnapshot(int $actor,array $context):array { throw new LogicException('No writes'); }
    public function publishedResult(int $actor,array $context):array { throw new LogicException('No student publication reads'); }
    public function publishedResults(int $actor,array $contexts):array { throw new LogicException('No student publication reads'); }
    public function execute(int $actor,array $command):array { throw new LogicException('No writes'); }
    public function reportSnapshot(int $actor,array $context,string $version='approved'):array { throw new LogicException('unused'); }
    public function assets():array { return []; }
    public function aiRouting(int $actor,array $context,string $task):array { throw new LogicException('No AI'); }
};
$runtime=new class($contexts,$workflow) implements Api\AddonAssessmentWorkflowRuntimeContextV1 {
    public function __construct(private Api\AddonContextGatewayV1 $contexts,private Api\AddonAssessmentWorkflowGatewayV1 $workflow) {}
    public function contexts():Api\AddonContextGatewayV1 { return $this->contexts; }
    public function assessmentWorkflow():Api\AddonAssessmentWorkflowGatewayV1 { return $this->workflow; }
    public function aiTasks():Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
    public function snapshot():Api\AddonRuntimeSnapshotV1 { return new Api\AddonRuntimeSnapshotV1('focus-tracker',FOCUS_TRACKER_VERSION,'^2.18.0',OJ_PLATFORM_VERSION,'^1.17','1.17.0','accepted','','r1',[],'gradebook-test'); }
};
Runtime_Bridge::connect($runtime);$GLOBALS['focus_test_user_id']=1;$checks=0;
$check=static function(bool $ok,string $why)use(&$checks):void { if (!$ok) throw new RuntimeException($why);++$checks; };
$base=['name'=>'평가 관찰','owner_user_id'=>1,'context_type'=>'group','context_id'=>'group:1','problem_ids'=>[],
    'target_pages'=>['problem'],'starts_at'=>'2026-01-01 00:00:00','ends_at'=>'2026-01-01 00:30:00',
    'weight_focus'=>8,'weight_selfreg'=>6,'weight_activity'=>6];
$ordinary=Activity_Repository::create($base);
$assessment=Activity_Repository::create($base+['workflow_snapshot'=>['participationPolicyVersion'=>1]]);
Activity_Repository::create(array_replace($base,['context_id'=>'group:2','workflow_snapshot'=>['participationPolicyVersion'=>1]]));
Activity_Repository::create(array_replace($base,['owner_user_id'=>2,'workflow_snapshot'=>['participationPolicyVersion'=>1]]));
$q=['scope'=>'assessments','actor_id'=>1,'teacher'=>true,'view'=>'gradebook_candidates','group_ids'=>[0,1,2],'offset'=>0,'limit'=>100];
$before=$wpdb->pdo->query('SELECT * FROM '.FocusTracker\Database\Installer::activities_table().' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$candidates=Learning_Workspace::query($q);
$check(count($candidates)===1&&$candidates[0]['ref']==='focus.activity:'.$assessment,'Only owned workflow group deployment, never free observation or other school/group/teacher');
$check($contexts->rosterReads===0&&$workflow->reads===0,'Candidates never query student roster, source evidence or grades');
$check(!array_intersect(['student_id','state','score','metrics','rubric'],array_keys($candidates[0])),'Candidate is deployment metadata');
$contexts->members=[];
$check(Learning_Workspace::query($q)===$candidates,'Empty group roster preserves candidate');
$contexts->members=[2,3,4,5];
$rows=Learning_Workspace::query(array_replace($q,['view'=>'gradebook_selected']));
$check(array_column($rows,'student_id')===[2,4]&&array_column($rows,'state')===['published','draft'],'Only actual current confirmation and stored draft produce student records');
$check($rows[0]['score']===0&&$rows[0]['max_score']===10&&!isset($rows[1]['score'])&&!isset($rows[0]['metrics']),'Exact confirmed rubric zero, no draft/observation-derived score');
$check(Learning_Workspace::query(array_replace($q,['view'=>'gradebook_selected','offset'=>1,'limit'=>1]))===[$rows[1]],'Selected pagination counts actual grading records, never invented empty results');
$check(!Learning_Workspace::query(array_replace($q,['offset'=>1]))&&!Learning_Workspace::query(array_replace($q,['group_ids'=>[0,2]])),'Candidate pagination and foreign/zero scope');
$GLOBALS['focus_test_user_id']=2;
$check(!Learning_Workspace::query(array_replace($q,['actor_id'=>2,'teacher'=>false])),'Student cannot read teacher candidates');
$GLOBALS['focus_test_user_id']=1;$contexts->allowed=false;
$check(!Learning_Workspace::query($q),'Current group permission revocation wins');$contexts->allowed=true;
$GLOBALS['focus_test_allowed']=false;$check(!Learning_Workspace::query($q),'Addon role revocation wins');$GLOBALS['focus_test_allowed']=true;
$wpdb->before_results=static function(string $sql):void { if (str_contains($sql,'workflow_snapshot')) throw new PDOException('PRIVATE source failure'); };
try {
    $failure=null;try { Learning_Workspace::query($q); } catch (RuntimeException $error) { $failure=$error; }
    $check($failure&&$failure->getMessage()==='집중도 관찰 평가를 조회하지 못했습니다.'&&!$failure->getPrevious(),'Dependency failures are redacted and never masquerade as an empty complete list');
} finally { $wpdb->before_results=null; }
$check($before===$wpdb->pdo->query('SELECT * FROM '.FocusTracker\Database\Installer::activities_table().' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),'Candidate and result reads preserve original observation records');
$GLOBALS['focus_test_user_id']=1;
$archived=\FocusTracker\Database\Assessment_Archive::change(1,$assessment,['archived'=>true,'revision'=>0,'commandId'=>'archive-gradebook-0001']);
$archived_candidates=Learning_Workspace::query($q);
$check(count($archived_candidates)===1&&$archived_candidates[0]['gradebook_default']===false&&isset($archived_candidates[0]['gradebook_note']),'Archived deployment remains manually selectable with default exclusion explanation');
$check(Learning_Workspace::query(array_replace($q,['view'=>'gradebook_selected']))===$rows,'Explicitly selected native records preserve exact zero, private draft and public state after archive');
\FocusTracker\Database\Assessment_Archive::change(1,$assessment,['archived'=>false,'revision'=>1,'commandId'=>'restore-gradebook-0001']);
$check(Learning_Workspace::query($q)===$candidates,'Restore returns the original automatic column policy');
echo "Focus gradebook candidates: $checks native SQLite/source-gateway checks passed.\n";
