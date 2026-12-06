<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{HttpRequest, RouteDefinition, RouteMatch};
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupWorkspaceAssessments;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\{WorkspaceAssessmentView, Console\GroupReportPageHandler};
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionRejudgeControlRenderer;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use OJAI\Dashboard\Database\Foundation\Schema_Catalog;
use OJAI\Dashboard\Platform\Learning_Workspace;
use OJAI\Dashboard\Security\Addon_Capabilities as Caps;
use OJAI\Dashboard\Security\Policy\{Access_Policy_Decision, Access_Policy_Request, Context_Authorization_Result};
use OJAI\Dashboard\Security\Policy\Port\Access_Policy_Port_Interface;

if (PHP_SAPI !== 'cli') { exit(2); }
$plugins = dirname(__DIR__, 2);
ob_start();
require $plugins.'/oj-integration-rebuild/oj-platform/tests/Unit/group-workspace-routes.php';
(static function ($plugins, $argv) { require $plugins.'/oj-ai-dashboard/tests/integration/assignment-report.php'; })($plugins, []);
ob_end_clean();
$n = (int)($argv[1] ?? 31);
if (!in_array($n, [31,40,51], true)) { throw new InvalidArgumentException('Expected 31, 40 or 51 learners'); }
$wpdb = new Assignment_Report_SQLite();
$driver = 'SQLite';
if (getenv('OJ_MATRIX_PORT')) {
    // Only a fresh database: CREATE (without IF NOT EXISTS) must succeed before any schema/seed writes.
    $port = filter_var(getenv('OJ_MATRIX_PORT'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1025,'max_range'=>65535]]);
    $pass = getenv('OJ_MATRIX_PASS');
    if (!$port || !preg_match('/^[a-f0-9]{48}$/D', $pass)) { throw new RuntimeException('Invalid disposable database'); }
    $pdo = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", 'root', $pass);
    $pdo->exec('CREATE DATABASE oj_matrix_fixture CHARACTER SET utf8mb4');
    $pdo->exec('USE oj_matrix_fixture');
    $driver = $pdo->query('SELECT VERSION()')->fetchColumn();
    $strict = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    // Only the read-side relationships are seeded; unrelated authoring/job parents are not generated.
    $pdo->exec('SET SESSION foreign_key_checks=0');
    $pdo->exec("SET SESSION sql_mode=''");
    foreach ((new Schema_Catalog())->tables() as $table) { $pdo->exec($table->create_sql()); }
    $pdo->exec('CREATE TABLE wp_fixture_options (option_name VARCHAR(191) PRIMARY KEY, option_value TEXT NOT NULL)');
    $wpdb->pdo = $pdo;
}
$repository->managers[7] = [3];
$members = range(1001, 1000 + $n);
$repository->members[7] = array_fill_keys($members, 'active');
foreach ($members as $sid) { $directory->items[$sid] = new UserIdentity($sid, 'test'.$sid, '', '학생'.$sid); }
$accounts->id = $GLOBALS['g4_note_revision_rest_actor'] = 3;
Learning_Workspace::connect(new class implements Access_Policy_Port_Interface {
    public function authorize(Access_Policy_Request $r): Access_Policy_Decision {
        $c = $r->context();
        $teacher = $r->actor_user_id() === 3 && $c->operation() === 'report' && $r->required_capabilities() === [Caps::VIEW_REPORTS];
        $self = $r->actor_user_id() === 1001 && $c->learner_user_id() === 1001 && $c->operation() === 'participate'
            && $r->required_capabilities() === [Caps::PARTICIPATE];
        return ($teacher || $self) && $c->type() === 'group' && $c->id() === 'group:7'
            ? Access_Policy_Decision::allowed($r->correlation_id(), Context_Authorization_Result::allowed('group','group:7','active','r7',$teacher?'owner':'member'))
            : Access_Policy_Decision::denied(403,'denied',$r->correlation_id());
    }
});
$id = static fn(int $i) => str_pad((string)$i, 26, '0', STR_PAD_LEFT);
$scope = ['context_type'=>'group','context_id'=>'group:7','context_revision'=>'r7'];
$wpdb->pdo->beginTransaction();
foreach ([1,2] as $a) {
    $pub = $id(20+$a);
    $pubHash = hash('sha256', $pub);
    $wpdb->insert('oj_ai_worksheets', ['id'=>$a,'public_id'=>$id(10+$a)]);
    $wpdb->insert('oj_ai_worksheet_publications', ['id'=>$a,'worksheet_id'=>$a,'worksheet_revision_id'=>$a,
        'public_id'=>$pub,'publication_hash'=>$pubHash,'state'=>'active'] + json_pair('grading_schema', ['payload'=>[
            'bindings'=>[['criterion_id'=>'c','label'=>'교사 전용 기준']],'rubric'=>['total_points'=>100]]] ));
    $wpdb->insert('oj_ai_assignments', ['id'=>$a,'public_id'=>$id($a),'worksheet_publication_public_id'=>$pub,
        'publication_hash'=>$pubHash,'title_snapshot'=>'활동지 '.$a,'state'=>'closed'] + $scope);
    foreach ($members as $i=>$sid) {
        $pk = $a*100+$i;
        $revision = $id(1000+$pk);
        $review = $id(2000+$pk);
        $hash = hash('sha256', $revision);
        $vhash = hash('sha256', $review);
        $score = ($i + 37*($a-1)) % 101;
        $wpdb->insert('oj_ai_assignment_targets', ['id'=>$pk,'public_id'=>$id(3000+$pk),'assignment_id'=>$a,'learner_user_id'=>$sid,
            'state'=>'active','target_type'=>'group','target_context_id'=>'group:7','target_context_revision'=>'r7']);
        $wpdb->insert('oj_ai_submissions', ['id'=>$pk,'public_id'=>$id(4000+$pk),'assignment_id'=>$a,'learner_user_id'=>$sid,
            'state'=>'submitted','official_revision_public_id'=>$revision,'official_review_public_id'=>$review,'official_review_hash'=>$vhash]);
        $wpdb->insert('oj_ai_submission_revisions', ['id'=>$pk,'submission_id'=>$pk,'public_id'=>$revision,'content_hash'=>$hash]);
        $wpdb->insert('oj_ai_submission_evaluations', ['id'=>$pk,'public_id'=>$id(5000+$pk),'idempotency_key'=>hash('sha256','job'.$pk),
            'submission_revision_public_id'=>$revision,'submission_revision_hash'=>$hash,'state'=>'reviewed']);
        $wpdb->insert('oj_ai_submission_evaluation_reviews', ['id'=>$pk,'submission_evaluation_id'=>$pk,'public_id'=>$review,
            'content_hash'=>$vhash,'decision'=>'accepted','official_score'=>$score] + json_pair('score_overrides', [
                'items'=>[['criterion_id'=>'c','official_points'=>$score,'maximum_points'=>100]]]));
    }
}
$wpdb->pdo->commit();
if (isset($strict)) {
    $pdo->exec('SET SESSION sql_mode='.$pdo->quote($strict));
    $pdo->exec('SET SESSION foreign_key_checks=1');
}
$releaseCount = fn() => (int)$wpdb->pdo->query('SELECT COUNT(*) FROM oj_ai_submission_release_revisions')->fetchColumn();
ensure_record($releaseCount() === 0, 'Unexpected release before read');
// The bridge replaces provider discovery only. The core controls offsets and the worksheet provider executes the SQL.
$bridge = new class implements WorkspaceCatalog {
    public bool $legacy = false;
    public array $calls = [], $lastRows = [];
    public function providers(bool $teacher, bool $assessmentsOnly = false): array { return ['oj-ai-dashboard'=>'AI 활동지']; }
    public function query(string $provider, array $q, ?int &$sourceCount = null): array {
        ensure_record($provider === 'oj-ai-dashboard', 'Wrong provider');
        if ($this->legacy) { $q['limit'] = min(25, $q['limit']); }
        $this->lastRows = Learning_Workspace::query($q);
        $sourceCount = count($this->lastRows);
        $this->calls[] = [$q['offset'],$q['limit'],$sourceCount];
        return $this->lastRows;
    }
};
$feed = new GroupWorkspaceAssessments($bridge,$service,$flags,$directory,$clock,$accounts);
$view = new WorkspaceAssessmentView($feed);
$handler = new GroupReportPageHandler($pages,$accounts,$service,new class implements SubmissionRejudgeControlRenderer {
    public function render(string $returnPath): string { return ''; }
},$html,$view);
$route = static function (array $query=[], string $name='gradebook') use ($handler) {
    $path = '/oj-console/groups/7/'.$name;
    $route = RouteDefinition::fromArray(['name'=>'console.groups.'.$name,'owner_module'=>'groups','feature_key'=>'groups',
        'path'=>$path,'area'=>'console','methods'=>['GET'],'authentication'=>'authenticated','response_type'=>'html']);
    return $handler->handle(new RouteMatch($route,['group_id'=>'7']),new HttpRequest('GET',$path,$query));
};
$out = ['size'=>$n,'db'=>$driver,'pages'=>[],'reads'=>[],'server_reads'=>[]];
$bridge->legacy = true;
$legacy = $route()->body();
ensure_record(substr_count($legacy,'id="assessment-record-') === 25 && !str_contains($legacy,'활동지 2'), 'Legacy control did not reproduce truncation');
if ($n === 31) {
    $tail = $route(['matrix_students'=>1])->body();
    ensure_record(substr_count($tail,'평가 대상 기록 없음') === 6 && !str_contains($tail,'활동지 2'), 'Expected six holes and one missing column');
}
$bridge->legacy = false;
$batches = $n*2 > 100 ? [[0,100,100],[100,100,$n*2-100]] : [[0,100,$n*2]];
$serverSelects = fn() => isset($pdo) ? (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1] : null;
for ($p=0; $p<(int)ceil($n/20); ++$p) {
    $bridge->calls = [];
    $before = $wpdb->selects;
    $start = $serverSelects();
    $r = $route(['matrix_students'=>$p]);
    $server = $serverSelects();
    ensure_record($r->status() === 200 && $bridge->calls === $batches, 'Unexpected matrix paging: '.json_encode($bridge->calls));
    $reads = $wpdb->selects - $before;
    ensure_record($reads === count($batches) && ($start === null || $server-$start === $reads), 'Unexpected worksheet SELECT count');
    $body = $r->body();
    ensure_record(substr_count($body,'id="assessment-record-') === 2*$n && !str_contains($body,'평가 대상 기록 없음'), 'Incomplete group gradebook');
    $doc = new DOMDocument();
    $doc->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$body.'</body></html>',LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $visible = $xpath->query('//*[@id="assessment-matrix"]//tbody/tr');
    ensure_record($visible->length === min(20,$n-$p*20), 'Incorrect roster window');
    foreach ($visible as $j=>$tr) {
        $i = $p*20+$j;
        $cells = $xpath->query('td',$tr);
        ensure_record($xpath->evaluate('string(th)', $tr) === '학생'.(1001+$i) && $cells->length === 2,'Roster or activity drift');
        foreach ($cells as $a=>$cell) {
            ensure_record($cell->firstChild->textContent === '확정 · 비공개 · '.($i+37*$a).'/100점', 'Incorrect private score');
        }
    }
    $out['reads'][] = $reads;
    if ($start !== null) { $out['server_reads'][] = $server-$start; }
    $out['pages'][] = $body;
}
$before = $wpdb->selects;
$out['size40'] = $route(['matrix_size'=>40])->body();
ensure_record($wpdb->selects-$before === count($batches) && str_contains($out['size40'],'활성 학생 1~'.min($n,40).'/'.$n.'명'), 'Larger roster window changed worksheet read count or displayed range');
$before = $wpdb->selects;
$status = $feed->submissions(3,7,0,25);
ensure_record(count($status['rows']) === 25 && $status['more'] && !$status['warnings'], 'Status page changed');
ensure_record(count($bridge->lastRows) === 26 && $wpdb->selects === $before+1, 'Status did not use a single bounded read');
foreach ($bridge->lastRows as $row) {
    ensure_record(!array_intersect(['score','max_score','rubric','metrics'],array_keys($row)), 'Private field in worksheet status projection');
}
foreach ($status['rows'] as $row) {
    ensure_record(!array_intersect(['score','max','rubric','metrics','url','state'],array_keys($row)), 'Private status DTO');
}
$out['status'] = $view->submissionStatus($status,0,'/oj-console/groups/7/submissions');
$accounts->id = $GLOBALS['g4_note_revision_rest_actor'] = 1001;
$mine = $feed->page(1001,false,7,0,25);
ensure_record(count($mine['rows']) === 2 && !$mine['warnings'], 'Student did not get precisely two activities');
foreach ($bridge->lastRows as $row) {
    ensure_record($row['student_id'] === 1001 && $row['state'] === 'submitted'
        && !array_intersect(['score','max_score','rubric','metrics'],array_keys($row)), 'Private field in student provider row');
}
foreach ($mine['rows'] as $row) {
    ensure_record($row['student_id'] === 1001 && $row['state'] === 'submitted' && $row['score'] === '' && $row['max'] === ''
        && $row['rubric'] === '' && $row['metrics'] === '', 'Private field in student feed');
}
$out['student'] = $view->report($mine,false,0,'/groups/7');
$before = $wpdb->selects;
foreach ([[],['assessment_excel'=>1]] as $q) { ensure_record($route($q)->status() === 403, 'Teacher route available to learner'); }
ensure_record($wpdb->selects === $before && $releaseCount() === 0, 'Denied read queried grades or published a release');
echo json_encode(in_array('--html',$argv,true) ? $out : ['db'=>$driver,'students'=>$n,'records'=>$n*2,'worksheet_selects'=>$out['reads'],
    'server_com_select'=>$out['server_reads'],'status_records'=>count($status['rows']),'legacy_records'=>25,
    'learner_records'=>2,'release_count'=>0],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
