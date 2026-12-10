<?php
declare(strict_types=1);

// Actual Store and SQLite; only the platform publication boundary is deterministic.
// No WordPress server, student production record or external AI is contacted.
const OJEI_STORE_FIXTURE_ONLY = true;
require __DIR__ . '/store.php';
require_once dirname(__DIR__) . '/src/WorkflowSource.php';
require_once dirname(__DIR__, 2) . '/oj-platform-judge0/src/AddonApi/V1/AddonContextAccessRequestV1.php';

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1;
use OJ\EssayInterview\{Store, WorkflowPublication};

$publicationDiagnosticLog = tempnam(sys_get_temp_dir(), 'essay-publication-log-');
if ($publicationDiagnosticLog === false) { throw new RuntimeException('Cannot isolate publication diagnostic log.'); }
$previousErrorLog = ini_get('error_log');
ini_set('error_log', $publicationDiagnosticLog);

final class ListingPublicationGateway implements AddonAssessmentWorkflowGatewayV1
{
    public array $results = [];
    public array $failures = [];
    public array $errors = [];
    public ?Throwable $globalFailure = null;
    public array $batches = [];
    public array $singles = [];
    public bool $batchUnavailable = false;

    public function deploymentSnapshot(int $actor, array $context): array { return []; }

    public function publishedResult(int $actor, array $context): array
    {
        $this->singles[] = $context;
        return $this->result($actor, $context, false);
    }

    public function publishedResults(int $actor, array $contexts): array
    {
        $this->batches[] = $contexts;
        if ($this->batchUnavailable) {
            throw new RuntimeException('PRIVATE_BATCH_DIAGNOSTIC');
        }
        return array_map(fn(array $context): array => $this->result($actor, $context, true), $contexts);
    }

    private function result(int $actor, array $context, bool $batch): array
    {
        if (($context['student'] ?? null) !== $actor || $actor !== 6) {
            throw new DomainException('PRIVATE_FOREIGN_STUDENT', 403);
        }
        $key = $context['evaluation'];
        if ($this->globalFailure !== null) { throw $this->globalFailure; }
        if (isset($this->errors[$key])) { throw $this->errors[$key]; }
        if (isset($this->failures[$key])) {
            throw new DomainException('PRIVATE_PUBLICATION_DIAGNOSTIC', $this->failures[$key]);
        }
        $result = $this->results[$key] ?? ['publicationManaged' => false, 'publication' => null, 'published' => false];
        // Core's single-result contract does not include a context projection.
        return $batch ? ['context' => $context] + $result : $result;
    }
}

final class ListingScopeGateway
{
    public bool $down = false;
    public bool $unavailableDecision = false;
    public array $denied = [];
    public array $inactive = [];

    public function authorize(CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1 $request): object
    {
        if ($this->down) { throw new RuntimeException('PRIVATE_SCOPE_DIAGNOSTIC', 503); }
        $key = $request->contextType() . ':' . $request->contextId();
        return new class(!$this->unavailableDecision && !in_array($key, $this->denied, true), in_array($key, $this->inactive, true), $this->unavailableDecision) {
            public function __construct(private bool $allowed, private bool $inactive, private bool $unavailable) {}
            public function isAllowed(): bool { return $this->allowed; }
            public function code(): string { return $this->unavailable ? 'addon_context_unavailable' : ($this->allowed ? '' : 'addon_context_denied'); }
            public function snapshot(): ?object
            {
                return $this->allowed ? new class($this->inactive) {
                    public function __construct(private bool $inactive) {}
                    public function lifecycleState(): string { return $this->inactive ? 'archived' : 'active'; }
                } : null;
            }
        };
    }
}

function listingContext(int $assignment): array
{
    return WorkflowPublication::context($assignment, (int) Store::row($assignment, 6)['target_id'], 6);
}

function indexedStudentListing(): array
{
    $result = Store::studentListing(6);
    check(!is_wp_error($result), 'Publication outages do not replace the entire assignment list with an error');
    return array_column($result, null, 'id');
}

function listingSession(int $assignment, string $status, bool $legacyPublished = false): void
{
    global $wpdb;
    $wpdb->update('wp_oj_essay_sessions', [
        'status' => $status,
        'published_at' => $legacyPublished ? '2026-12-03 10:00:00' : null,
        'published_grade' => $legacyPublished ? '{"total":9,"max":10,"private":"PRIVATE_LEGACY_GRADE"}' : null,
        'teacher_grade' => '{"total":10,"max":10,"private":"PRIVATE_TEACHER_GRADE"}',
        'grade' => '{"total":8,"max":10,"private":"PRIVATE_AI_PROPOSAL"}',
    ], ['assignment_id' => $assignment, 'student_id' => 6]);
}

