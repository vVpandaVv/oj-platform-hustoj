<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjPhysicalComputing\Addon\LearningWorkspace;
use OjPhysicalComputing\Assessment\Module;
use OjPhysicalComputing\Core\Plugin;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/SqliteWpdb.php';

$school = new class implements Api\AddonAssignmentRosterGatewayV1, Api\AddonLearningContextGatewayV1 {
    public array $members = [7 => [20, 21], 8 => [21]];
    public array $calls = [];
    public array $listed = [7];
    public array $denied = [];
    public string $rosterRevision = 'r1';
    public int $denyParticipationAt = 0;
    public function authorize(Api\AddonContextAccessRequestV1 $q): Api\AddonContextAccessDecisionV1
    {
        $id = (int) substr($q->contextId(), strpos($q->contextId(), ':') + 1);
        $this->calls[] = $q->operation() . ' ' . $q->contextId();
        $allowed = $q->contextType() === 'group' ? isset($this->members[$id]) : $q->contextId() === 'class:3';
        if ($q->operation() === 'participate') {
            $allowed = $allowed && in_array($q->actorUserId(), $this->members[$id] ?? [], true)
                && array_count_values($this->calls)[$q->operation() . ' ' . $q->contextId()] !== $this->denyParticipationAt;
        } else { $allowed = $allowed && $q->actorUserId() === 10; }
        $allowed = $allowed && !in_array($q->operation() . ' ' . $q->contextId(), $this->denied, true);
        $snap = $allowed ? new Api\AddonContextSnapshotV1($q->contextType(), $q->contextId(), 'Group', 'active', 'v1', 'owner', ['enabled'=>true]) : null;
        return new Api\AddonContextAccessDecisionV1($allowed, $allowed ? '' : 'addon_context_denied', $snap, 'workspace');
    }
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q): Api\AddonAssignmentLearnerPageV1
    {
        $from = (int) $q->cursor();
        $this->calls[] = 'roster ' . $q->contextId();
        $users = $this->members[(int) substr($q->contextId(), 6)];
        verify($q->actorUserId() === 10 && $q->expectedContextRevision() === 'v1'
            && $q->expectedRosterRevision() === ($from ? 'r1' : null), 'Roster scope and revision');
        $items = array_map(fn ($id) => new Api\AddonAssignmentLearnerV1($id, 'm1', 'Student'), array_slice($users, $from, $q->limit()));
        $next = $from + count($items);
        return new Api\AddonAssignmentLearnerPageV1(true, $items, $next < count($users) ? (string) $next : '', $this->rosterRevision, null);
    }
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q): Api\AddonContextPageV1
    {
        // Deliberately stale after revocation: the live participation decision must still win.
        $this->calls[] = 'learning';
        return new Api\AddonContextPageV1(true, array_map(static fn ($id) =>
            new Api\AddonContextSummaryV1('group','group:' . $id,'Group','active','v1',['enabled'=>true]), $this->listed), '', null);
    }
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q): Api\AddonContextPageV1 { throw new LogicException(); }
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q): Api\AddonContextSnapshotResultV1 { throw new LogicException(); }
};
$runtime = new class($school) implements Api\AddonAssessmentWorkflowRuntimeContextV1 {
    use \PcCompatiblePublicationRuntime;
    public int $snapshots = 0;
    public function __construct(private Api\AddonContextGatewayV1 $school) {}
    public function contexts(): Api\AddonContextGatewayV1 { return $this->school; }
    public function snapshot(): Api\AddonRuntimeSnapshotV1 {
        ++$this->snapshots;
        return new Api\AddonRuntimeSnapshotV1('oj-physical-computing',OJ_PHYSICAL_COMPUTING_VERSION,'^2.0','2.17.1','^1.16','1.16.0','accepted','','catalog',[],'workspace');
    }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
};
Plugin::connect($runtime);
$wpdb = new SqliteWpdb();
$wpdb->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true); // wpdb returns numeric columns as strings.
$store = Module::store();
$testUserId = 10;
$teach = Api\AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach');
$learn = Api\AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn');
$testCapabilities = [$teach => true];
$run = static fn (array $q = []) => LearningWorkspace::query($q + ['scope'=>'assessments','actor_id'=>get_current_user_id(),
    'teacher'=>get_current_user_id() === 10,'group_ids'=>[7],'ref'=>'','offset'=>0,'limit'=>200]);
$deploy = static fn ($group, $teacher, $state) => $store->insert('deployment',
    ['group_id'=>$group,'teacher_id'=>$teacher,'owner_id'=>$teacher,'state'=>$state,'title'=>"Lab $group $teacher $state"], [])['id'];
