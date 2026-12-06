<?php

declare(strict_types=1);

/*
 * D-014 decision 2: global submission capabilities reach only submissions of
 * the holder's schools. A submission's school = its contest's, else its
 * class's, else its problem's. Site operators keep everything; class and
 * contest staff access and own submissions are unchanged.
 */

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\PlatformSubmissionSchoolIndex;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\PlatformSubmissionSchoolScope;
use CodingPanda\OjPlatform\Kernel\Integration\Learning\SubmissionSchoolIndex;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\JudgeDb\Application\JudgeResultCatalog;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSnapshot;
use CodingPanda\OjPlatform\Modules\Submissions\Application\PerformanceModePolicyRegistry;
use CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionOperationService;
use CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionQueryService;
use CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionSettingsProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionStaffScopeRegistry;
use CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionVisibilityPolicy;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionContextStore;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionEventStore;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionGateway;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionStaffScope;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\PreparedSubmission;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionAccessLevel;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionContext;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionDetail;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionId;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionReservation;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSchoolFilter;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSearch;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSummary;

$pluginRoot = dirname(__DIR__, 2);
require_once $pluginRoot . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($pluginRoot);

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$throws = static function (callable $call, string $contains = ''): bool {
    try {
        $call();
    } catch (DomainException $error) {
        return $contains === '' || str_contains($error->getMessage(), $contains);
    }

    return false;
};

/** Contests 100→5, 101→8, 102 (no row → default); classes 10→5, 11→8; problems 1000→5, 1001→8, 1002 (no row). */
final class SsIndex implements SubmissionSchoolIndex
{
    public array $keys = [0, 5, 8];
    public array $entities = [
        'contests' => [100 => 5, 101 => 8],
        'classes' => [10 => 5, 11 => 8],
        'problems' => [1000 => 5, 1001 => 8],
    ];
    /** @var array<int, int> submission => class */
    public array $contexts = [];
    public int $lookups = 0;
    public function schoolKeys(): array { return $this->keys; }
    public function entityIds(string $kind, array $schoolKeys, bool $inside): array
    {
        return array_keys(array_filter($this->entities[$kind], static fn (int $key): bool => in_array($key, $schoolKeys, true) === $inside));
    }
    public function classSubmissionIds(array $schoolKeys, bool $inside): array
    {
        $ids = [];
        foreach ($this->contexts as $submission => $class) {
            if (in_array($this->entities['classes'][$class] ?? 0, $schoolKeys, true) === $inside) { $ids[] = $submission; }
        }
        return $ids;
    }
    public function schoolKeysOf(string $kind, array $ids): array
    {
        ++$this->lookups;
        return array_intersect_key($this->entities[$kind], array_flip($ids));
    }
}

/** User 1 site operator; 50 school 5; 51 default school; 52 default + 5; 53 school 8. */
final class SsScope implements SchoolScope
{
    public array $members = [50 => [5], 51 => [0], 52 => [0, 5], 53 => [8], 60 => [8]];
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? [0]; }
    public function adminSchoolKeysOf(int $userId): array { return []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $userId === 1; }
    public function userManagementSchoolKeysOf(int $userId): ?array { return null; }
    public function shareSchool(int $userId, int $otherUserId): bool { return true; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return $storedSchoolId ?? 0; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
}