$actor = 6; $admin = false; $workflowLearner = true;
$gateway = new ListingPublicationGateway();
$GLOBALS['essayPublicationGateway'] = $gateway;
$assigned = deployed(1, '시작 전 평가', $rubric, 3, [6]);
$active = deployed(1, '진행 중 평가', $rubric, 3, [6]);
$published = deployed(1, '중앙 공개 결과', $rubric, 3, [6]);
$revoked = deployed(1, '중앙 공개 철회', $rubric, 3, [6]);
$unmanaged = deployed(1, '명시적 기존 공개', $rubric, 3, [6]);
$failed = deployed(1, '확인할 수 없는 결과', $rubric, 3, [6]);
listingSession($active, 'active');
foreach ([$published, $revoked, $unmanaged, $failed] as $id) { listingSession($id, 'graded', true); }
$publishedContext = listingContext($published);
$revokedContext = listingContext($revoked);
$failedContext = listingContext($failed);
$wpdb->update('wp_oj_essay_sessions', ['transcript' => wp_json_encode([
    ['role' => 'assistant', 'text' => '무엇을 비교했나요?'],
    ['role' => 'student', 'text' => 'STUDENT_RESPONSE_MUST_STAY_OUT_OF_LOGS'],
])], ['assignment_id' => $failed, 'student_id' => 6]);
$gateway->results[$publishedContext['evaluation']] = ['publicationManaged' => true,
    'publication' => ['fields' => ['score'], 'score' => ['total' => 7, 'maximum' => 10]], 'published' => true];
$gateway->results[$revokedContext['evaluation']] = ['publicationManaged' => true, 'publication' => null, 'published' => false];

$normal = indexedStudentListing();
check($normal[$published]['published'] && !$normal[$revoked]['published'] && $normal[$unmanaged]['published'],
    'Successful central publication, managed revocation and explicitly unmanaged legacy state stay distinct');
check(!str_contains(serialize($normal), 'PRIVATE_'), 'Assignment summaries do not expose grade or publication internals');
check($normal[$published]['publicationStatus'] === 'available' && $normal[$revoked]['publicationStatus'] === 'available',
    'A successful query distinguishes a known unpublished result from an unavailable result');

$gateway->failures[$failedContext['evaluation']] = 503;
$partial = indexedStudentListing();
check(count($partial) === 6 && $partial[$published]['published'] && !$partial[$revoked]['published'],
    'One publication failure preserves all allowed assessments and the valid public and revoked results');
check($partial[$failed]['publicationStatus'] === 'unavailable' && !$partial[$failed]['published'],
    'The isolated failed result is explicitly unavailable and cannot revive legacy publication');
check(!str_contains(serialize($partial), 'PRIVATE_'), 'Partial failure does not expose old grades or internal exception text');

$detail = Store::session($failed, 6);
check(!is_wp_error($detail) && $detail['publicationStatus'] === 'unavailable' && $detail['grade'] === null
    && $detail['reveal'] === [] && $detail['commonPublication']['publicationManaged'] === true
    && $detail['commonPublication']['publication'] === null && $detail['commonPublication']['published'] === false,
    'An unavailable publication preserves the student session while withholding legacy grade and answers');
check(!str_contains(serialize($detail), 'PRIVATE_'), 'Degraded student detail never leaks proposals, teacher grades or legacy grades');
check($detail['messages'][1]['text'] === 'STUDENT_RESPONSE_MUST_STAY_OUT_OF_LOGS',
    'An unavailable publication preserves the student own submitted conversation');

unset($gateway->failures[$failedContext['evaluation']]);
$gateway->results[$failedContext['evaluation']] = ['publicationManaged' => true,
    'publication' => ['fields' => ['score'], 'score' => ['total' => 6, 'maximum' => 10]], 'published' => true];
$recovered = indexedStudentListing();
$detail = Store::session($failed, 6);
check($recovered[$failed]['publicationStatus'] === 'available' && $recovered[$failed]['published']
    && !is_wp_error($detail) && $detail['publicationStatus'] === 'available' && $detail['grade']['total'] === 6,
    'A later successful read removes the unavailable state and restores only the current central publication');

$gateway->batchUnavailable = true;
$gateway->batches = [];
$outage = indexedStudentListing();
check(count($outage) === 6 && $outage[$assigned]['status'] === 'assigned' && $outage[$active]['status'] === 'active',
    'A complete publication outage preserves startable and in-progress assignment cards');