$review = static fn ($score) => ['criteria'=>[['label'=>'A','score'=>$score,'maxScore'=>8],
    ['label'=>'B','score'=>0,'maxScore'=>2]],'totalScore'=>$score,'feedback'=>'APPROVED','feedbackApproved'=>true,'reviewerId'=>10,'confirmedAt'=>'PRIVATE'];
$submit = static fn ($dep, $student, $state, $meta = []) => $store->insert('submission', $meta + [
    'parent_id'=>$dep,'group_id'=>7,'teacher_id'=>10,'owner_id'=>$student,'state'=>$state,'score'=>99
], ['project'=>['source'=>'PRIVATE'],'objective'=>[],'explanation'=>'PRIVATE','review'=>$review(6.5),'publishedReview'=>$review(0)]);
$a = $deploy(7, 10, 'open');
$b = $deploy(7, 10, 'closed');
$c = $deploy(8, 10, 'open');
$other = $deploy(7, 11, 'open');
$deploy(7, 10, 'draft');
$deploy(9, 10, 'open');
$ref = static fn ($id) => "physical.deployment:$id";
$submit($a, 20, 'released');
$new = $submit($a, 20, 'reconfirmed');
$submit($b, 20, 'confirmed');
$submit($a, 21, 'submitted');
$submit($c, 21, 'released', ['group_id'=>8]);
$submit($a, 999, 'released', ['teacher_id'=>11]);
$q = ['group_ids'=>[9,8,7,7]];
$rows = $run($q);
verify(array_column($rows,'ref') === array_map($ref, [$b,$a,$b,$a,$c])
    && array_column($rows,'student_id') === [20,20,21,21,21], 'Group, member, descending deployment order and teacher ownership');
verify(array_column($rows,'state') === ['confirmed','confirmed','not_submitted','submitted','published'], 'Teacher visibility');
foreach ([0,1,4] as $i) {
    verify($rows[$i]['score'] === 6.5 && $rows[$i]['max_score'] === 10 && $rows[$i]['rubric'] === [
        ['label'=>'A','score'=>6.5,'max_score'=>8], ['label'=>'B','score'=>0,'max_score'=>2]], 'Exact rubric projection');
}
foreach (range(0,6) as $offset) {
    foreach ([1,2,3,8] as $limit) {
        verify($run(['offset'=>$offset,'limit'=>$limit] + $q) === array_slice($rows,$offset,$limit), 'Partial member and cross-group page');
    }
}
$wpdb->queries = [];
$run(['offset'=>1,'limit'=>2]);
$pickSql = array_values(array_filter($wpdb->queries, static fn ($sql) => str_contains($sql,'SELECT r.id,r.owner_id')))[0];
$picked = $wpdb->pdo->query($pickSql)->fetchAll(PDO::FETCH_ASSOC);
verify(array_column($picked,'id') === [(string) $new['id']], 'Ragged page requests (a,20) and (b,21), not their cross product');
$choices = $run(['scope'=>'choices'] + $q);
verify(array_column($choices,'ref') === array_map($ref, [$b,$a,$c]) && !isset($choices[0]['student_id'])
    && $run(['scope'=>'resolve','ref'=>$ref($a)]) === [$choices[1]], 'Choices and exact resolve have no evidence');

$testUserId = 20;
$testCapabilities = [$learn => true];
$self = $run();
verify(array_column($self,'ref') === array_map($ref, [$other,$b,$a]) && array_column($self,'student_id') === [20,20,20]
    && array_column($self,'state') === ['not_submitted','submitted','published']
    && !array_intersect(['score','max_score','rubric'],array_keys($self[1])) && $self[2]['score'] === 0.0
    && $self[2]['rubric'][0]['score'] === 0 && !str_contains(json_encode($self),'PRIVATE'), 'Learner sees own previous public zero; private confirmation hidden');
$school->calls = [];
$school->denyParticipationAt = 2;
$wpdb->queries = [];
verify($run() === [] && array_count_values($school->calls)['participate group:7'] === 2 && !str_contains(implode(' ', $wpdb->queries),'grade_review'),
    'Loss of live participation after discovery suppresses the whole page before reviews are read');
