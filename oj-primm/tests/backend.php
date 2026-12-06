<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Core/Autoloader.php';
\OjPrimm\Core\Autoloader::register();

use OjPrimm\Application\PlatformAccess;
use OjPrimm\Application\PrimmService;
use OjPrimm\Storage\Repository;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    ++$checks;
    if (! $condition) { throw new RuntimeException($message); }
}
function rejects(callable $work, string $message): void {
    $rejected = false;
    try { $work(); } catch (DomainException) { $rejected = true; }
    check($rejected, $message);
}

final class MemoryRecords implements Repository
{
    public array $activities = [];
    public array $attempts = [];
    public array $events = [];
    public bool $failWrite = false;
    public function createActivity(array $data): array {
        $data['id'] = count($this->activities) + 1;
        return $this->activities[$data['id']] = $data;
    }
    public function findActivity(int $id): ?array { return $this->activities[$id] ?? null; }
    public function activitiesForContext(string $type, string $id): array {
        return array_values(array_filter($this->activities, static fn ($a) => $a['context_type'] === $type && $a['context_id'] === $id));
    }
    public function findAttempt(int $activityId, int $userId): ?array { return $this->attempts[$activityId . ':' . $userId] ?? null; }
    public function saveAttempt(int $activityId, int $userId, int $expectedVersion, array $state, array $event, string $requestHash): array {
        $key = $activityId . ':' . $userId;
        $current = $this->attempts[$key] ?? null;
        if (($current['version'] ?? 0) !== $expectedVersion) { throw new DomainException('버전 충돌'); }
        if ($this->failWrite) { throw new RuntimeException('저장 장애'); }
        $data = ['id' => $current['id'] ?? count($this->attempts) + 1, 'activity_id' => $activityId, 'user_id' => $userId,
            'version' => $expectedVersion + 1, 'last_request_hash' => $requestHash,
            'created_at' => $current['created_at'] ?? '2026-10-24 01:00:00', 'updated_at' => '2026-10-24 01:00:00'] + $state;
        $this->events[] = ['user_id' => $userId, 'attempt_id' => $data['id']] + $event;
        return $this->attempts[$key] = $data;
    }
    public function attemptsForActivities(array $activityIds): array { return array_values(array_filter($this->attempts, static fn ($a) => in_array($a['activity_id'], $activityIds, true))); }
    public function exportUser(int $userId, int $page = 1): array { return ['done' => true, 'activities' => [], 'attempts' => array_values(array_filter($this->attempts, static fn ($a) => $a['user_id'] === $userId)), 'events' => []]; }
    public function eraseUser(int $userId): bool {
        $this->attempts = array_filter($this->attempts, static fn ($a) => $a['user_id'] !== $userId);
        $this->events = array_filter($this->events, static fn ($a) => $a['user_id'] !== $userId);
        return true;
    }
    public function purgeBefore(string $cutoff): int { return 0; }
}
final class FakePlatform implements PlatformAccess
{
    public int $actor = 10;
    public array $members = [20, 21];
    public int $authorizeCount = 0;
    public ?int $revokeAt = null;
    public array $problems;
    public array $submissions = [];
    public function __construct() {
        foreach ([100, 200, 201] as $id) {
            $this->problems[$id] = ['id' => $id, 'title' => '문제 ' . $id, 'description' => '두 수를 더합니다.',
                'input' => '정수', 'output' => '합', 'sample_input' => '1 2', 'sample_output' => '3', 'content_hash' => hash('sha256', (string) $id)];
        }
    }
    public function actorId(): int { if ($this->actor < 1) { throw new DomainException('로그인 필요'); } return $this->actor; }
    public function assertRole(string $role): void {
        $this->actorId();
        if (($role === 'teach' && $this->actor !== 10) || ($role === 'learn' && ! in_array($this->actor, [20, 21], true))) { throw new DomainException('역할 권한 없음'); }
    }
    public array $askedTypes = [];
    /** Group 1 is the cohort; class 1 is an older 수업 that already holds activities. */
    public function contexts(bool $teaching, array $types = ['class', 'group']): array {
        $this->askedTypes[] = $types;
        return array_values(array_filter([['type' => 'group', 'id' => 'group:1', 'label' => '1반', 'revision' => 'rev1'],
            ['type' => 'class', 'id' => 'class:1', 'label' => '1반 수업', 'revision' => 'rev1']], static fn ($c) => in_array($c['type'], $types, true)));
    }
    public function authorize(string $type, string $id, string $operation, ?int $learnerId = null): array {
        ++$this->authorizeCount;
        if ($this->revokeAt === $this->authorizeCount) { $this->members = array_values(array_diff($this->members, [$this->actor])); }
        if (! in_array($type . '|' . $id, ['group|group:1', 'class|class:1'], true)) { throw new DomainException('다른 수업 접근 금지'); }
        if ($operation === 'participate') {
            if ($learnerId !== $this->actor || ! in_array($this->actor, $this->members, true)) { throw new DomainException('학생 소속 없음'); }
        } elseif ($this->actor !== 10 || ($learnerId !== null && ! in_array($learnerId, $this->members, true))) { throw new DomainException('담당 범위 없음'); }
        return ['type' => $type, 'id' => $id, 'label' => '1반', 'revision' => 'rev1'];
    }
    public function searchProblems(string $search): array { return array_map(static fn ($p) => ['id' => $p['id'], 'title' => $p['title']], array_values($this->problems)); }
    public function assertSupport(int $problemId, string $kind, string $contextType, string $contextId): void {
        if (($problemId === 200 && $kind === 'code_ordering') || ($problemId === 201 && $kind === 'code_completion')) { return; }
        throw new DomainException('지원 문제 방식 불일치');
    }
    public function problem(int $problemId, string $contextType, string $contextId, ?int $submissionId = null): array {
        if (! isset($this->problems[$problemId])) { throw new DomainException('문제 접근 금지'); }
        $submission = null;
        if ($submissionId !== null) {
            $submission = $this->submissions[$submissionId] ?? null;
            if ($submission === null || $submission['owner'] !== $this->actor || $submission['problem_id'] !== $problemId) { throw new DomainException('본인 제출 아님'); }
            unset($submission['owner']);
        }
        return ['problem' => $this->problems[$problemId], 'submission' => $submission];
    }
    public function problemUrl(int $problemId, string $contextType, string $contextId): string { return '/problems/' . $problemId . '?class_id=1'; }
}

