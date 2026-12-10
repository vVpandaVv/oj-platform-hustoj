<?php
declare(strict_types=1);

// Cross-addon contract test in the shared checkout. Only WordPress identity and the live school roster are fixtures.
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifestBuilder;
use CodingPanda\OjPlatform\Kernel\Autoloader;
use OjPhysicalComputing\Assessment\Module;

$root = dirname(__DIR__, 2);
$platform = is_file("$root/oj-platform/src/Kernel/Autoloader.php") ? "$root/oj-platform" : "$root/oj-integration-rebuild/oj-platform";
require "$platform/src/Kernel/Autoloader.php";
Autoloader::register($platform);
$addons = ['oj-essay-interview' => 'OJ\\EssayInterview', 'oj-physical-computing' => 'OjPhysicalComputing', 'oj-primm' => 'OjPrimm'];
foreach ($addons as $id => $namespace) {
    $file = "$root/$id/$id.php";
    $key = strtoupper(str_replace('-', '_', $id));
    define($key . '_FILE', $file);
    define($key . '_VERSION', (require "$root/$id/plugin-package.php")['version']);
    spl_autoload_register(static function ($class) use ($namespace, $id, $root) {
        if (str_starts_with($class, $namespace . '\\')) {
            require "$root/$id/src/" . str_replace('\\', '/', substr($class, strlen($namespace) + 1)) . '.php';
        }
    });
}
require "$root/oj-physical-computing/tests/lib/SqliteWpdb.php";
require "$root/oj-primm/tests/Support/SqlWpdb.php";
const ARRAY_A = 'ARRAY_A';
$actor = 10; $members = [20, 21]; $canTeach = true; $canLearn = true;
function get_current_user_id(): int {
    if (!empty($GLOBALS['identityOutage'])) { throw new PDOException('PRIVATE ACCOUNT DB'); }
    return $GLOBALS['actor'];
}
function current_user_can(string $cap): bool {
    return get_current_user_id() === 10 ? ($GLOBALS['canTeach'] && str_ends_with($cap, '_teach'))
        : ($GLOBALS['canLearn'] && str_ends_with($cap, '_learn'));
}
function get_date_from_gmt(string $date): string { return gmdate('Y-m-d H:i:s', strtotime($date . ' UTC') + 9 * 3600); }
function expectWorkspace(bool $ok, string $name): void { if (!$ok) { throw new LogicException($name); } }
final class WorkspaceDbOutage
{
    public string $last_error = '';
    public function __construct(private object $db, private string $needle, private bool $throws) {}
    public function __get(string $name): mixed { return $this->db->$name; }
    public function __call(string $method, array $args): mixed {
        if ($method !== 'prepare' && is_string($args[0] ?? null) && str_contains($args[0], $this->needle)) {
            $this->last_error = 'PRIVATE DB HOST / SQL / STUDENT RECORD';
            if ($this->throws) { throw new PDOException($this->last_error); }
            return null; // WordPress normally sets last_error without throwing.
        }
        $result = $this->db->$method(...$args);
        $this->last_error = $this->db->last_error;
        return $result;
    }
}
$school = new class implements Api\AddonAssignmentRosterGatewayV1, Api\AddonLearningContextGatewayV1 {
    public bool $unavailable = false;
    public function authorize(Api\AddonContextAccessRequestV1 $q): Api\AddonContextAccessDecisionV1 {
        if ($this->unavailable) { return new Api\AddonContextAccessDecisionV1(false, 'addon_context_unavailable', null, 'workspace'); }
        $allowed = $q->contextType() === 'group' && $q->contextId() === 'group:7'
            && ($q->operation() === 'participate' ? in_array($q->actorUserId(), $GLOBALS['members'], true) : $q->actorUserId() === 10);
        return new Api\AddonContextAccessDecisionV1($allowed, $allowed ? '' : 'addon_context_denied',
            $allowed ? new Api\AddonContextSnapshotV1('group','group:7','담당 그룹','active','v1','owner',['enabled'=>true]) : null, 'workspace');
    }
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q): Api\AddonAssignmentLearnerPageV1 {
        expectWorkspace($q->actorUserId() === 10 && $q->contextId() === 'group:7', 'roster authority');
        $index = $q->cursor() === '' ? 0 : (int) $q->cursor();
        $members = $GLOBALS['members'];
        return new Api\AddonAssignmentLearnerPageV1(true, isset($members[$index]) ? [new Api\AddonAssignmentLearnerV1($members[$index], 'm1', '학생')] : [],
            isset($members[$index + 1]) ? (string) ($index + 1) : '', 'r1', null);
    }
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q): Api\AddonContextPageV1 {
        return new Api\AddonContextPageV1(true, [new Api\AddonContextSummaryV1('group','group:7','담당 그룹','active','v1',['enabled'=>true])], '', null);
    }
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q): Api\AddonContextPageV1 { throw new LogicException('unexpected'); }
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q): Api\AddonContextSnapshotResultV1 { throw new LogicException('unexpected'); }
};
$gateway = new class implements Api\AddonRegistrationGatewayV1 {
    public array $providers = [];
    public function apiVersion(): string { return '1.14.0'; }
    public function register(string $addonId, callable $build): void {
        $builder = new AddonManifestBuilder();
        $build($builder);
        $runtime = new class($addonId) implements Api\AddonRuntimeContextV1, Api\AddonAssessmentWorkflowRuntimeContextV1 {
            public function __construct(private string $addon) {}
            public function assessmentWorkflow(): Api\AddonAssessmentWorkflowGatewayV1 { return new class implements Api\AddonAssessmentWorkflowGatewayV1 { public function deploymentSnapshot(int $actor,array $context):array{return [];} public function publishedResult(int $actor,array $context):array{return ['context'=>$context,'publicationManaged'=>false,'publication'=>null,'published'=>false];} public function publishedResults(int $actor,array $contexts):array{return array_map(fn($context)=>$this->publishedResult($actor,$context),$contexts);} }; }
            public function snapshot(): Api\AddonRuntimeSnapshotV1 {
                return new Api\AddonRuntimeSnapshotV1($this->addon,'1.0.0','^2.17.1','2.17.1','^1.16','1.16.0','accepted','','catalog',[],'workspace');
            }
            public function contexts(): Api\AddonContextGatewayV1 { return $GLOBALS['school']; }
            public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('workspace must not call AI'); }
        };
        ($builder->onReadyCallback())($runtime);
        $this->providers[$addonId] = $builder->close()->learningWorkspace()['query'];
    }
};
OJ\EssayInterview\Core\Plugin::register($gateway);
OjPhysicalComputing\Addon\Registration::build($gateway);
OjPrimm\Addon\Registration::build($gateway);