$school->denyParticipationAt = 0;
$duringReview = static fn (callable $change) => static function ($sql) use ($change) {
    if (str_contains($sql, 'AS grade_review')) { $change(); }
};
$wpdb->beforeQuery = $duringReview(static function () use ($school) { $school->members[7] = [21]; });
verify($run() === [] && $school->members[7] === [21], 'Live participation lost during evidence read overrides stale listing at final check');
$wpdb->beforeQuery = null;
verify(!$run() && !$run(['scope'=>'resolve','ref'=>$ref($a)]), 'Stale listed membership cannot authorize on reopen');
$school->members[7] = [20,21];
$wpdb->beforeQuery = $duringReview(static function () use ($school) { $school->listed = []; });
verify(!$run() && !$school->listed, 'Losing the learning listing also denies, even when participate would still pass');
$school->listed = [7];
$wpdb->beforeQuery = static function ($sql) use ($wpdb,$a) {
    if (str_contains($sql,'SELECT r.id,r.owner_id')) {
        $wpdb->pdo->exec("UPDATE wp_oj_physical_computing_pc_records SET group_id=9 WHERE id=$a");
    }
};
$wpdb->queries = [];
verify(!$run() && !str_contains(implode(' ', $wpdb->queries),'grade_review'), 'An allowed page group cannot authorize a different parent deployment target');
$wpdb->pdo->exec("UPDATE wp_oj_physical_computing_pc_records SET group_id=7 WHERE id=$a");
$wpdb->beforeQuery = static function ($sql) use ($school) {
    if (str_contains($sql,'SELECT r.id,r.owner_id')) { $school->members[7] = [21]; }
};
verify(!$run(['ref'=>$ref($other)]) && $school->members[7] === [21], 'A page containing only missing submissions still requires current participation');
$school->members[7] = [20,21];
$wpdb->beforeQuery = $duringReview(static function () { $GLOBALS['testUserId'] = 21; });
verify(!$run() && $testUserId === 21, 'Another authorized learner must not inherit the first actor snapshot');
$wpdb->beforeQuery = $duringReview(static function () { $GLOBALS['testCapabilities'] = []; });
$testUserId = 20;
verify(!$run() && !$testCapabilities, 'Learner role revoked during review');
$wpdb->beforeQuery = null;
$testUserId = 10;
$testCapabilities = [$teach => true];
$submit($b, 21, 'confirmed');
$bad = $submit($b, 21, 'released', ['teacher_id'=>11]);
$wpdb->queries = [];
verify($run(['ref'=>$ref($b)]) === [] && !str_contains(implode(' ',$wpdb->queries),'grade_review'),
    'Do not fall back to missing or older evidence on submission ownership denial');
verify($run(['offset'=>1,'limit'=>2]) === [], 'Denied page is not a partial page');
verify($run(['offset'=>0,'limit'=>2]) === array_slice($rows,0,2), 'Off-page ownership mismatch cannot poison page');
$table = 'wp_oj_physical_computing_pc_records';
$wpdb->pdo->exec("UPDATE $table SET teacher_id=10,group_id=9 WHERE id={$bad['id']}");
verify(!$run(['ref'=>$ref($b)]), 'Even an owned submission requires management of its own target');
$wpdb->pdo->exec("UPDATE $table SET group_id=0,class_id=3 WHERE id={$bad['id']}");
verify(count($run(['ref'=>$ref($b)])) === 2, 'Legacy submission uses managed class when it has no group');
foreach (['manage class:3','manage group:7','report group:7'] as $revoked) {
    $wpdb->beforeQuery = $duringReview(static function () use ($school,$revoked) { $school->denied = [$revoked]; });
    verify(!$run($q) && $school->denied === [$revoked], 'Whole multi-group page denied on final loss of ' . $revoked);
    $school->denied = [];
}
$wpdb->beforeQuery = $duringReview(static function () { $GLOBALS['testCapabilities'] = []; });
verify(!$run($q) && !$testCapabilities, 'Teacher role revoked during review');
$testCapabilities = [$teach=>true];
$wpdb->beforeQuery = $duringReview(static function () use ($school) { $school->rosterRevision = 'r2'; });
throws(fn () => $run($q), RuntimeException::class, 'A stale teacher roster must not be returned');
verify($school->rosterRevision === 'r2', 'Roster changed during the evidence read');
$school->rosterRevision = 'r1';
$wpdb->beforeQuery = null;
$wpdb->pdo->exec("UPDATE $table SET class_id=4 WHERE id={$bad['id']}");
verify(!$run(['ref'=>$ref($b)]), 'Legacy submission class denial');
$testUserId = 21;
$testCapabilities = [$learn => true];
verify($run(['ref'=>$ref($b)])[0]['state'] === 'published', 'Student participation targets parent deployment, not submission class');
$testUserId = 10;
$testCapabilities = [$teach => true];
$released = Module::service()->release($new['id'], ['revision'=>$new['revision'],'confirmed'=>true]);
$testUserId = 20;
$testCapabilities = [$learn => true];
$detail = Module::service()->submission($released['id'], false);
$public = $run(['ref'=>$ref($a)])[0];
verify($public['state'] === 'published' && $public['score'] === (float) $detail['data']['review']['totalScore']
    && $public['score'] === 6.5 && array_column($public['rubric'],'score') === array_column($detail['data']['review']['criteria'],'score'),
    'Republication switches learner grade and rubric together to the detail view review');