$db = new MemoryRecords();
$host = new FakePlatform();
$service = new PrimmService($db, $host);
check(count($service->teachingContexts()) === 2, '담당 그룹과 이전 수업 조회(기존 활동 열람용)');
check(array_column($service->creationGroups(), 'id') === ['group:1'] && end($host->askedTypes) === ['group'], '새 활동 배포 대상은 플랫폼에 그룹만 요청');
check(count($service->searchProblems()) === 3, '실제 문제 선택 목록');
$activity = $service->saveActivity(['title' => '합 학습', 'context_type' => 'group', 'context_id' => 1,
    'target_problem_id' => 100, 'support_kind' => 'code_ordering', 'support_problem_id' => 200, 'demo_code' => 'sum']);
check($activity['id'] === 1 && $activity['context_id'] === 'group:1', '활동 영구 저장과 맥락 정규화');
check($activity['support_problem_id'] === 200 && ! $activity['support_is_target'], '목표와 지원 문제 분리');
$none = $service->saveActivity(['context_type' => 'group', 'context_id' => 'group:1', 'target_problem_id' => 100, 'support_kind' => 'none']);
check($none['support_problem_id'] === null, '도움 없음 활동 저장');
$completion = $service->saveActivity(['context_type' => 'group', 'context_id' => 1, 'target_problem_id' => 100, 'support_kind' => 'code_completion', 'support_problem_id' => 201]);
check($completion['support_kind'] === 'code_completion', '빈칸 도움 활동 저장');
rejects(fn () => $service->saveActivity(['context_type' => 'group', 'context_id' => 2, 'target_problem_id' => 100]), '타 수업 배정 차단');
rejects(fn () => $service->saveActivity(['context_type' => 'group', 'context_id' => 1, 'target_problem_id' => 100, 'support_kind' => 'code_completion', 'support_problem_id' => 200]), '잘못된 지원 방식 차단');
rejects(fn () => $service->saveActivity(['context_type' => 'group', 'context_id' => 1, 'target_problem_id' => 100, 'demo_code' => 'print(secret)']), '검증되지 않은 임의 예제를 검증된 출력으로 꾸미지 않음');
rejects(fn () => $service->saveActivity(['context_type' => 'group', 'context_id' => 1, 'target_problem_id' => 100, 'demo_code' => 'none']), '도입 예제가 없는 영구 대기 활동을 배정하지 않음');
check($service->activity(1)['read_only'], '교사 미리보기 읽기 전용');
$host->actor = 20;
rejects(fn () => $service->teacherActivities('group', 'group:1'), '학생의 교사 보고서 접근 차단');
check(count($service->studentActivities()) === 3, '학생 소속 활동 목록');
$view = $service->activity(1);
check($view['attempt']['version'] === 0 && count($db->attempts) === 0, '읽기는 시도를 생성하지 않음');
check(! isset($view['demo']['expected_output']), '예측 전에 데모 정답 미전송');
rejects(fn () => $service->progress(1, ['expected_version' => 0, 'stage' => 'make', 'responses' => ['make' => '완료'], 'advance' => true]), '단계 건너뛰기 차단');
$predict = ['expected_version' => 0, 'stage' => 'predict', 'responses' => ['predict' => '999'], 'advance' => true];
$view = $service->progress(1, $predict);
check($view['attempt']['current_stage'] === 'run', '예측 오답도 실행 확인으로 진급');
check($view['attempt']['first_prediction'] === '999', '최초 제출 예측 보존');
check($view['demo']['expected_output'] === "6\n", '실행 확인 단계에서 검증된 결과 공개');
$eventCount = count($db->events);
$retry = $service->progress(1, $predict);
check($retry['attempt']['version'] === 1 && count($db->events) === $eventCount, '재시도 요청은 중복 전이·이력을 만들지 않음');
rejects(fn () => $service->progress(1, ['expected_version' => 0, 'stage' => 'run']), '두 탭 버전 충돌 차단');
rejects(fn () => $service->progress(1, ['expected_version' => 1, 'stage' => 'run', 'advance' => true]), '빈 관찰 응답 진급 차단');
rejects(fn () => $service->progress(1, ['expected_version' => 1, 'stage' => 'run', 'responses' => ['make' => '우회']]), '다른 단계 응답 쓰기 차단');
$view = $service->progress(1, ['expected_version' => 1, 'stage' => 'run', 'responses' => ['run' => '예측은 999, 관찰은 6이라 달랐다.'], 'advance' => true]);
$view = $service->progress(1, ['expected_version' => 2, 'stage' => 'investigate', 'responses' => ['investigate' => 'total은 반복마다 현재 원소를 더한다.'], 'advance' => true]);
check($view['attempt']['current_stage'] === 'modify', '탐구 응답과 진급');
$view = $service->progress(1, ['expected_version' => 3, 'stage' => 'modify', 'responses' => ['modify' => '값과 순서를 바꿔 보았다.'],
    'draft_code' => 'print(3)', 'support_state' => '{"ids":["opaque-b","opaque-a"]}']);
