<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Integration\Learning\ContestConsoleMenuAccessRule;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\MenuDefinition;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestGroupSchoolLookup;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestJudgeRepository;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestPlatformRepository;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestRankingCalculator;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestSaveCommand;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestService;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestStaffPolicy;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestStatisticsCalculator;
use CodingPanda\OjPlatform\Modules\Contests\Domain\Contest;
use CodingPanda\OjPlatform\Modules\Contests\Domain\ContestIpChangeRequest;
use CodingPanda\OjPlatform\Modules\Contests\Domain\ContestProblem;
use CodingPanda\OjPlatform\Modules\Contests\Domain\ContestSettings;
use CodingPanda\OjPlatform\Modules\JudgeDb\Contract\JudgeDatabaseNotConfigured;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAccessContext;
use CodingPanda\OjPlatform\Modules\Problems\Contract\SubmissionCodePolicy;
use CodingPanda\OjPlatform\Modules\Problems\Contract\SubmissionProblem;
use CodingPanda\OjPlatform\Modules\Problems\Contract\SubmissionProblemProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionProvider;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionProjectionQuery;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Selection\ChoiceProvider;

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
$fails = static function (callable $action, string $expected, string $message) use (&$checks): void {
    ++$checks;
    try {
        $action();
    } catch (DomainException $error) {
        if (! str_contains($error->getMessage(), $expected)) {
            throw new RuntimeException($message . ' (' . $error->getMessage() . ')');
        }

        return;
    }
    throw new RuntimeException($message);
};

/** School keys: 5 and 8 are saved schools, 0 the default school. */
final class D013ContestSchools implements SchoolScope
{
    /**
     * @param array<int, list<int>> $members user => school keys
     * @param array<int, list<int>> $admins user => admin school keys
     * @param list<int> $operators
     */
    public function __construct(
        public array $members,
        public array $admins = [],
        public array $operators = []
    ) {
    }
    public function isSiteOperator(int $userId): bool { return in_array($userId, $this->operators, true); }
    public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? [0]; }
    public function adminSchoolKeysOf(int $userId): array { return $this->admins[$userId] ?? []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $this->isSiteOperator($userId) || in_array($schoolKey, $this->adminSchoolKeysOf($userId), true); }
    public function userManagementSchoolKeysOf(int $userId): ?array { return $this->isSiteOperator($userId) ? null : array_values(array_unique(array_merge($this->schoolKeysOf($userId), $this->adminSchoolKeysOf($userId)))); }
    public function shareSchool(int $userId, int $otherUserId): bool { return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== []; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return $storedSchoolId === null || $storedSchoolId === 1 ? 0 : $storedSchoolId; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
}

final class D013ContestAuthorization implements Authorization
{
    /** @param array<int, list<string>> $capabilities */
    public function __construct(private readonly array $capabilities)
    {
    }
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool
    {
        return in_array($capability, $this->capabilities[$userId] ?? [], true);
    }
    public function canAny(int $userId, array $capabilities): bool
    {
        return array_intersect($capabilities, $this->capabilities[$userId] ?? []) !== [];
    }
    public function isSuperAdmin(int $userId): bool { return false; }
}

final class D013ContestJudge implements ContestJudgeRepository
{
    /** @var array<int, Contest> */
    public array $items = [];
    private int $next = 500;
    public function find(int $contestId): ?Contest { return $this->items[$contestId] ?? null; }
    public ?RuntimeException $readFailure = null;
    public function all(): array {
        if ($this->readFailure !== null) { throw $this->readFailure; }
        return array_values($this->items);
    }
    public function problems(int $contestId): array { return [new ContestProblem(1000, 0, 100.0)]; }
    public function save(ContestSaveCommand $command, string $ownerLogin): int
    {
        $id = $command->contestId() > 0 ? $command->contestId() : $this->next++;
        $this->items[$id] = new Contest($id, $command->title(), $command->description(), $command->startsAt(), $command->endsAt(), false, $command->visibility() !== 'public');

        return $id;
    }
    public function setArchived(int $contestId, bool $archived): void {}
    public function remove(int $contestId): void { unset($this->items[$contestId]); }
}

final class D013ContestPlatform implements ContestPlatformRepository, ContestGroupSchoolLookup
{
    /** @var array<int, ContestSettings> */
    public array $settings = [];
    /** @var array<int, array<int, string>> */
    public array $roles = [];
    /** @var array<int, array<int, string>> */
    public array $participants = [];
    /** @var array<int, ?int> group => stored school id */
    public array $groupSchools = [7 => 5, 9 => 8];