check(array_unique(array_column($outage, 'publicationStatus')) === ['unavailable']
    && !in_array(true, array_column($outage, 'published'), true),
    'A complete outage marks every result unavailable instead of using old publication timestamps');
check(count($gateway->batches) <= 15, 'Degraded publication isolation has a bounded number of platform requests per page');
$gateway->batchUnavailable = false;

$unavailableRuntime = new ReflectionProperty(OJ\EssayInterview\Core\Plugin::class, 'runtime');
$savedRuntime = $unavailableRuntime->getValue();
$unavailableRuntime->setValue(null, null);
$withoutRuntime = indexedStudentListing();
check(count($withoutRuntime) === 6 && !in_array(true, array_column($withoutRuntime, 'published'), true)
    && count(array_filter($withoutRuntime, static fn(array $item): bool => $item['publicationStatus'] === 'unavailable')) === 6,
    'An unavailable platform runtime leaves allowed individual assessments visible without exposing old results');
$unavailableRuntime->setValue(null, $savedRuntime);

$activeContext = listingContext($active);
$activeAssignment = $wpdb->get_row('SELECT * FROM wp_oj_essay_assignments WHERE id=' . $active, ARRAY_A);
$activeSession = Store::row($active, 6);
$stopPolicy = Store::policy($activeAssignment);
$stopPolicy['dialoguePolicy'] = ['kind' => 'socratic', 'version' => 1];
$wpdb->update('wp_oj_essay_assignments', ['mode' => 'socratic', 'question_limit' => 0,
    'rubric' => wp_json_encode($stopPolicy), 'settings' => '{"engine":3}'], ['id' => $active]);
$wpdb->update('wp_oj_essay_sessions', ['status' => 'active', 'turn' => 1,
    'started_at' => gmdate('Y-m-d H:i:s'), 'transcript' => '[{"role":"assistant","text":"어떤 근거가 있나요?"}]'],
    ['assignment_id' => $active, 'student_id' => 6]);
$stopRow = static fn(): array => $wpdb->get_row('SELECT * FROM wp_oj_essay_sessions WHERE assignment_id=' . $active . ' AND student_id=6', ARRAY_A);
foreach (['평가 자료에 접근할 수 없습니다.', '사용할 수 없는 평가 자료입니다.', '평가 작업 권한이 없습니다.'] as $policyMessage) {
    $gateway->globalFailure = new DomainException($policyMessage);
    $policyList = Store::studentListing(6);
    $policySession = Store::session($active, 6);
    $beforeStop = $stopRow();
    $policyStop = Store::stop($active, 6, 1, 1, 'STUDENT_STOP_MUST_STAY_OUT_OF_LOGS');
    check(is_wp_error($policyList) && ($policyList->get_error_data()['status'] ?? null) === 403
        && is_wp_error($policySession) && ($policySession->get_error_data()['status'] ?? null) === 403
        && is_wp_error($policyStop) && ($policyStop->get_error_data()['status'] ?? null) === 403
        && $beforeStop === $stopRow(),
        'A platform policy rejection blocks list, session and stop without accepting an answer or changing the attempt');
}
foreach ([
    ['비밀번호를 변경한 뒤 평가를 이용해 주세요.','account_password_change_required',403,'/user-settings#account-password'],
    ['계정 기본 정보를 완료한 뒤 평가를 이용해 주세요.','account_profile_required',403,'/user-settings?mode=profile-completion'],
    ['계정 이용 상태를 확인해 주세요. 담당 교사나 관리자에게 문의해 주세요.','account_inactive',403,null],
    ['평가 기능 연결을 준비 중입니다. 잠시 후 다시 시도해 주세요.','catalog_not_ready',503,null],
] as [$message,$reason,$status,$action]) {
    $gateway->globalFailure=new DomainException($message,$status);
    $beforeStop=$stopRow();
    foreach([Store::studentListing(6),Store::session($active,6),Store::stop($active,6,1,1,'STUDENT_STOP_MUST_STAY_OUT_OF_LOGS')] as $error){
        check(is_wp_error($error)&&$error->get_error_code()==='essay_'.$reason&&$error->get_error_message()===$message
            &&($error->get_error_data()['status']??null)===$status&&($error->get_error_data()['reason']??null)===$reason
            &&($error->get_error_data()['action']['href']??null)===$action,'Fixed account policy remains denied and provides only its matching recovery action');
    }
    check($beforeStop===$stopRow(),'Account recovery guidance cannot accept an answer or modify native grading');
}
$gateway->globalFailure = null;
$gateway->failures[$activeContext['evaluation']] = 403;
$deniedCentral = indexedStudentListing();
$deniedDetail = Store::session($active, 6);
$beforeStop = $stopRow();
$deniedStop = Store::stop($active, 6, 1, 1, 'STUDENT_STOP_MUST_STAY_OUT_OF_LOGS');
check(count($deniedCentral) === 5 && !isset($deniedCentral[$active]) && $deniedCentral[$published]['published']
    && is_wp_error($deniedDetail) && ($deniedDetail->get_error_data()['status'] ?? null) === 403
    && is_wp_error($deniedStop) && ($deniedStop->get_error_data()['status'] ?? null) === 403
    && $beforeStop === $stopRow(),
    'A specific source permission rejection hides only that context and cannot mutate its denied stop transaction');