$resumed = (new PrimmService($db, $host))->activity(1);
check($resumed['attempt']['draft_code'] === 'print(3)' && $resumed['attempt']['support_state'] === '{"ids":["opaque-b","opaque-a"]}', '재접속 시 초안과 지원 조각 상태 복원');
$view = $service->progress(1, ['expected_version' => 4, 'stage' => 'modify', 'advance' => true]);
check($view['attempt']['current_stage'] === 'make', '수정 과정에서 제작으로 진급');
$host->submissions = [
    900 => ['owner' => 21, 'id' => 900, 'problem_id' => 100, 'result_code' => 4, 'processing' => false],
    901 => ['owner' => 20, 'id' => 901, 'problem_id' => 200, 'result_code' => 4, 'processing' => false],
    902 => ['owner' => 20, 'id' => 902, 'problem_id' => 100, 'result_code' => 0, 'processing' => true],
    903 => ['owner' => 20, 'id' => 903, 'problem_id' => 100, 'result_code' => 6, 'processing' => false],
    904 => ['owner' => 20, 'id' => 904, 'problem_id' => 100, 'result_code' => 4, 'processing' => false],
];
foreach ([900, 901] as $invalid) { rejects(fn () => $service->progress(1, ['expected_version' => 5, 'stage' => 'make', 'submission_id' => $invalid]), '타인·다른 문제 제출 차단'); }
$view = $service->progress(1, ['expected_version' => 5, 'stage' => 'make', 'responses' => ['make' => '독립적으로 다시 작성했다.'], 'submission_id' => 902, 'is_accepted' => true, 'result_code' => 4]);
check(! $view['attempt']['is_accepted'] && $view['attempt']['result_code'] === 0, '클라이언트 AC 대신 실제 채점 대기 결과 사용');
$view = $service->progress(1, ['expected_version' => 6, 'stage' => 'make', 'submission_id' => 903, 'advance' => true]);
check($view['attempt']['status'] === 'process_complete' && ! $view['attempt']['is_accepted'], '자가 과정 완료와 기능 정답 구분');
$view = $service->progress(1, ['expected_version' => 7, 'stage' => 'make', 'submission_id' => 904]);
check($view['attempt']['is_accepted'] && $view['attempt']['result_code'] === 4, '본인 목표 문제의 실제 AC 확인');
check($view['attempt']['submission_provenance'] === 'verified_own_submission', 'PRIMM에서 생성된 제출이라고 오인시키지 않음');
check($view['attempt']['first_prediction'] === '999', '최종 단계에도 최초 예측 유지');
$host->actor = 21;
check($service->activity(1)['attempt']['version'] === 0, '다른 학생은 타인의 기록을 열람하지 못함');
$host->actor = 10;
check(count($service->teacherActivities('group', 'group:1')['attempts']) === 1, '담당 교사가 학습 기록 조회');
$host->members = [21];
check(count($service->teacherActivities('group', 'group:1')['attempts']) === 0, '현재 명단에서 빠진 학생의 보고서 제한');
$host->actor = 20;
rejects(fn () => $service->activity(1), '소속 해제 후 기록 열람 제한');
rejects(fn () => $service->progress(1, ['expected_version' => 8, 'stage' => 'make']), '소속 해제 후 저장 제한');
$host->members = [20, 21];

