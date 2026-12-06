<?php
declare(strict_types=1);

// Isolated real native SQL/REST/Roster and common workflow service; SDK authorization/AI are explicit fixtures.
$project = dirname(__DIR__, 3);
require __DIR__ . '/socratic-clock.inc.php';
require __DIR__ . '/socratic-roster.php';
require $project . '/oj-essay-interview/tests/support/WorkflowJourney.php';
foreach (['WorkflowSource', 'WorkflowCommands'] as $file) {
    require_once $project . '/oj-essay-interview/src/' . $file . '.php';
}
use OJ\EssayInterview\{Deployment, Grading, Rest, Store, WorkflowSource};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{SourceRegistry, WorkflowService};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress\WordPressWorkflowRepository;
use CodingPanda\OjPlatform\Kernel\Addon\AddonAssessmentWorkflowGateway;

function get_userdata(int $id): object|false {
    global $wpdb;
    return (object) ['display_name' => $wpdb->get_var('SELECT display_name FROM wp_users WHERE ID=' . $id) ?: '학생 ' . $id];
}
final class WP_REST_Request {
    public function __construct(private array $url, private array $body, private array $query) {}
    public function get_url_params(): array { return $this->url; }
    public function get_json_params(): array { return $this->body; }
    public function get_param(string $name): mixed { return $this->query[$name] ?? null; }
}
function register_rest_route(string $namespace, string $path, array $endpoint): void {
    $GLOBALS['essayEndpoints'][] = [$endpoint['methods'], '~^' . $path . '$~D', $endpoint['callback']];
}
$actor = 1; $admin = true; $workflowLearner = true;
$id = deployed(1, '같은 평가의 최신 학생과 재응시 이력', $rubric, 3, [6, 7, 8]);
$originalTarget = (int) Store::row($id, 6)['target_id'];
$wpdb->update('wp_oj_essay_targets', ['context_type' => 'group', 'context_id' => 'group:31', 'label' => '참여 학급'], ['id' => $originalTarget]);
$wpdb->db->exec("INSERT OR REPLACE INTO wp_users(ID,user_login,display_name) VALUES(8,'third','세 번째 학생')");
function finishAttempt(int $assignment, int $student): void {
    global $wpdb;
    $row = Store::row($assignment, $student);
    if (is_wp_error($row)) { throw new RuntimeException($row->message); }
    $attempt = (int) $row['attempt'];
    $wpdb->update('wp_oj_essay_sessions', [
        'status' => 'graded', 'finished_at' => '2026-12-05 10:00:00',
        'transcript' => wp_json_encode([
            ['role' => 'assistant', 'text' => '어떤 조건을 비교했나요?', 'canonicalText' => 'PRIVATE QUESTION CANARY'],
            ['role' => 'student', 'text' => '학생 ' . $student . '의 ' . $attempt . '회차 고유 답변: 같은 시간에 온도를 비교했습니다.'],
        ]),
        'reflection' => '학생 ' . $student . '의 ' . $attempt . '회차 성찰',
    ], ['id' => (int) $row['id']]);
    $grade = Grading::save($assignment, 1, $student, [['score' => $student === 7 ? 0 : 8, 'reason' => '원래 저장된 확정 근거', 'strength' => '', 'rethink' => '', 'next' => '']], (int) $row['target_id'], null, false);
    if (is_wp_error($grade)) { throw new RuntimeException($grade->message); }
}
foreach ([6, 7, 8] as $student) { finishAttempt($id, $student); }
$retakeTargets = [];
for ($i = 0; $i < 3; ++$i) {
    $retake = Deployment::retake($id, 1, 6, ['closesAt' => '2030-12-31T23:00:00Z']);
    if (is_wp_error($retake)) { throw new RuntimeException($retake->message); }
    $retakeTargets[] = (int) Store::row($id, 6)['target_id'];
    finishAttempt($id, 6);
}