$wpdb = new SqliteWpdb();
$wpdb->query('CREATE TABLE wp_oj_essay_targets(id INTEGER,assignment_id INTEGER,context_type TEXT,context_id TEXT,label TEXT,closes_at TEXT)');
$wpdb->query('CREATE TABLE wp_oj_essay_assignments(id INTEGER,status TEXT,teacher_id INTEGER,title TEXT,topic TEXT,archived INTEGER DEFAULT 0, revision INTEGER DEFAULT 0)');
$wpdb->query('CREATE TABLE wp_oj_essay_sessions(id INTEGER,assignment_id INTEGER,target_id INTEGER,student_id INTEGER,attempt INTEGER,status TEXT,finished_at TEXT,transcript TEXT,reviewed_by INTEGER,teacher_grade TEXT,grade TEXT,published_grade TEXT)');
$wpdb->query("INSERT INTO wp_oj_essay_assignments(id,status,teacher_id,title,topic) VALUES(1,'deployed',10,'논술',''),(2,'deployed',11,'타 교사',''),(3,'draft',10,'미배포','')");
$wpdb->query("INSERT INTO wp_oj_essay_targets VALUES(1,1,'group','group:7','담당','2020-01-01 00:00:00'),(2,2,'group','group:7','다른 교사',NULL),(3,3,'group','group:7','초안',NULL)");
$essayGrade = static fn ($score) => json_encode(['total'=>$score,'max'=>10,'items'=>[['label'=>'근거','score'=>$score,'max'=>10,'reason'=>'PRIVATE']]]);
$session = ['id'=>1,'assignment_id'=>1,'target_id'=>1,'student_id'=>20,'attempt'=>1,'status'=>'graded',
    'transcript'=>json_encode([['role'=>'assistant','text'=>'PRIVATE'],['role'=>'student','text'=>'PRIVATE']]),'reviewed_by'=>10,'teacher_grade'=>$essayGrade(8),'grade'=>$essayGrade(9),'published_grade'=>$essayGrade(0)];