unset($gateway->failures[$activeContext['evaluation']]);
$gateway->errors[$activeContext['evaluation']] = new DomainException('공개 결과 저장 범위를 확인하세요.', 403);
$storedMismatch = indexedStudentListing();
$storedDetail = Store::session($active, 6);
check(count($storedMismatch) === 6 && $storedMismatch[$active]['publicationStatus'] === 'unavailable'
    && !$storedMismatch[$active]['published'] && !is_wp_error($storedDetail) && $storedDetail['grade'] === null,
    'A damaged stored publication context remains a safe unavailable result instead of revoking native participation');
$wpdb->update('wp_oj_essay_sessions', ['status' => 'graded'], ['assignment_id' => $active, 'student_id' => 6]);
foreach ([new DomainException('공개 결과 저장 범위를 확인하세요.', 403), new RuntimeException('PRIVATE_STORAGE_OUTAGE', 503)] as $storageError) {
    $gateway->errors[$activeContext['evaluation']] = $storageError;
    $beforeStop = $stopRow();
    $completedStop = Store::stop($active, 6, 1, 1);
    check(!is_wp_error($completedStop) && $completedStop['status'] === 'graded'
        && $completedStop['publicationStatus'] === 'unavailable' && $completedStop['grade'] === null
        && $beforeStop === $stopRow(),
        'A stored-result outage cannot block an already completed stop or alter the original native grading record');
}
unset($gateway->errors[$activeContext['evaluation']]);
$wpdb->update('wp_oj_essay_assignments', array_intersect_key($activeAssignment, array_flip(['mode', 'question_limit', 'rubric', 'settings'])), ['id' => $active]);
$wpdb->update('wp_oj_essay_sessions', array_intersect_key($activeSession, array_flip(array_keys($stopRow()))), ['assignment_id' => $active, 'student_id' => 6]);

$scope = new ListingScopeGateway();
$GLOBALS['essayContextGateway'] = $scope;
$denied = deployed(1, '현재 대상에서 제외된 평가', $rubric, 3, [6]);
$inactive = deployed(1, '비활성 그룹 평가', $rubric, 3, [6]);
$missingTarget = deployed(1, '배포 대상이 없는 평가', $rubric, 3, [6]);
$allowedGroup = deployed(1, '현재 참여 가능한 그룹 평가', $rubric, 3, [6]);
foreach ([$denied => 'denied', $inactive => 'inactive', $allowedGroup => 'allowed'] as $id => $group) {
    $wpdb->update('wp_oj_essay_targets', ['context_type' => 'group', 'context_id' => $group], ['assignment_id' => $id]);
}
$wpdb->query('DELETE FROM wp_oj_essay_targets WHERE assignment_id=' . $missingTarget);
$scope->denied = ['group:denied'];
$scope->inactive = ['group:inactive'];
$gateway->batches = [];
$scoped = indexedStudentListing();
check(count($scoped) === 7 && isset($scoped[$allowedGroup]) && !isset($scoped[$denied]) && !isset($scoped[$inactive]) && !isset($scoped[$missingTarget]),
    'Native scope filtering excludes denied groups, inactive groups and missing targets while retaining a permitted group');
$queriedIds = [];
foreach ($gateway->batches as $contexts) {
    foreach ($contexts as $context) { $queriedIds[] = $context['assignment']; }
}
check(!in_array('essay.design:' . $denied, $queriedIds, true)
    && !in_array('essay.design:' . $inactive, $queriedIds, true)
    && !in_array('essay.design:' . $missingTarget, $queriedIds, true),
    'Rejected native scopes never reach the central publication lookup');