final class SsPermissions implements Authorization
{
    public function __construct(public array $grants) {}
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool { return in_array($capability, $this->grants[$userId] ?? [], true); }
    public function canAny(int $userId, array $capabilities): bool { foreach ($capabilities as $c) { if ($this->can($userId, $c)) { return true; } } return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
}

final class SsContexts implements SubmissionContextStore
{
    /** @var array<int, SubmissionContext> */
    public array $contexts = [];
    public function save(SubmissionId $submissionId, SubmissionContext $context): void { $this->contexts[$submissionId->value()] = $context; }
    public function remove(SubmissionId $submissionId): void { unset($this->contexts[$submissionId->value()]); }
    public function findMany(array $submissionIds): array
    {
        $found = [];
        foreach ($submissionIds as $id) { if (isset($this->contexts[$id->value()])) { $found[$id->value()] = $this->contexts[$id->value()]; } }
        return $found;
    }
    public function submissionIds(?int $classId, ?int $groupId, int $limit, int $offset): array { return []; }
}

/** Applies the school filter exactly as the judge SQL does. */
final class SsGateway implements SubmissionGateway
{
    /** @var array<int, SubmissionSummary> */
    public array $rows = [];
    public array $rejudged = [];
    public array $validity = [];
    public array $searches = [];
    public function search(SubmissionSearch $search): array { $this->searches[] = $search; return array_slice($this->matching($search), $search->offset(), $search->limit()); }
    public function count(SubmissionSearch $search): int { return count($this->matching($search)); }
    public function findSummary(SubmissionId $submissionId): ?SubmissionSummary { return $this->rows[$submissionId->value()] ?? null; }
    public function findSummaries(array $submissionIds): array
    {
        $found = [];
        foreach ($submissionIds as $id) { if (isset($this->rows[$id->value()])) { $found[$id->value()] = $this->rows[$id->value()]; } }
        return $found;
    }
    public function findDetail(SubmissionId $submissionId): ?SubmissionDetail
    { $s = $this->findSummary($submissionId); return $s === null ? null : new SubmissionDetail($s, 'print(1)', 'print(1)', '', ''); }
    public function createPrepared(PreparedSubmission $submission): SubmissionId { throw new LogicException(); }
    public function storeSources(SubmissionId $submissionId, string $userSource, string $judgeSource): void {}
    public function sourcesMatch(SubmissionId $submissionId, string $userSha256, string $judgeSha256, int $userBytes, int $judgeBytes): bool { return false; }
    public function publish(SubmissionId $submissionId): void {}
    public function discardPrepared(SubmissionId $submissionId): void {}
    public function markRecoveryRequired(SubmissionId $submissionId): void {}
    public function latestSubmissionTimestamp(string $userLogin): ?int { return null; }
    public function hasAccepted(string $userLogin, int $problemId, SubmissionContext $context): bool { return false; }
    public function rejudge(SubmissionId $submissionId): int { $this->rejudged[] = $submissionId->value(); return 4; }
    public function setValid(SubmissionId $submissionId, bool $valid): bool { $this->validity[] = $submissionId->value(); return true; }
    /** @return list<SubmissionSummary> */
    private function matching(SubmissionSearch $search): array
    {
        $rows = $this->rows;
        krsort($rows);
        return array_values(array_filter($rows, static fn (SubmissionSummary $s): bool =>
            ($search->userLogin() === null || $s->userLogin() === $search->userLogin())
            && ($search->problemId() === null || $s->problemId() === $search->problemId())
            && ($search->valid() === null || $s->isValid() === $search->valid())
            && ($search->schools() === null || $search->schools()->matches($s->submissionId()->value(), $s->contestId(), $s->problemId()))));
    }
}

final class SsEvents implements SubmissionEventStore
{
    public array $recorded = [];
    public function reserve(string $requestKey, int $actorUserId, array $metadata): SubmissionReservation { throw new LogicException(); }
    public function complete(int $eventId, SubmissionId $submissionId, array $metadata): void {}
    public function fail(int $eventId, string $eventType, string $message, array $metadata): void {}
    public function record(string $eventType, int $actorUserId, ?SubmissionId $submissionId, ?string $requestKey, string $message, array $metadata = []): void
    { $this->recorded[] = [$eventType, $submissionId?->value()]; }
    public function recent(int $limit = 100): array { return []; }
}

final class SsSettings implements SettingsManager
{
    public function read(string $key, mixed $default = null): SettingsSnapshot { return new SettingsSnapshot(1, $key === 'submission' ? ['page_size' => 10] : $default); }
    public function save(string $key, mixed $value, int $expectedRevision): SettingsSnapshot { return new SettingsSnapshot(2, $value); }
}

final class SsErrors implements ErrorReporter
{
    public function report(Throwable $error): void { throw new RuntimeException('예상하지 않은 오류', 0, $error); }
}

/** Staff of class 11 (user 60 and 50) and contest 101 (user 53). */
final class SsStaff implements SubmissionStaffScope
{
    public function canView(int $actorUserId, SubmissionSummary $submission): bool
    {
        return ($submission->classId() === 11 && in_array($actorUserId, [50, 60], true))
            || ($submission->contestId() === 101 && $actorUserId === 53);
    }
}

$summary = static fn (int $id, int $contest, int $problem, string $login = 'learner'): SubmissionSummary => new SubmissionSummary(
    new SubmissionId($id), $problem, $login, $login, 6, 4, 10, 1024, '2026-11-26 09:00:00', '2026-11-26 09:00:01', $contest, $contest > 0 ? 1 : -1, null, null, true
);

$index = new SsIndex();
$gateway = new SsGateway();
$contexts = new SsContexts();
// id => [contest, class, problem]; expected school in the comment.
foreach ([
    1 => [100, null, 1001], // 5 (contest first)
    2 => [101, 10, 1000],   // 8 (contest over class)
    3 => [0, 10, 1001],     // 5 (class over problem)
    4 => [0, 11, 1000],     // 8 (class over problem)
    5 => [0, null, 1000],   // 5
    6 => [0, null, 1001],   // 8
    7 => [0, null, 1002],   // default (problem without a row)
    8 => [102, null, 1000], // default (contest without a row)
] as $id => [$contest, $class, $problem]) {
    $gateway->rows[$id] = $summary($id, $contest, $problem, 'u' . $id);
    if ($class !== null) {
        $contexts->contexts[$id] = new SubmissionContext($contest, -1, $class, null);
        $index->contexts[$id] = $class;
    }
}
for ($id = 9; $id <= 30; ++$id) {
    $gateway->rows[$id] = $summary($id, 0, 1000); // 22 more in school 5
}

$manage = ['oj_manage_submissions', 'oj_rejudge_submissions', 'oj_delete_submissions'];
$permissions = new SsPermissions([1 => [...$manage, 'oj_manage_schools'], 50 => $manage, 51 => $manage, 52 => $manage, 53 => $manage]);
$scope = new PlatformSubmissionSchoolScope(new SsScope(), $index);
$staff = new SubmissionStaffScopeRegistry();
$staff->register(new SsStaff());
$visibility = new SubmissionVisibilityPolicy($permissions, new PerformanceModePolicyRegistry(), $staff, $scope);
$query = new SubmissionQueryService($gateway, $contexts, new SsEvents(), $visibility, new SubmissionSettingsProvider(new SsSettings()), new JudgeResultCatalog(), new SsErrors());
$events = new SsEvents();
$operations = new SubmissionOperationService($gateway, $events, $contexts, $staff, $permissions, $scope);
$ids = static fn (array $page): array => array_map(static fn (SubmissionSummary $s): int => $s->submissionId()->value(), $page['rows']);
$listAll = static function (int $actor) use ($query): array {
    $all = [];
    for ($page = 1; $page <= 10; ++$page) {
        $result = $query->managedPage($actor, 'staff' . $actor, null, null, null, true, '', $page);
        array_push($all, ...array_map(static fn (SubmissionSummary $s): int => $s->submissionId()->value(), $result['rows']));
        if (count($result['rows']) < $result['page_size']) { break; }
    }
    sort($all);
    return $all;
};

// 1. The filter: contest > class > problem precedence, the SQL and its PHP twin agree.
$filter = $scope->filterFor(50);
$check($filter instanceof SubmissionSchoolFilter, '학교 하나에 속한 제출 관리자는 학교 제한을 받아야 합니다.');
$check($filter->sqlCondition() === '((`contest_id` > 0 AND `contest_id` IN (100))'
    . ' OR ((`contest_id` = 0 OR `contest_id` IS NULL) AND `solution_id` IN (2, 3))'
    . ' OR ((`contest_id` = 0 OR `contest_id` IS NULL) AND `problem_id` IN (1000) AND `solution_id` NOT IN (4)))', '판정 SQL 조건이 정확해야 합니다: ' . $filter->sqlCondition());
$defaultFilter = $scope->filterFor(51);
$check($defaultFilter->sqlCondition() === '((`contest_id` > 0 AND `contest_id` NOT IN (100, 101))'
    . ' OR ((`contest_id` = 0 OR `contest_id` IS NULL) AND `problem_id` NOT IN (1000, 1001) AND `solution_id` NOT IN (2, 3, 4)))', '기본 학교가 있으면 밖의 목록으로 걸러야 합니다: ' . $defaultFilter->sqlCondition());
$check(! str_contains($filter->sqlCondition(), '?'), '학교 조건은 정수만 SQL에 넣어 자리표시자가 없어야 합니다.');

// 2. The list: exactly the actor's schools, correct count and pages.
$expected5 = array_merge([1, 3, 5], range(9, 30));
$page1 = $query->managedPage(50, 'staff50', null, null, null, true, '', 1);
$page3 = $query->managedPage(50, 'staff50', null, null, null, true, '', 3);
$check($page1['total'] === 25 && count($page1['rows']) === 10 && count($page3['rows']) === 5 && $page1['school_limited'] === true, '학교 제한 목록의 개수와 쪽 나누기가 맞아야 합니다.');
$check($listAll(50) === $expected5, '학교 5 제출만 보여야 합니다(대회 → 수업 → 문제 순).');
$check($listAll(51) === [7, 8], '기본 학교 담당자는 기본 학교 제출만 봐야 합니다.');
$check($listAll(52) === array_merge([1, 3, 5, 7, 8], range(9, 30)), '여러 학교에 속하면 그 학교들의 제출을 모두 봐야 합니다.');
$check($listAll(53) === [2, 4, 6], '학교 8 제출만 보여야 합니다.');
$operatorPage = $query->managedPage(1, 'admin', null, null, null, true, '', 1);
$check($operatorPage['total'] === 30 && $operatorPage['school_limited'] === false && $scope->filterFor(1) === null, '사이트 운영자는 모든 제출을 봐야 합니다.');
$filtered = $query->managedPage(50, 'staff50', 1001, null, null, true, '', 1);
$check($ids($filtered) === [3, 1] && $filtered['total'] === 2, '다른 조건과 학교 제한을 함께 적용해야 합니다.');

// 3. Single submissions: view, rejudge, delete refused for another school.
$check($query->view(50, 'staff50', new SubmissionId(2)) === null && $query->view(50, 'staff50', new SubmissionId(6)) === null, '다른 학교 제출은 열 수 없어야 합니다.');
$check($query->view(50, 'staff50', new SubmissionId(3))?->access() === SubmissionAccessLevel::ResultOnly, '자기 학교 제출은 기존 규칙대로 열려야 합니다.');
$check($query->view(1, 'admin', new SubmissionId(6))?->access() === SubmissionAccessLevel::ResultOnly, '사이트 운영자는 다른 학교 제출도 열어야 합니다.');
$check($throws(fn () => $operations->rejudge(50, [new SubmissionId(5), new SubmissionId(6)], '다시 채점'), '학교 밖') && $gateway->rejudged === [], '학교 밖 제출이 섞이면 아무것도 재채점하지 않아야 합니다.');
$check($operations->rejudge(50, [new SubmissionId(1), new SubmissionId(3), new SubmissionId(5), new SubmissionId(9)], '다시 채점') === 4 && $gateway->rejudged === [1, 3, 5, 9], '자기 학교 제출은 한꺼번에 재채점할 수 있어야 합니다.');
$check($throws(fn () => $operations->setValidity(50, [new SubmissionId(7)], false, '부정 제출'), '사이트 운영자만') && $gateway->validity === [], '다른 학교 제출은 삭제할 수 없어야 합니다.');
$check($operations->setValidity(1, [new SubmissionId(6), new SubmissionId(7)], false, '부정 제출') === 2, '사이트 운영자는 모든 제출을 삭제할 수 있어야 합니다.');

// 4. Staff context and own submissions are unchanged.
$check($query->view(50, 'staff50', new SubmissionId(4))?->access() === SubmissionAccessLevel::Full, '수업 담당이면 다른 학교 수업 제출도 기존처럼 열려야 합니다.');
$check($query->view(60, 'staff60', new SubmissionId(4))?->access() === SubmissionAccessLevel::Full && $query->view(60, 'staff60', new SubmissionId(5)) === null, '전역 권한 없는 수업 담당자는 담당 수업 제출만 봐야 합니다.');
$check($query->view(70, 'u6', new SubmissionId(6))?->access() === SubmissionAccessLevel::Full, '자기 제출은 학교와 관계없이 보여야 합니다.');
$gateway->rejudged = [];
$check($operations->rejudge(50, [new SubmissionId(4)], '담당 수업') === 1 && $gateway->rejudged === [4], '학교 밖이라도 담당 수업 제출은 재채점할 수 있어야 합니다.');
$check($throws(fn () => $operations->setValidity(50, [new SubmissionId(4)], false, '담당 수업'), '학교 밖'), '삭제는 담당 수업이라도 학교 밖이면 거부해야 합니다.');
$check($operations->rejudge(53, [new SubmissionId(2)], '대회 담당') === 1, '대회 담당 재채점은 그대로여야 합니다.');

// 5. Batch lookups: one query per entity kind for a list, cached afterwards.
$lookups = $index->lookups;
$reviewed = $query->reviewSummaries(53, 'staff53', array_map(static fn (int $id): SubmissionId => new SubmissionId($id), range(1, 30)));
$check($index->lookups - $lookups <= 3, '목록의 학교 확인은 종류별로 한 번에 조회해야 합니다.');
$check(array_map(static fn (SubmissionSummary $s): int => $s->submissionId()->value(), $reviewed) === [2], '검토 목록은 상세·코드 권한이 없으면 담당 대회 제출만 담아야 합니다.');

// 6. A site with only the default school behaves as before.
$single = new SsIndex();
$single->keys = [0];
$single->entities = ['contests' => [], 'classes' => [], 'problems' => []];
$singleScope = new PlatformSubmissionSchoolScope(new class implements SchoolScope {
    public function isSiteOperator(int $userId): bool { return false; }
    public function schoolKeysOf(int $userId): array { return [0]; }
    public function adminSchoolKeysOf(int $userId): array { return []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return $schoolKey === 0; }
    public function administers(int $userId, int $schoolKey): bool { return false; }
    public function userManagementSchoolKeysOf(int $userId): ?array { return [0]; }
    public function shareSchool(int $userId, int $otherUserId): bool { return true; }
    public function homeSchoolKey(int $userId): int { return 0; }
    public function keyOf(?int $storedSchoolId): int { return 0; }
    public function storedIdOf(int $schoolKey): ?int { return null; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
}, $single);
$singleQuery = new SubmissionQueryService($gateway, $contexts, new SsEvents(), new SubmissionVisibilityPolicy($permissions, new PerformanceModePolicyRegistry(), $staff, $singleScope),
    new SubmissionSettingsProvider(new SsSettings()), new JudgeResultCatalog(), new SsErrors());
$plainQuery = new SubmissionQueryService($gateway, $contexts, new SsEvents(), new SubmissionVisibilityPolicy($permissions, new PerformanceModePolicyRegistry(), $staff),
    new SubmissionSettingsProvider(new SsSettings()), new JudgeResultCatalog(), new SsErrors());
$a = $singleQuery->managedPage(50, 'staff50', null, null, null, true, '', 2);
$b = $plainQuery->managedPage(50, 'staff50', null, null, null, true, '', 2);
$check($singleScope->filterFor(50) === null && $ids($a) === $ids($b) && $a['total'] === $b['total'] && $a['total'] === 30 && $a['school_limited'] === false, '기본 학교만 있는 사이트는 예전과 같아야 합니다.');
$check($singleScope->outside(50, array_values($gateway->rows)) === [] && $single->lookups === 0, '기본 학교만 있으면 학교 조회 없이 통과해야 합니다.');
$check((new SubmissionOperationService($gateway, new SsEvents(), $contexts, $staff, $permissions, $singleScope))->setValidity(50, [new SubmissionId(6)], true, '복원') === 1, '기본 학교만 있으면 삭제·복원도 예전과 같아야 합니다.');

// 7. The platform index: school key 0 covers NULL and the default school's row.
$database = new class implements ApplicationDatabase {
    public array $sql = [];
    public function row(string $sql, array $values = []): ?array { return null; }
    public function rows(string $sql, array $values = []): array
    {
        $this->sql[] = $sql;
        if (str_starts_with($sql, 'SELECT id, is_default FROM schools')) { return [['id' => 3, 'is_default' => 1], ['id' => 5, 'is_default' => 0]]; }
        if (str_contains($sql, 'AS school_key')) { return [['id' => 100, 'school_key' => 5], ['id' => 102, 'school_key' => 0]]; }
        return [['id' => 7], ['id' => 7], ['id' => 0]];
    }
    public function value(string $sql, array $values = []): mixed { $this->sql[] = $sql; return 3; }
    public function insert(string $table, array $data, array $formats = []): int { return 0; }
    public function update(string $table, array $data, array $where, array $formats = [], array $whereFormats = []): int { return 0; }
    public function delete(string $table, array $where, array $whereFormats = []): int { return 0; }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack(): void {}
};
$platform = new PlatformSubmissionSchoolIndex($database);
$check($platform->schoolKeys() === [0, 5], '기본 학교 행은 학교 키 0이어야 합니다.');
$check($platform->entityIds('contests', [0, 5], false) === [7]
    && end($database->sql) === 'SELECT contest_id AS id FROM contest_settings WHERE CASE WHEN school_id IS NULL OR school_id = 3 THEN 0 ELSE school_id END NOT IN (0, 5)', '대회 학교 조건 SQL이 맞아야 합니다.');
$platform->classSubmissionIds([5], true);
$check(end($database->sql) === 'SELECT sc.submission_id AS id FROM submission_contexts sc INNER JOIN classes c ON c.id = sc.class_id WHERE sc.class_id IS NOT NULL AND CASE WHEN c.school_id IS NULL OR c.school_id = 3 THEN 0 ELSE c.school_id END IN (5)', '수업 제출 SQL이 맞아야 합니다.');
$check($platform->schoolKeysOf('problems', [100, 102, -1]) === [100 => 5, 102 => 0] && str_contains(end($database->sql), 'FROM problem_ownerships WHERE problem_id IN (100, 102)'), '문제 학교는 한 번에 읽어야 합니다.');

echo "D-014 제출 학교 범위 검사 통과: {$checks}개 확인\n";