$wpdb->insert('wp_oj_essay_sessions', $session);
$essayDb = $wpdb;
$store = Module::store();
$d = $store->insert('deployment',['group_id'=>7,'teacher_id'=>10,'owner_id'=>10,'state'=>'open','title'=>'회로'], []);
$store->insert('deployment',['group_id'=>9,'teacher_id'=>10,'owner_id'=>10,'state'=>'open','title'=>'다른 그룹'], []);
$store->insert('deployment',['group_id'=>7,'teacher_id'=>11,'owner_id'=>11,'state'=>'open','title'=>'타 교사'], []);
$review = static fn ($score) => ['totalScore'=>$score,'criteria'=>[['label'=>'회로','score'=>$score,'maxScore'=>100]],'feedback'=>'PRIVATE'];
$submission = $store->insert('submission',['parent_id'=>$d['id'],'group_id'=>7,'teacher_id'=>10,'owner_id'=>20,'state'=>'reconfirmed','score'=>0],
    ['review'=>$review(8),'publishedReview'=>$review(0),'project'=>[],'explanation'=>'PRIVATE','objective'=>['status'=>'ok','passed'=>true,'score'=>100]]);
$primmDb = OjPrimmTests\SqlWpdb::create();
$primmDb->query("INSERT INTO test_oj_primm_activities(id,creator_user_id,context_type,context_id,title,status,data_json) VALUES
    (1,10,'group','group:7','코드 탐구','active','{}'),(2,10,'group','group:7','회수','withdrawn','{}'),(3,10,'group','group:9','다른 그룹','active','{}')");
$primmDb->insert('test_oj_primm_attempts',['activity_id'=>1,'user_id'=>20,'version'=>2,'state_json'=>json_encode([
    'status'=>'process_complete','completed_stages'=>['predict','run','investigate','modify','make'],'draft_code'=>'PRIVATE','verified_at'=>'2026-01-01','submission_id'=>12])]);
foreach (['oj-essay-interview'=>'essay.target:1','oj-physical-computing'=>'physical.deployment:' . $d['id'],'oj-primm'=>'primm.activity:1'] as $plugin => $ref) {
    $wpdb = $plugin === 'oj-primm' ? $primmDb : $essayDb;
    $run = static fn (array $over = []) => ($gateway->providers[$plugin])($over + ['scope'=>'assessments','teacher'=>get_current_user_id()===10,
        'actor_id'=>get_current_user_id(),'class_id'=>0,'group_ids'=>[7,9],'ref'=>$ref,'limit'=>20,'offset'=>0]);
    $actor = 10;
    $savedMembers=$members;$members=[];
    try {
        $candidates=$run(['view'=>'gradebook_candidates','ref'=>'']);
        expectWorkspace(count($candidates)===1&&$candidates[0]['ref']===$ref&&$candidates[0]['gradebook_default']===true,"$plugin empty roster still has its deployed candidate");
        expectWorkspace(!array_intersect(['student_id','state','score','rubric','metrics'],array_keys($candidates[0])),"$plugin candidates contain no student evidence");
        expectWorkspace(!$run(['view'=>'gradebook_candidates','group_ids'=>[0,9]])&&!$run(['view'=>'gradebook_candidates','actor_id'=>11]),"$plugin group zero, foreign group and forged teacher denied");
        expectWorkspace(!$run(['view'=>'gradebook_candidates','offset'=>1]),"$plugin candidate paging counts deployments");
        $actor=20;
        expectWorkspace(!$run(['view'=>'gradebook_candidates']),"$plugin learner cannot access teacher candidates");
    } finally { $members=$savedMembers;$actor=10; }
    $identityOutage = true;
    try {
        $failure = null;
        try { ($gateway->providers[$plugin])(['scope'=>'choices','actor_id'=>10,'teacher'=>true]); } catch (RuntimeException $e) { $failure = $e; }
        expectWorkspace($failure && $failure->getMessage() === '학습 작업공간 자료를 조회하지 못했습니다.' && !$failure->getPrevious(), "$plugin safe identity failure");
    } finally { $identityOutage = false; }
    $choices = $run(['scope'=>'choices','ref'=>'']);
    expectWorkspace(count($choices) === 1 && $choices[0]['ref'] === $ref && !isset($choices[0]['student_id']), "$plugin choices");
    expectWorkspace($run(['scope'=>'resolve']) === $choices && !$run(['scope'=>'resolve','ref'=>$ref.'0']), "$plugin exact resolve");
    expectWorkspace(!$run(['group_ids'=>[9]]) && !$run(['group_ids'=>[]]) && !$run(['actor_id'=>20]), "$plugin target/actor mismatch");
    if ($plugin === 'oj-essay-interview') {
        expectWorkspace(($run(['scope'=>'resolve','ref'=>'essay.design:3'])[0]['group_id'] ?? null) === 0, 'owner can open a restored private design');
        expectWorkspace(!$run(['scope'=>'resolve','ref'=>'essay.design:2']), 'other teacher design is private');
        $actor = 20;
        expectWorkspace(!$run(['scope'=>'resolve','ref'=>'essay.design:3']), 'learner cannot open an unassigned design');
        expectWorkspace(($run(['scope'=>'resolve','ref'=>'essay.design:1'])[0]['ref'] ?? null) === 'essay.design:1', 'learner opens own assigned target through restored reference');
        expectWorkspace(!$run(['scope'=>'resolve','ref'=>'essay.design:1','group_ids'=>[9]]), 'restored reference stays group scoped');
        $actor = 10;
    }
    $rows = $run();
    expectWorkspace(array_column($rows,'student_id') === [20,21] && !isset($rows[1]['score']), "$plugin current roster with missing");
    expectWorkspace($run(['offset'=>1,'limit'=>1]) === [$rows[1]] && !$run(['offset'=>2]), "$plugin roster page boundaries");
    $school->unavailable = true;
    try {
        $failure = null;
        try { $run(); } catch (RuntimeException $e) { $failure = $e; }
        expectWorkspace($failure && $failure->getMessage() === '학습 작업공간 자료를 조회하지 못했습니다.', "$plugin distinguishes unavailable authority from denial");
    } finally { $school->unavailable = false; }
    $healthy = $wpdb;
    $evidenceQuery = match ($plugin) {
        'oj-essay-interview' => 's.status,s.transcript',
        'oj-physical-computing' => 'SELECT r.id,r.owner_id',
        'oj-primm' => 'oj_primm_attempts',
    };
    foreach (['SELECT COUNT(*)','ORDER BY ' . ($plugin === 'oj-essay-interview' ? 't.id' : 'id') . ' DESC LIMIT',$evidenceQuery] as $needle) {
        foreach ([true,false] as $throws) {
            $wpdb = new WorkspaceDbOutage($healthy, $needle, $throws);
            try {
                expectWorkspace(!$run(['group_ids'=>[9]]), "$plugin denied scopes must stay empty during an outage");
                $failure = null;
                try { $run(); } catch (RuntimeException $e) { $failure = $e; }
                expectWorkspace($failure && $failure->getMessage() === '학습 작업공간 자료를 조회하지 못했습니다.'
                    && $failure->getPrevious() === null, "$plugin must throw a redacted failure: $needle");
            } finally { $wpdb = $healthy; }
        }
    }
    if ($plugin === 'oj-primm') {
        $total = count(OjPrimm\Application\ObservationReport::STAGES);
        expectWorkspace(!array_key_exists('progress_steps', $choices[0]), 'Activity links carry no learner progress');
        expectWorkspace(($rows[0]['progress_steps'] ?? null) === ['completed'=>5,'total'=>$total]
            && ($rows[1]['progress_steps'] ?? null) === ['completed'=>0,'total'=>$total]
            && $rows[1]['state'] === 'not_started' && !isset($rows[1]['metrics']), 'Teacher sees completed and unstarted progress; existing metrics unchanged');
        expectWorkspace(!array_intersect(['score','max_score','rubric'],array_keys($rows[0])) && $rows[0]['state']==='submitted'
            && array_column($rows[0]['metrics'],'value') === [5,1], 'Native PRIMM metrics, no fabricated grade');
    } else {
        expectWorkspace($rows[0]['state']==='confirmed' && $rows[0]['score']==8 && $rows[0]['rubric'][0]['score']==8, "$plugin teacher sees new review");
    }
    if ($plugin === 'oj-essay-interview') { expectWorkspace($rows[0]['due_at']==='2020-01-01 09:00:00' && $rows[0]['metrics'][0]['value']===1, 'WP local deadline and student answers only'); }
    $canTeach=false; expectWorkspace(!$run(), "$plugin revoked role"); $canTeach=true;
    $actor=20;
    expectWorkspace(!$run(['scope'=>'choices','ref'=>'']), "$plugin learner cannot list teacher choices");
    $self=$run();
    expectWorkspace(array_column($self,'student_id') === [20] && !str_contains(json_encode($self),'PRIVATE') && !$run(['teacher'=>true]), "$plugin self only, no source payload");
    if ($plugin !== 'oj-primm') { expectWorkspace($self[0]['state']==='published' && $self[0]['score']==0 && $self[0]['rubric'][0]['score']==0, "$plugin published zero"); }
    $members=[21]; expectWorkspace(!$run(['scope'=>'resolve']) && !$run(), "$plugin membership revoked on reopen"); $members=[20,21];
    if ($plugin === 'oj-essay-interview') {
        $wpdb->query('UPDATE wp_oj_essay_assignments SET archived=1 WHERE id=1');
        expectWorkspace(!$run()&&!$run(['scope'=>'resolve']), 'Archived target hides published evidence and direct source links from its learner');
        $actor = 10;
        expectWorkspace(!$run(['scope'=>'choices','ref'=>'']) && $run(['scope'=>'resolve']) === $choices,
            'An archived target stays resolvable in existing records but cannot be picked for new work');
        $archivedCandidates=$run(['view'=>'gradebook_candidates','ref'=>'']);
        expectWorkspace(count($archivedCandidates)===1&&$archivedCandidates[0]['ref']===$ref
            &&$archivedCandidates[0]['gradebook_default']===false&&str_contains($archivedCandidates[0]['gradebook_note'],'직접 선택'),
            'Archived essay evaluation is excluded from automatic display but remains an explicit candidate with an explanation');
        expectWorkspace($run(['view'=>'gradebook_selected'])===$rows&&$run()===$rows,
            'Archived explicit essay selection preserves original teacher rows, zero, rubric and publication');
        expectWorkspace(!$run(['view'=>'gradebook_candidates','group_ids'=>[9]])&&!$run(['view'=>'gradebook_candidates','actor_id'=>11]),
            'Archive metadata never widens group or teacher access');
        $wpdb->insert('wp_oj_essay_sessions', ['id'=>2,'assignment_id'=>1,'target_id'=>1,'student_id'=>21,'attempt'=>1,'status'=>'assigned','transcript'=>'[]']);
        $actor = 21;
        expectWorkspace(!$run() && !$run(['scope'=>'resolve']), 'Unstarted archived target is hidden from learner workspace links');
        $wpdb->query('UPDATE wp_oj_essay_assignments SET archived=0 WHERE id=1');
        expectWorkspace(count($run()) === 1, 'Restored target reappears for the assigned learner');
        $actor=10;$restoredCandidates=$run(['view'=>'gradebook_candidates','ref'=>'']);
        expectWorkspace($restoredCandidates[0]['gradebook_default']===true&&!isset($restoredCandidates[0]['gradebook_note']),
            'Restored essay is automatic again; its past closes_at deadline alone is not archive');
        $actor = 20;
    }
    if ($plugin === 'oj-primm') {
        expectWorkspace($self[0]['progress_steps'] === $rows[0]['progress_steps'], 'Learner sees the same completion count as their teacher');
        $actor = 21;
        expectWorkspace($run()[0]['progress_steps'] === ['completed'=>0,'total'=>$total], 'Unstarted learner sees own zero progress');
        $wpdb->insert('test_oj_primm_attempts', ['activity_id'=>1,'user_id'=>21,'version'=>1,'state_json'=>json_encode([
            'status'=>'in_progress','completed_stages'=>['predict','run','predict','unknown'],'draft_code'=>'PRIVATE'])]);
        $partial = $run();
        expectWorkspace(array_column($partial, 'student_id') === [21] && $partial[0]['state'] === 'not_submitted'
            && $partial[0]['progress_steps'] === ['completed'=>2,'total'=>$total]
            && $partial[0]['metrics'] === [['label'=>'완료한 단계','value'=>2,'unit'=>'단계']]
            && !array_intersect(['score','max_score','rubric'], array_keys($partial[0])), 'Partial progress counts valid distinct stages only, without grades');
        $actor = 10;
        expectWorkspace($run()[1]['progress_steps'] === $partial[0]['progress_steps'], 'Teacher sees the same partial progress');
        $actor = 20;
        $wpdb->query("UPDATE test_oj_primm_activities SET status='withdrawn' WHERE id=1");
        expectWorkspace(!$run(['scope'=>'resolve']) && !$run(), 'Withdrawn PRIMM activity disappears');
    } else {
        if ($plugin === 'oj-essay-interview') { $wpdb->query('UPDATE wp_oj_essay_sessions SET published_grade=NULL'); }
        else { $store->update($submission,'confirmed',$submission['data'],8); }
        $hidden=$run()[0];
        expectWorkspace($hidden['state']==='submitted' && !array_intersect(['score','max_score','rubric'],array_keys($hidden)), "$plugin private review hidden");
    }
    echo "$plugin workspace contract OK\n";
}