$scope->down = true;
check(is_wp_error(Store::studentListing(6)), 'An uncertain native group authorization outage remains an error rather than exposing an unverified assignment');
$scope->down = false;
$scope->unavailableDecision = true;
listingSession($allowedGroup, 'graded', true);
$uncertainList = Store::studentListing(6);
$uncertainSession = Store::session($allowedGroup, 6);
check(is_wp_error($uncertainList) && ($uncertainList->get_error_data()['status'] ?? null) === 503
    && is_wp_error($uncertainSession) && ($uncertainSession->get_error_data()['status'] ?? null) === 503
    && !str_contains(serialize([$uncertainList, $uncertainSession]), 'PRIVATE_'),
    'The actual SDK unavailable decision remains a 503 in list and session without hiding work or exposing legacy results');
$scope->unavailableDecision = false;
$actor = 7;
check(is_wp_error(Store::studentListing(6)), 'Student listing cannot use degraded publication to bypass the authenticated student identity');
$actor = 6; $workflowLearner = false;
check(is_wp_error(Store::studentListing(6)), 'Student listing cannot use degraded publication to bypass learner permission');
$workflowLearner = true;

$gateway = new ListingPublicationGateway();
$GLOBALS['essayPublicationGateway'] = $gateway;
$wpdb = new TestDatabase();
for ($i = 0; $i < 101; ++$i) { deployed(1, '페이지 경계 평가 ' . $i, $rubric, 3, [6]); }
$large = indexedStudentListing();
check(count($large) === 101 && count($gateway->batches) === 2 && array_map('count', $gateway->batches) === [100, 1]
    && $gateway->singles === [], 'Healthy lists retain one batch per 100 results without per-student gateway reads');
$gateway->batchUnavailable = true;
$gateway->batches = [];
$largeOutage = indexedStudentListing();
check(count($largeOutage) === 101 && count($gateway->batches) <= 30
    && count(array_filter($largeOutage, static fn(array $item): bool => $item['publicationStatus'] === 'unavailable')) === 101,
    'A large outage keeps all allowed cards and respects the retry limit independently for each page');

$unavailableRuntime->setValue(null, null);
$wpdb = new TestDatabase();
check(Store::studentListing(6) === [], 'An empty assessment list needs no publication gateway');
$unavailableRuntime->setValue(null, $savedRuntime);

$diagnosticLog = file_get_contents($publicationDiagnosticLog);
check(is_string($diagnosticLog) && $diagnosticLog !== '' && !str_contains($diagnosticLog, 'PRIVATE_')
    && !str_contains($diagnosticLog, 'STUDENT_RESPONSE_MUST_STAY_OUT_OF_LOGS')
    && !str_contains($diagnosticLog, 'STUDENT_STOP_MUST_STAY_OUT_OF_LOGS')
    && !str_contains($diagnosticLog, 'published_grade') && !str_contains($diagnosticLog, 'teacher_grade'),
    'Publication diagnostics omit exception messages, student responses and old or private grading payloads');
$diagnosticRows = [];
$diagnosticShapeValid = true;
foreach (explode("\n", trim($diagnosticLog)) as $line) {
    if (!preg_match('/\[oj-essay-interview publication\] (.+)$/', $line, $match)) { continue; }
    $entry = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
    $keys = array_keys($entry); sort($keys);
    $contextKeys = array_keys($entry['firstContext'] ?? []); sort($contextKeys);
    $diagnosticShapeValid = $diagnosticShapeValid && $keys === ['code', 'count', 'exception', 'firstContext', 'operation', 'reason']
        && $contextKeys === ['assignment', 'evaluation', 'source', 'student']
        && in_array($entry['reason'], ['lookup_failed', 'gateway_missing', 'context_gateway', 'stored_context',
            'platform_account_or_feature', 'source_unavailable', 'permission_denied', 'account_password_change_required',
            'account_profile_required','account_inactive','catalog_not_ready'], true)
        && in_array($entry['operation'], ['listing', 'listing.access', 'session', 'session.access', 'stop'], true)
        && in_array($entry['exception'], ['DomainException', 'RuntimeException'], true)
        && is_int($entry['code']) && is_int($entry['count']) && $entry['count'] > 0
        && $entry['firstContext']['source'] === 'oj-essay-interview' && $entry['firstContext']['student'] === 6;
    $diagnosticRows[] = $entry;
}
check(count($diagnosticRows) > 0, 'Degraded reads record a diagnostic without silently swallowing the failure');
check($diagnosticShapeValid, 'Diagnostic entries contain only fixed operation/reason, class/code and current scope');
ini_set('error_log', (string) $previousErrorLog);
unlink($publicationDiagnosticLog);

echo "Essay student publication listing resilience regression passed.\n";