$sql = new EssayWorkflowSqliteDatabase(':memory:'); $sql->schema();
$registry = new SourceRegistry(); $registry->register('oj-essay-interview', [WorkflowSource::class, 'load']);
$ai = new class {
    public function destination(string $task): array { return ['task_key' => $task, 'provider_key' => 'local-test', 'model_key' => 'fixture', 'profile_fingerprint' => str_repeat('a', 64), 'profile_key' => 'test-only', 'routing_revision' => 1, 'role' => 'primary']; }
    public function routing(string $task): array { return $this->destination($task); }
    public function generate(string $task, array $source, ?callable $authorize = null): array {
        if ($authorize && $authorize($this->destination($task)) !== true) { throw new DomainException('Fixture destination denied', 403); }
        $output = $task === 'assessment_feedback'
            ? ['feedback' => '실제 제출 근거 피드백', 'strengths' => '확인한 강점', 'next' => '다음 학습', 'overall' => '근거에 따른 종합 의견']
            : ['body' => '실제 확정 문답 근거를 이용한 검증용 문서 초안'];
        return ['output' => $output, 'engine' => 'deterministic-test-boundary'];
    }
};
$service = new WorkflowService(new WordPressWorkflowRepository($sql), $registry, $ai);
$GLOBALS['essayPublicationGateway'] = new AddonAssessmentWorkflowGateway('oj-essay-interview', $service, ['script' => '/core/workspace.js', 'style' => '/core/workspace.css', 'pdfScript' => '/core/report-pdf.js']);
Rest::register();
require __DIR__ . '/socratic-provider.inc.php';
while (($line = fgets(STDIN)) !== false) {
    try {
        $q = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $actor = (int) ($q['actor'] ?? 1); $admin = $actor === 1; $result = Store::missing();
        preg_match('~\A/assignments/([1-9][0-9]*)~D', $q['path'], $clockScope);
        $GLOBALS['socraticUiClockAssignment'] = isset($clockScope[1]) ? (int) $clockScope[1] : 0;
        if ($q['path'] === '/fixture/socratic-provider') {
            $GLOBALS['socraticUiProviderSettled'] = !empty($q['body']['settled']);
            $GLOBALS['socraticUiSettledCriteria'] = $q['body']['settledCriteria'] ?? [];
            $result = ['calls'=>$GLOBALS['socraticUiProviderCalls']];
        } elseif ($q['path'] === '/fixture/clock.advance') {
            $aid = $q['body']['assignment'] ?? null; $seconds = $q['body']['seconds'] ?? null;
            if ($actor !== 1 || !is_int($aid) || $aid < 1 || !is_int($seconds) || $seconds < 0 || $seconds > 86400) { throw new RuntimeException('Invalid fixture clock request'); }
            $GLOBALS['socraticUiClockAssignment'] = $aid;
            $GLOBALS['socraticUiClockOffsets'][$aid] = ($GLOBALS['socraticUiClockOffsets'][$aid] ?? 0) + $seconds;
            $result = ['serverNow'=>\OJ\EssayInterview\time(),'offset'=>$GLOBALS['socraticUiClockOffsets'][$aid]];
        } elseif ($q['path'] === '/fixture/clock.state') {
            $aid = $q['body']['assignment'] ?? null; $sid = $q['body']['student'] ?? 6;
            if ($actor !== 1 || !is_int($aid) || $aid < 1 || !is_int($sid) || $sid < 1) { throw new RuntimeException('Invalid fixture clock scope'); }
            $result = $wpdb->get_row($wpdb->prepare('SELECT started_at,deadline_at FROM wp_oj_essay_sessions WHERE assignment_id=%d AND student_id=%d ORDER BY attempt DESC LIMIT 1',$aid,$sid), ARRAY_A);
        } elseif ($q['path'] === '/fixture/socratic-expire') {
            $aid=(int)$q['body']['assignment']; $sid=(int)($q['body']['student']??6);
            $deadline = $wpdb->get_var("SELECT deadline_at FROM wp_oj_essay_sessions WHERE assignment_id=$aid AND student_id=$sid ORDER BY attempt DESC LIMIT 1");
            if (!is_string($deadline)) { throw new RuntimeException('Missing fixture session deadline'); }
            $GLOBALS['socraticUiClockOffsets'][$aid] = max((int)($GLOBALS['socraticUiClockOffsets'][$aid] ?? 0), strtotime($deadline . ' UTC') - \time() + 121);
            $result=['ok'=>true];
        } elseif ($q['path'] === '/fixture/context') {
            $raw = $wpdb->get_col('SELECT student_id FROM wp_oj_essay_sessions WHERE target_id=' . end($retakeTargets));
            $result = ['assignment' => $id, 'originalTarget' => $originalTarget, 'retakeTargets' => $retakeTargets,
                'rawIds' => $raw, 'rawIdTypes' => array_map('get_debug_type', $raw), 'fixture' => $GLOBALS['essayActualRosterFixture']];
        } elseif ($q['path'] === '/fixture/roster-down') {
            $GLOBALS['essayFixtureRosterDown'] = !empty($q['body']['down']); $result = ['ok' => true];
        } elseif ($q['path'] === '/fixture/leave') {
            $GLOBALS['essayFixtureGroups']['group:31'] = [7, 8]; $result = ['ok' => true];
        } elseif ($q['path'] === '/fixture/members') {
            $members = $q['body']['members'] ?? [];
            foreach ($members as $member) { if (!is_int($member) || !in_array($member, [6, 7, 8], true)) { throw new RuntimeException('Invalid fixture member'); } }
            $GLOBALS['essayFixtureGroups']['group:31'] = $members; $result = ['ok' => true];
        } elseif ($q['path'] === '/fixture/new-retake') {
            $result = Deployment::retake($id, 1, 6, ['closesAt' => '2030-12-31T23:00:00Z']);
        } else {
            foreach ($GLOBALS['essayEndpoints'] as [$method, $pattern, $callback]) {
                if ($q['method'] === $method && preg_match($pattern, $q['path'], $matches)) {
                    $result = $callback(new WP_REST_Request($matches, $q['body'] ?? [], $q['query'] ?? [])); break;
                }
            }
        }
        $status = is_wp_error($result) ? $result->data['status'] : 200;
    } catch (Throwable $error) {
        $status = 500; $result = ['message' => $error->getMessage()]; fwrite(STDERR, (string) $error . "\n");
    }
    echo wp_json_encode(['status' => $status, 'body' => is_wp_error($result) ? ['message' => $result->message] : $result]) . "\n";
}