$submit($a, 20, 'submitted');
$unreviewed = $run(['ref'=>$ref($a)])[0];
verify($unreviewed['state'] === 'submitted' && !array_intersect(['score','max_score','rubric'],array_keys($unreviewed)),
    'Newer unreviewed submission supersedes an older release');
$testUserId = 10;
$testCapabilities = [$teach => true];

// Sparse and dense runs use the same one-deployment shape as the SQL load audit.
$perf = $deploy(7, 10, 'open');
$perfReviewed = $submit($perf, 20, 'released');
foreach (['sparse','dense'] as $mode) {
    if ($mode === 'dense') {
        foreach (range(21,224) as $student) { $submit($perf, $student, 'reconfirmed'); }
    }
    foreach ([1,10,40,205] as $n) {
        $school->members[7] = range(20,19+$n);
        $wpdb->queries = [];
        $school->calls = [];
        $testCapabilityChecks = $runtime->snapshots = 0;
        $page = $run(['ref'=>$ref($perf),'limit'=>$n]);
        $queries = $wpdb->queries;
        verify(array_column($page,'student_id') === array_slice($school->members[7],0,200)
            && count(array_column($page,'score')) === ($mode === 'dense' ? count($page) : 1), 'Returned authorized keys, including 200-row cap');
        verify(count($queries) === 4 && !preg_match('/SELECT \*|project|objective/i',implode(' ',$queries)), 'Bounded SELECTs, no full submission payload');
        $rosterPages = (int) ceil(count($page) / 50);
        verify(array_count_values($school->calls) === ['manage group:7'=>3,'report group:7'=>$rosterPages+1,'roster group:7'=>$rosterPages+1]
            && $testCapabilityChecks === 6 && $runtime->snapshots === $rosterPages+8, 'Teacher authority is independent of submitted rows; only roster pagination adds calls');
        $projection = json_decode($wpdb->pdo->query($queries[3])->fetch(PDO::FETCH_ASSOC)['grade_review'], true, 64, JSON_THROW_ON_ERROR);
        verify(count($projection) === 2 && isset($projection['totalScore'],$projection['criteria']), 'SQL projects the selected grade without feedback or source data');
        $plan = $wpdb->pdo->query('EXPLAIN QUERY PLAN ' . $queries[2])->fetchAll(PDO::FETCH_ASSOC);
        verify(str_contains(implode(' ',array_column($plan,'detail')), 'pc_personal'), 'SQLite uses deployment/student latest index');
        printf("%s: %d students, %d rows, %d SELECTs, %d context/roster calls, %d capability checks\n",
            $mode, $n, count($page), count($queries), count($school->calls), $testCapabilityChecks);
    }
}
$school->members[7] = [20,21];
$school->members[12] = range(20,59);
foreach (['open','closed'] as $state) {
    $deployment = $deploy(12,10,$state);
    foreach ($school->members[12] as $student) { $submit($deployment,$student,'released',['group_id'=>12]); }
}
$school->calls = $wpdb->queries = [];
$testCapabilityChecks = 0;
$pairPage = $run(['group_ids'=>[12]]);
verify(count(array_column($pairPage,'score')) === 80 && count($wpdb->queries) === 4 && count($school->calls) === 7
    && $testCapabilityChecks === 6, 'Forty students across two reviewed deployments share the same page authority budget');