    public function groupSchoolId(int $groupId): ?int { return $this->groupSchools[$groupId] ?? null; }
    public function settings(int $contestId): ?ContestSettings { return $this->settings[$contestId] ?? null; }
    public function problemScores(int $contestId): array { return [1000 => 100.0]; }
    public function saveSettings(int $contestId, int $ownerUserId, ContestSaveCommand $command): void
    {
        $existing = $this->settings[$contestId] ?? null;
        $this->settings[$contestId] = ContestSettings::fromRow([
            'contest_id' => $contestId,
            'owner_user_id' => $ownerUserId,
            'school_id' => $existing === null ? $command->storedSchoolId() : $existing->schoolId(),
            'visibility' => $command->visibility(),
            'group_id' => $command->groupId(),
        ]);
        $this->roles[$contestId] = $command->managerRoles();
    }
    public function managedContestIds(int $userId): array
    {
        $ids = [];
        foreach ($this->settings as $id => $settings) {
            if ($settings->ownerUserId() === $userId || isset($this->roles[$id][$userId])) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
    public function managerRoles(int $contestId): array { return $this->roles[$contestId] ?? []; }
    public function isManager(int $contestId, int $userId): bool { return isset($this->roles[$contestId][$userId]); }
    public function participantUserIds(int $contestId, string $status = 'active'): array
    {
        return array_keys(array_filter($this->participants[$contestId] ?? [], static fn (string $s): bool => $s === $status));
    }
    public function isActiveParticipant(int $contestId, int $userId): bool { return ($this->participants[$contestId][$userId] ?? null) === 'active'; }
    public function participantStatus(int $contestId, int $userId): ?string { return $this->participants[$contestId][$userId] ?? null; }
    public function setParticipantStatus(int $contestId, int $userId, string $status, int $actorUserId): void { $this->participants[$contestId][$userId] = $status; }
    public function allowedIp(int $contestId, int $userId): ?string { return null; }
    public function setAllowedIp(int $contestId, int $userId, ?string $ipAddress): void {}
    public function logIp(int $contestId, int $userId, string $ipAddress, string $action, array $metadata = []): void {}
    public function pendingIpChangeRequest(int $contestId, int $userId): ?ContestIpChangeRequest { return null; }
    public function ipChangeRequest(int $requestId): ?ContestIpChangeRequest { return null; }
    public function pendingIpChangeRequests(int $contestId): array { return []; }
    public function createIpChangeRequest(int $contestId, int $userId, string $requestedIp, ?string $previousIp, string $reason): int { return 1; }
    public function resolveIpChangeRequest(ContestIpChangeRequest $request, bool $approved, int $actorUserId): void {}
    public function storeDeletedSnapshot(int $contestId, string $title, string $snapshot, int $actorUserId): void {}
    public function removeDeletedSnapshot(int $contestId): void {}
}

final class D013ContestUsers implements WordPressUserGateway
{
    public function currentUser(): ?UserIdentity { return null; }
    public function findById(int $userId): ?UserIdentity { return $userId > 0 && $userId < 50 ? new UserIdentity($userId, 'user' . $userId, 'user' . $userId . '@example.test', '사용자 ' . $userId) : null; }
    public function findByLogin(string $userLogin): ?UserIdentity { return preg_match('/^user(\d+)$/', $userLogin, $m) === 1 ? $this->findById((int) $m[1]) : null; }
    public function findByEmail(string $email): ?UserIdentity { return null; }
    public function verifyCredentials(string $userLogin, string $password): ?UserIdentity { return null; }
    public function establishSession(int $userId, bool $remember): void {}
    public function createUser(string $userLogin, string $email, string $password, string $displayName, string $role): UserIdentity { throw new LogicException(); }
    public function updateUser(int $userId, string $email, string $displayName): UserIdentity { throw new LogicException(); }
    public function setRoles(int $userId, array $roles): void {}
    public function setPassword(int $userId, string $password): void {}
    public function invalidateSessions(int $userId): void {}
    public function requestPasswordReset(string $userLogin): void {}
    public function resetPasswordWithKey(string $userLogin, string $resetKey, string $newPassword): void {}
    public function deleteUser(int $userId): void {}
    public function findMany(array $userIds): array { return array_values(array_filter(array_map(fn (int $id) => $this->findById($id), $userIds))); }
}

$problems = new class implements SubmissionProblemProvider {
    public function findVisible(int $userId, int $problemId, ?ProblemAccessContext $context = null): ?SubmissionProblem { return new SubmissionProblem($problemId, '문제'); }
    public function findVisibleMany(int $userId, array $problemIds, ?ProblemAccessContext $context = null): array
    {
        $found = [];
        foreach ($problemIds as $id) {
            $found[$id] = new SubmissionProblem($id, '문제');
        }

        return $found;
    }
    public function listVisible(string $keyword = '', int $limit = 100): array { return []; }
    public function codePolicy(int $userId, int $problemId, ?ProblemAccessContext $context = null): SubmissionCodePolicy { throw new LogicException(); }
};
$projections = new class implements SubmissionProjectionProvider {
    public function byIds(int $actorUserId, string $actorUserLogin, array $submissionIds): array { return []; }
    public function search(int $actorUserId, string $actorUserLogin, SubmissionProjectionQuery $query): array { return []; }
    public function report(SubmissionProjectionQuery $query): array { return []; }
    public function searchAll(int $actorUserId, string $actorUserLogin, SubmissionProjectionQuery $query): array { return []; }
    public function reportAll(SubmissionProjectionQuery $query): array { return []; }
};
$clock = new class implements Clock {
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-01-01 00:30:00', new DateTimeZone('Asia/Seoul')); }
};
$groups = new class implements ChoiceProvider {
    public function isAvailable(): bool { return true; }
    public function choicesFor(int $userId, array $includedIds = []): array { return [7 => '한빛 그룹', 9 => '새빛 그룹']; }
};

$command = static fn (int $contestId, array $changes = []): ContestSaveCommand => new ContestSaveCommand(
    $contestId,
    (string) ($changes['title'] ?? '학급 대회'),
    '',
    '2026-01-02 00:00:00',
    '2026-01-02 01:00:00',
    (string) ($changes['visibility'] ?? 'public'),
    $changes['group_id'] ?? null,
    'participants',
    'private',
    5,
    10,
    'none',
    'standard_score_v1',
    'score_solved_time_v1',
    0,
    null,
    true,
    'penalty_before_accept',
    'none',
    [1000],
    [1000 => 100.0],
    $changes['managers'] ?? [],
    false,
    $changes['school'] ?? null
);

// Users: 1 site operator; 2 contest manager of school 5; 3 student of 5; 4 student of 8;
// 6 admin of school 8 without the capability; 7 teacher in 5 and 8; 9 default-school manager.
$schools = new D013ContestSchools(
    [2 => [5], 3 => [5], 4 => [8], 6 => [8], 7 => [5, 8]],
    [6 => [8]],
    [1]
);
$authorization = new D013ContestAuthorization([
    2 => ['oj_manage_contests', 'oj_create_contests'],
    7 => ['oj_create_contests'],
    9 => ['oj_manage_contests'],
]);
$judge = new D013ContestJudge();
$platform = new D013ContestPlatform();
$staff = new ContestStaffPolicy($platform, $authorization, $schools);
$service = new ContestService($judge, $platform, $staff, new D013ContestUsers(), $problems, $projections, new ContestRankingCalculator(), new ContestStatisticsCalculator(), $clock, $groups, $schools);

foreach ([100 => 5, 200 => 8, 300 => null] as $id => $school) {
    $judge->items[$id] = new Contest($id, '대회 ' . $id, '', '2026-01-01 02:00:00', '2026-01-01 03:00:00', false, false);
    $platform->settings[$id] = ContestSettings::fromRow(['contest_id' => $id, 'owner_user_id' => 7, 'school_id' => $school, 'visibility' => 'public']);
}
$ids = static fn (array $contests): array => array_map(static fn (Contest $c): int => $c->id(), $contests);

// Rule 2: the global capability covers the holder's schools; school admins act as managers.
$check($ids($service->managedBy(2)) === [100], '대회 관리 권한은 자기 학교 대회에만 적용되어야 합니다.');
$check($ids($service->managedBy(6)) === [200], '학교 관리자는 권한 없이도 자기 학교 대회를 관리해야 합니다.');
$check($ids($service->managedBy(1)) === [100, 200, 300], '사이트 운영자는 모든 대회를 봐야 합니다.');
$check($ids($service->managedBy(9)) === [300], '기본 학교 관리자는 기본 학교 대회만 관리해야 합니다.');
$check($ids($service->managedBy(7)) === [100, 200, 300], '소유자는 학교와 관계없이 자기 대회를 관리합니다.');
$check($service->canConfigure(6, 200, $platform->settings[200]) && ! $service->canConfigure(6, 100, $platform->settings[100]), '학교 관리자는 자기 학교 대회만 설정해야 합니다.');
$check($service->canArchive(2, $platform->settings[100]) && ! $service->canArchive(2, $platform->settings[200]), '보관 권한도 학교 범위여야 합니다.');
$check(! $service->canAccessConsoleRoute(2, 200, 'console.contests.edit'), '다른 학교 대회 수정 화면은 막아야 합니다.');
$fails(static fn () => $service->findManaged(200, 2), '권한', '다른 학교 대회는 관리할 수 없어야 합니다.');
$menu = new MenuDefinition('contests.index', '대회', null, 'console.contests.index', null, [], 0, null);
$menuRule = new ContestConsoleMenuAccessRule($service);
$check($menuRule->allows(6, $menu), '학교 관리자에게 대회 메뉴가 보여야 합니다.');
$check(! $menuRule->allows(3, $menu), '학생에게는 대회 메뉴가 보이면 안 됩니다.');
$judge->readFailure = new JudgeDatabaseNotConfigured();
$check(! $service->hasManagedContest(6) && ! $menuRule->allows(3, $menu), '미설정 상태에서 대회 관리 권한이 생기면 안 됩니다.');
$check($menuRule->allows(6, $menu), '학교 관리자의 별도 대회 콘솔 정책은 유지해야 합니다.');
try {
    $service->managedBy(6);
    $directReadFailed = false;
} catch (JudgeDatabaseNotConfigured) {
    $directReadFailed = true;
}
$check($directReadFailed, '대회 목록 직접 조회에서는 설정 누락을 감추지 않습니다.');
$judge->readFailure = new RuntimeException('storage unavailable');
try {
    $menuRule->allows(6, $menu);
    $errorReported = false;
} catch (RuntimeException $error) {
    $errorReported = $error === $judge->readFailure;
}
$check($errorReported, '설정된 저장소의 읽기 장애를 미설정으로 숨기면 안 됩니다.');
$judge->readFailure = null;

// Public contests are visible and joinable only inside their school.
$check($ids($service->visibleFor(3)) === [100], '공개 대회는 같은 학교 학생에게만 보여야 합니다.');
$check($ids($service->visibleFor(4)) === [200], '다른 학교 학생에게는 자기 학교 공개 대회만 보여야 합니다.');
$fails(static fn () => $service->findVisible(200, 3), '접근', '다른 학교 공개 대회는 열 수 없어야 합니다.');
$fails(static fn () => $service->participation(4, 100, 'request', 4), '직접 참여', '다른 학교 공개 대회에는 참여할 수 없어야 합니다.');
$service->participation(3, 100, 'request', 3);
$check($platform->participantStatus(100, 3) === 'active', '같은 학교 공개 대회에는 참여할 수 있어야 합니다.');

// Rule 1: new contests get the creator's school; several schools choose from their own.
$check($service->creatableSchoolChoices(7) === [5 => '학교 #5', 8 => '학교 #8'], '여러 학교 교사에게 소속 학교를 선택지로 보여야 합니다.');
$homeId = $service->save(7, 'user7', $command(0));
$check($platform->settings[$homeId]->schoolId() === 5, '새 대회는 만든 사람의 첫 학교에 속해야 합니다.');
$chosenId = $service->save(7, 'user7', $command(0, ['school' => 8]));
$check($platform->settings[$chosenId]->schoolId() === 8, '선택한 소속 학교에 대회를 만들어야 합니다.');
$fails(static fn () => $service->save(7, 'user7', $command(0, ['school' => 99])), '선택할 수 없는 학교', '소속이 아닌 학교는 거부해야 합니다.');
$service->save(7, 'user7', $command($chosenId, ['title' => '이름 변경', 'school' => 5]));
$check($platform->settings[$chosenId]->schoolId() === 8, '수정해도 학교는 바뀌지 않아야 합니다.');

// Rule 3: staff and the linked group come from the contest's school.
$fails(static fn () => $service->save(7, 'user7', $command(0, ['managers' => [4 => 'proctor']])), '다른 학교 사용자', '다른 학교 사용자를 감독자로 지정할 수 없어야 합니다.');
$service->save(7, 'user7', $command($homeId, ['managers' => [3 => 'reviewer']]));
$check($platform->roles[$homeId] === [3 => 'reviewer'], '같은 학교 사용자는 담당자로 지정할 수 있어야 합니다.');
$fails(static fn () => $service->save(7, 'user7', $command($homeId, ['managers' => [3 => 'reviewer', 6 => 'manager']])), '다른 학교 사용자', '다른 학교 관리자도 담당자로 추가할 수 없어야 합니다.');
$fails(static fn () => $service->save(7, 'user7', $command($homeId, ['visibility' => 'group_only', 'group_id' => 9])), '다른 학교의 그룹', '다른 학교 그룹은 연결할 수 없어야 합니다.');
$service->save(7, 'user7', $command($homeId, ['visibility' => 'group_only', 'group_id' => 7]));
$check($platform->settings[$homeId]->groupId() === 7, '같은 학교 그룹은 연결할 수 있어야 합니다.');

// Rule 4: a site with only the default school behaves as before.
$single = new D013ContestSchools([]);
$singleJudge = new D013ContestJudge();
$singlePlatform = new D013ContestPlatform();
$singleService = new ContestService($singleJudge, $singlePlatform, new ContestStaffPolicy($singlePlatform, $authorization, $single), new D013ContestUsers(), $problems, $projections, new ContestRankingCalculator(), new ContestStatisticsCalculator(), $clock, $groups, $single);
$legacyService = new ContestService($singleJudge, $singlePlatform, new ContestStaffPolicy($singlePlatform, $authorization), new D013ContestUsers(), $problems, $projections, new ContestRankingCalculator(), new ContestStatisticsCalculator(), $clock, $groups);
$singleJudge->items[400] = new Contest(400, '기존 대회', '', '2026-01-01 02:00:00', '2026-01-01 03:00:00', false, false);
$singlePlatform->settings[400] = ContestSettings::fromRow(['contest_id' => 400, 'owner_user_id' => 7, 'visibility' => 'public']);
foreach ([2, 3, 7, 9] as $user) {
    $check($ids($singleService->managedBy($user)) === $ids($legacyService->managedBy($user)), '기본 학교만 있으면 관리 대회가 그대로여야 합니다: ' . $user);
    $check($ids($singleService->visibleFor($user)) === $ids($legacyService->visibleFor($user)), '기본 학교만 있으면 공개 대회가 그대로여야 합니다: ' . $user);
}
$newId = $singleService->save(2, 'user2', $command(0, ['managers' => [3 => 'proctor']]));
$check($singlePlatform->settings[$newId]->schoolId() === null, '기본 학교 대회는 NULL로 저장해야 합니다.');

$reader=new \CodingPanda\OjPlatform\Kernel\Integration\Learning\ContestGradebookRows($service);
$beforeSettings=$platform->settings;$beforeContests=$judge->items;
$platform->settings[200]=ContestSettings::fromRow(array_replace($platform->settings[200]->snapshot(),['group_id'=>9]));
$platform->settings[100]=ContestSettings::fromRow(array_replace($platform->settings[100]->snapshot(),['group_id'=>7]));
$candidateQuery=['scope'=>'assessments','actor_id'=>2,'teacher'=>true,'view'=>'gradebook_candidates','group_ids'=>[7],'limit'=>100,'offset'=>0];
$candidates=$reader->query($candidateQuery,$consumed);
$check(array_column($candidates,'ref')===['contest:100','contest:'.$homeId]&&$consumed===2,'현재 학교의 기존 및 실제 생성한 그룹 연결 대회만 후보');
$check($candidates[0]['gradebook_default']===false&&$candidates[0]['url']==='/oj-console/contests/100/ranking','대회는 명시 선택이며 원래 교사 보고서로 연결');
$check($candidates[0]['gradebook_note']==='대회 결과는 원본에서 확인하세요. 확정 평가 기록이 없으면 점수를 표시하지 않습니다.','대회 원본과 확정 평가 기록이 없는 빈 점수의 의미 안내');
$check(!array_intersect(['student_id','score','state','rubric','metrics'],array_keys($candidates[0])),'대회 정답 수나 순위를 평가 점수로 변환하지 않음');
$check($reader->query(array_replace($candidateQuery,['view'=>'gradebook_selected']),$consumed)===[]&&$consumed===0,'연결된 공통 루브릭 확정 원장이 없으면 결과는 없음');
$check(!$reader->query(array_replace($candidateQuery,['group_ids'=>[0,9]])),'그룹 0과 다른 학교 대회 후보 차단');
$check(!$reader->query(array_replace($candidateQuery,['actor_id'=>3,'teacher'=>false])),'학생의 교사 후보 요청 차단');
$check($reader->query(array_replace($candidateQuery,['offset'=>1,'limit'=>1]))===[$candidates[1]]&&!$reader->query(array_replace($candidateQuery,['offset'=>2])),'대회 후보 페이지는 대회 단위');
$savedSettings=$platform->settings;
$reader->query($candidateQuery);
$check($platform->settings===$savedSettings&&$judge->items===$beforeContests,'대회 조회는 엔진 상태와 운영 설정 보존');
$platform->settings=$beforeSettings;
echo "D-013 대회 학교 범위 검사 통과: {$checks}개 확인\n";