// 1.2.0: groups only for new activities; older class activities keep working.
$host->actor = 10;
rejects(fn () => $service->saveActivity(['context_type' => 'class', 'context_id' => 1, 'target_problem_id' => 100, 'support_kind' => 'none']), '수업 대상 새 활동 거절');
$classMessage = '';
try { $service->saveActivity(['context_type' => 'class', 'context_id' => 1, 'target_problem_id' => 100]); } catch (DomainException $error) { $classMessage = $error->getMessage(); }
check(str_contains($classMessage, '그룹에만 배포') && str_contains($classMessage, '이전에 수업에 배포한 활동은 그대로'), '수업 대상 거절 안내는 한국어로 그룹 선택을 요청');
$activityCount = count($db->activities);
$legacy = $db->createActivity(['creator_user_id' => 10, 'title' => '이전 수업 활동', 'context_type' => 'class', 'context_id' => 'class:1', 'context_revision' => 'rev1',
    'target_problem_id' => 100, 'target_title' => '문제 100', 'target_hash' => hash('sha256', '100'), 'support_kind' => 'none', 'support_problem_id' => null,
    'support_title' => '', 'support_hash' => '', 'support_is_target' => false, 'demo_code' => 'sum', 'status' => 'active', 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
check(count($db->activities) === $activityCount + 1, '거절된 수업 대상 요청은 저장하지 않음');
$host->actor = 20;
check(in_array($legacy['id'], array_column($service->studentActivities(), 'id'), true), '이전 수업 활동이 학생 목록에 그대로 보임');
check($service->activity($legacy['id'])['activity']['context_type'] === 'class', '이전 수업 활동을 학생이 그대로 열람');
$host->actor = 10;
check(array_column($service->teacherActivities('class', 'class:1')['activities'], 'id') === [$legacy['id']], '교사는 이전 수업 활동 목록을 그대로 조회');
$host->problems[100]['content_hash'] = hash('sha256', 'changed');
check($service->activity(1)['stale'], '문제 본문 변경 감지');
rejects(fn () => $service->progress(1, ['expected_version' => 8, 'stage' => 'make']), '변경된 원문으로 조용히 진행하지 않음');
$host->problems[100]['content_hash'] = hash('sha256', '100');
$host->revokeAt = $host->authorizeCount + 2;
rejects(fn () => $service->progress(1, ['expected_version' => 8, 'stage' => 'make', 'responses' => ['make' => '저장 사이 소속 변경']]), '저장 직전 소속 재검사');
check($db->findAttempt(1, 20)['version'] === 8, '권한 철회 중 저장하지 않음');
$host->members = [20, 21]; $host->revokeAt = null;
rejects(fn () => $service->progress(1, ['expected_version' => 8, 'stage' => 'make', 'draft_code' => str_repeat('x', 65537)]), '초안 용량 제한');
check(count($db->exportUser(20)['attempts']) === 1, '개인별 저장 기록 export');
$db->eraseUser(20);
check($db->findAttempt(1, 20) === null && $db->findActivity(1) !== null, '개인 응답 삭제와 수업 활동 보존');
$host->actor = 0;
rejects(fn () => $service->studentActivities(), '로그아웃 요청 거부');

$primmOptions = [];
$primmActions = [];
function get_option(string $name, mixed $default = false): mixed { global $primmOptions; return $primmOptions[$name] ?? $default; }
function delete_option(string $name): bool { global $primmOptions; unset($primmOptions[$name]); return true; }
function get_current_user_id(): int { return 10; }
function do_action(string $name, mixed ...$arguments): void { global $primmActions; $primmActions[] = [$name, $arguments]; }
function wp_die(string $message): never { throw new DomainException($message); }
function current_user_can(string $capability): bool { return $GLOBALS['primm_settings_allowed'] ?? true; }
function register_setting(string $group, string $name, array $definition): void { $GLOBALS['primm_registered_settings'][$name] = [$group, $definition]; }
function settings_fields(string $group): void { echo '<input type="hidden" name="_wpnonce" value="settings-test">'; }
function checked(mixed $value, mixed $expected, bool $echo = true): string { return $value === $expected ? ' checked' : ''; }
function submit_button(string $label): void { echo '<button type="submit">' . $label . '</button>'; }
function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_attr(string $value): string { return esc_html($value); }
function esc_url(string $value): string { return esc_html($value); }
function admin_url(string $path = ''): string { return '/wp-admin/' . $path; }
function wp_nonce_field(string $action, string $name = '_wpnonce', bool $referer = true, bool $echo = true): string { return '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">'; }
function is_user_logged_in(): bool { return true; }
function is_super_admin(): bool { return true; }
require_once dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform');
\OjPrimm\Support\Settings::registerOptions();
check(count($GLOBALS['primm_registered_settings']) === 3 && $GLOBALS['primm_registered_settings']['oj_primm_retention_days'][0] === 'oj_primm'
    && isset($GLOBALS['primm_registered_settings']['oj_primm_generation_policy']), 'WordPress Settings API에 보관·삭제·생성 한도 설정 등록');
$settingsHtml = \OjPrimm\Support\Settings::form();
check(str_contains($settingsHtml, 'admin-post.php') && str_contains($settingsHtml, 'value="oj_primm_save_settings"') && str_contains($settingsHtml, 'nonce-oj_primm_save_settings')
    && str_contains($settingsHtml, 'name="oj_primm_retention_days"') && str_contains($settingsHtml, 'oj_primm_delete_on_uninstall'), '콘솔 설정 화면의 저장·nonce·기존 옵션 이름');
check(str_contains($settingsHtml, 'teacher_daily_ai_limit') && str_contains($settingsHtml, '[paused]'), '관리자가 호출 예산과 사이트 생성 일시 중지를 설정');
$GLOBALS['primm_settings_allowed'] = false;
rejects(fn () => \OjPrimm\Support\Settings::form(), 'D-012: 최고 관리자 여부가 아니라 PRIMM 관리 권한으로 설정 화면 확인');
$GLOBALS['primm_settings_allowed'] = true;
check(\OjPrimm\Support\Settings::retentionDays() === 0 && ! \OjPrimm\Support\Settings::deleteOnUninstall(), '기본 무기한 기록 보존과 삭제 보존');
check(\OjPrimm\Support\Settings::sanitizeRetention('99999') === 3650, '보관 기간 상한');
check(\OjPrimm\Support\Settings::sanitizeRetention(['malformed']) === 0, '잘못된 설정 안전한 기본값');
$primmOptions['oj_primm_delete_on_uninstall'] = '1';
check(\OjPrimm\Support\Settings::deleteOnUninstall(), 'WordPress에 문자열로 저장된 명시 삭제 옵션 인식');
\OjPrimm\Support\Settings::updated('oj_primm_retention_days', 0, 30);
check($primmActions[0][0] === 'oj_primm_settings_changed', '설정 변경 감사 이벤트');
// D-013: 사이트 정책 저장은 Addon API 1.14 변경 기록에 남고, 이전 플랫폼에서는 기록 없이 저장만 합니다.
$primmPolicyBefore = \OjPrimm\Support\Settings::policy();
check(array_keys($primmPolicyBefore) === ['retention_days', 'delete_on_uninstall', 'generation_policy'] && $primmPolicyBefore['delete_on_uninstall'] === true, 'D-013: 사이트 정책 묶음(보관·삭제·생성 한도)');
check(\OjPrimm\Core\Plugin::schools() === null, 'D-013: 학교 장치가 없는 이전 플랫폼');
\OjPrimm\Support\Settings::recordSiteChanges(10, $primmPolicyBefore, ['retention_days' => 30] + $primmPolicyBefore);
require_once __DIR__ . '/Support/school-gateway.php';
$primmSchools = new FakeSchoolGateway();
\OjPrimm\Core\Plugin::connect(new class($primmSchools) implements \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1 {
    public function __construct(private \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1 $gateway) {}
    public function snapshot(): \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1 { throw new LogicException(); }
    public function contexts(): \CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1 { throw new LogicException(); }
    public function aiTasks(): \CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1 { throw new LogicException(); }
    public function schools(): \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1 { return $this->gateway; }
});
$primmPolicyAfter = $primmPolicyBefore; $primmPolicyAfter['generation_policy']['paused'] = ! $primmPolicyBefore['generation_policy']['paused'];
\OjPrimm\Support\Settings::recordSiteChanges(10, $primmPolicyBefore, $primmPolicyAfter);
check(count($primmSchools->siteChanges) === 1 && $primmSchools->siteChanges[0]['key'] === 'generation_policy' && $primmSchools->siteChanges[0]['actor'] === 10
    && $primmSchools->siteChanges[0]['after']['paused'] === $primmPolicyAfter['generation_policy']['paused'], 'D-013: 바뀐 사이트 정책만 변경 기록에 남김');
check(str_contains(\OjPrimm\Support\Settings::form(), '운영 › 변경 기록'), 'D-013: 설정 화면에 변경 기록 안내');
(new ReflectionProperty(\OjPrimm\Core\Plugin::class, 'runtime'))->setValue(null, null);
rejects(fn () => \OjPrimm\Core\Plugin::activate(true), '사이트별 설치만 허용하고 네트워크 활성화 거부');
$wpdb = new class {
    public string $prefix = 'test_';
    public array $queries = [];
    public function query(string $query): int { $this->queries[] = $query; return 1; }
};
define('WP_UNINSTALL_PLUGIN', true);
$primmOptions['oj_primm_delete_on_uninstall'] = false;
require dirname(__DIR__) . '/uninstall.php';
check($wpdb->queries === [], '일반 플러그인 삭제에서 학습 테이블 보존');
$primmOptions['oj_primm_delete_on_uninstall'] = '1';
require dirname(__DIR__) . '/uninstall.php';
check(count($wpdb->queries) === 7 && str_contains(implode(' ', $wpdb->queries),'oj_primm_reports') && ! isset($primmOptions['oj_primm_delete_on_uninstall']), '명시 삭제 옵션에서 보고서를 포함한 PRIMM 전용 테이블만 정리');
$keys = \OjPrimm\Support\LearnerCapabilities::unprivileged([]);
check($keys === ['oj_addon_oj_primm_learn'], '학습자 본인 참여 권한만 운영계정 분류 예외에 등록');
rejects(fn () => (new \OjPrimm\Support\PlatformGateway(static fn () => null))->assertRole('teach'), '플랫폼 runtime 누락 시 안전한 안내로 거부');

fwrite(STDOUT, 'OJ PRIMM backend: ' . $checks . " checks passed.\n");