$school->listed = [7,8];
$school->members[8] = [20];
foreach (range(1,40) as $i) { $submit($deploy(8,10,'open'), 20, 'released', ['group_id'=>8]); }
$testCapabilities = [$learn=>true];
$testUserId = 20;
foreach ([1,10,40] as $limit) {
    $school->calls = $wpdb->queries = [];
    $testCapabilityChecks = $runtime->snapshots = 0;
    $page = $run(['group_ids'=>[8],'limit'=>$limit]);
    verify(count($page) === $limit && count(array_column($page,'score')) === $limit && count($wpdb->queries) === 4
        && array_count_values($school->calls) === ['learning'=>3,'participate group:8'=>3]
        && $testCapabilityChecks === 6 && $runtime->snapshots === 8, 'Learner authority independent of submitted deployments');
    printf("learner: %d deployments, %d SELECTs, %d context calls, %d capability checks\n",
        $limit, count($wpdb->queries), count($school->calls), $testCapabilityChecks);
}
$testCapabilities = [$teach=>true];
$testUserId = 10;
foreach (['SELECT COUNT(*)','ORDER BY id DESC LIMIT','SELECT r.id,r.owner_id','AS grade_review'] as $needle) {
    foreach ([false,true] as $throws) {
        $wpdb->fail = $needle;
        $wpdb->beforeQuery = static function ($sql) use ($throws,$needle) {
            if ($throws && str_contains($sql,$needle)) { throw new PDOException('PRIVATE'); }
        };
        try { $run(['ref'=>$ref($perf)]); throw new LogicException('Expected failure'); }
        catch (RuntimeException $e) {
            verify($e->getMessage() === '학습 작업공간 자료를 조회하지 못했습니다.' && !$e->getPrevious(), 'Storage failure redacted: ' . $needle);
        } finally { $wpdb->fail = $wpdb->beforeQuery = null; }
    }
}
$wpdb->beforeQuery = static function ($sql) use ($wpdb,$perfReviewed,$table) {
    if (str_contains($sql,'AS grade_review')) { $wpdb->pdo->exec("UPDATE $table SET revision=revision+1 WHERE id={$perfReviewed['id']}"); }
};
throws(fn () => $run(['ref'=>$ref($perf)]), RuntimeException::class, 'A changed review cannot be paired with an authorized old revision');
$wpdb->beforeQuery=null;
$school->members[7]=range(20,79);
$school->rosterRevision='r1';
$design=Module::service()->save(['sheet'=>['exercise'=>fixtureExercise(),'rubric'=>[
    ['id'=>'execution','label'=>'검사','description'=>'동작','maxScore'=>60,'type'=>'execution'],
    ['id'=>'reasoning','label'=>'설명','maxScore'=>40,'type'=>'teacher']]]]);
$validated=Module::service()->validate($design['id'],['revision'=>$design['revision']]);
$selection=['revision'=>$validated['revision'],'groupId'=>7];
$preview=Module::distributionPreview($design['id'],$selection);
verify(strlen($preview['confirmationKey'])===32 && $preview===['groupId'=>7,'title'=>'Group','students'=>60,'contextRevision'=>'v1','rosterRevision'=>'r1','confirmationKey'=>$preview['confirmationKey']],'Preview counts every authorized roster page for one group');
$confirm=$selection+['confirmed'=>true]+$preview;
$school->rosterRevision='r2';
throws(fn()=>Module::confirmDistribution($design['id'],$confirm), DomainException::class,'Roster revision changed since preview');
$school->rosterRevision='r1';
$school->denied=['manage group:7'];
throws(fn()=>Module::confirmDistribution($design['id'],$confirm), DomainException::class,'Revoked teacher cannot confirm a preview');
$school->denied=[];
$original=Module::confirmDistribution($design['id'],$confirm);
verify($original['group_id']===7,'Confirmed deployment uses the reviewed group');
$share=\OjPhysicalComputing\Assessment\AssessmentShare::register([])['oj-physical-sheet'];
$source=$share['from_workspace'](10,'physical.deployment:'.$original['id']);
$package=$share['export'](10,$source);
$copy=$share['import'](10,$package['definition'],$package['files']);
$key=$share['to_workspace'](10,$copy);
$lookup=['scope'=>'resolve','ref'=>$key];
verify($run($lookup)[0]['url']===$copy['url'],'Restored class activity opens its own new private sheet');
$testUserId=20;$testCapabilities=[$learn=>true];
verify($run($lookup)===[],'Undeployed sheet is private');
$testUserId=10;$testCapabilities=[$teach=>true];
$v=Module::service()->validate((int)$copy['ref'],['revision'=>1]);
$d=Module::service()->distribute((int)$copy['ref'],['revision'=>$v['revision'],'groupId'=>7,'confirmed'=>true]);
$testUserId=20;$testCapabilities=[$learn=>true];
$play=$run($lookup);
verify(count($play)===1 && $play[0]['ref']===$key && str_ends_with($play[0]['url'],'='.$d['id']),'Only a new matching physical deployment resolves');
verify($run($lookup+['group_ids'=>[8]])===[],'Another group cannot resolve the restored sheet');
echo "[workspace-gradebook] $testChecks checks passed\n";
