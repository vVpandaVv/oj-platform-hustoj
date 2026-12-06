<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;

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
$fails = static function (callable $action, string $message) use (&$checks): void {
    ++$checks;
    try {
        $action();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($message);
};

$repository = new class implements SchoolRepository {
    /** @var array<int, array<string, mixed>> */
    public array $schools = [];
    /** @var array<string, SchoolMember> */
    public array $members = [];
    private int $next = 1;
    public function all(): array
    {
        $rows = array_values($this->schools);
        usort($rows, static fn ($a, $b) => [$b['is_default'], $a['name']] <=> [$a['is_default'], $b['name']]);
        return array_map(static fn ($row) => School::fromRow($row), $rows);
    }
    public function find(int $schoolId): ?School { return isset($this->schools[$schoolId]) ? School::fromRow($this->schools[$schoolId]) : null; }
    public function defaultSchool(): ?School
    {
        foreach ($this->schools as $row) { if ($row['is_default'] === 1) { return School::fromRow($row); } }
        return null;
    }
    public function create(string $name, bool $isDefault, int $actorUserId): int
    {
        $id = $this->next++;
        $this->schools[$id] = ['id' => $id, 'name' => $name, 'status' => 'active', 'is_default' => $isDefault ? 1 : 0];
        return $id;
    }
    public function update(int $schoolId, string $name, string $status): void { $this->schools[$schoolId]['name'] = $name; $this->schools[$schoolId]['status'] = $status; }
    public function members(int $schoolId, int $limit, int $offset): array
    { return array_values(array_filter($this->members, static fn (SchoolMember $m) => $m->schoolId() === $schoolId)); }
    public function memberCounts(): array
    {
        $counts = [];
        foreach ($this->members as $m) { $counts[$m->schoolId()][$m->role()->value] = ($counts[$m->schoolId()][$m->role()->value] ?? 0) + 1; }
        return $counts;
    }
    public function membershipsOf(int $userId): array
    { return array_values(array_filter($this->members, static fn (SchoolMember $m) => $m->userId() === $userId)); }
    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void
    { $this->members[$schoolId . ':' . $userId] = new SchoolMember($schoolId, $userId, $role); }
    public function removeMember(int $schoolId, int $userId): void { unset($this->members[$schoolId . ':' . $userId]); }
};
$users = new class implements WordPressUserGateway {
    private array $byLogin = [];
    public function __construct()
    {
        foreach (['kim' => 11, 'lee' => 12, 'park' => 13] as $login => $id) {
            $this->byLogin[$login] = new UserIdentity($id, $login, $login . '@example.test', $login);
        }
    }
    public function currentUser(): ?UserIdentity { return null; }
    public function findById(int $userId): ?UserIdentity { foreach ($this->byLogin as $u) { if ($u->userId() === $userId) { return $u; } } return null; }
    public function findByLogin(string $userLogin): ?UserIdentity { return $this->byLogin[$userLogin] ?? null; }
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
    public function findMany(array $userIds): array { return array_values(array_filter(array_map(fn ($id) => $this->findById($id), $userIds))); }
};
$permissions = new class implements Authorization {
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool { return $userId === 1 && $capability === 'oj_manage_schools'; }
    public function canAny(int $userId, array $capabilities): bool { foreach ($capabilities as $c) { if ($this->can($userId, $c)) { return true; } } return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$service = new SchoolService($repository, $users, $permissions);

// The default school exists before anyone saves it.
$list = $service->list();
$check(count($list) === 1 && $list[0]->isDefault() && $list[0]->id() === 0 && $list[0]->name() === '기본 학교', '저장 전에도 기본 학교가 보여야 합니다.');
$fails(static fn () => $service->assign(1, 0, ['kim'], SchoolRole::Admin), '저장 전 기본 학교에는 배정할 수 없어야 합니다.');

// Only site operators manage schools.
$fails(static fn () => $service->save(2, 0, '한빛중학교', 'active'), '사이트 운영자가 아니면 학교를 만들 수 없어야 합니다.');
$fails(static fn () => $service->save(1, 0, '   ', 'active'), '빈 학교 이름은 거부해야 합니다.');

$defaultId = $service->save(1, -1, '우리 지역 공용', 'active');
$check($service->find(0)?->id() === $defaultId && $service->find(0)?->name() === '우리 지역 공용', '기본 학교를 처음 저장하면 실제 학교가 됩니다.');
$check(count($service->list()) === 1, '기본 학교를 저장해도 가상 기본 학교가 중복되지 않아야 합니다.');
$fails(static fn () => $service->save(1, $defaultId, '우리 지역 공용', 'closed'), '기본 학교는 닫을 수 없어야 합니다.');

$hanbit = $service->save(1, 0, '한빛중학교', 'active');
$saebit = $service->save(1, 0, '새빛고등학교', 'active');
$check(count($service->list()) === 3, '학교 세 곳이 보여야 합니다.');

// Teachers and admins may belong to several schools; students to one.
$result = $service->assign(1, $hanbit, ["kim\n", 'lee', 'nobody', 'kim'], SchoolRole::Teacher);
$check($result['assigned'] === 2 && $result['missing'] === ['nobody'], '찾은 아이디만 배정하고 못 찾은 아이디를 알려야 합니다.');
$service->assign(1, $saebit, ['kim'], SchoolRole::Admin);
$check(count($repository->membershipsOf(11)) === 2, '교사는 여러 학교에 속할 수 있어야 합니다.');

$service->assign(1, $hanbit, ['park'], SchoolRole::Student);
$service->assign(1, $saebit, ['park'], SchoolRole::Student);
$parks = $repository->membershipsOf(13);
$check(count($parks) === 1 && $parks[0]->schoolId() === $saebit, '학생은 한 학교에만 속해야 합니다.');
$fails(static fn () => $service->assign(1, $hanbit, ['park'], SchoolRole::Teacher), '다른 학교 학생을 교사로 배정하면 먼저 정리하라고 알려야 합니다.');

$service->save(1, $hanbit, '한빛중학교', 'closed');
$fails(static fn () => $service->assign(1, $hanbit, ['lee'], SchoolRole::Teacher), '닫힌 학교에는 배정할 수 없어야 합니다.');

$check($service->remove(1, $saebit, [13, 0]) === 1 && $repository->membershipsOf(13) === [], '뺀 학생은 다시 기본 학교에 속해야 합니다.');
$counts = $service->memberCounts();
$check(($counts[$hanbit]['teacher'] ?? 0) === 2 && ($counts[$saebit]['admin'] ?? 0) === 1, '학교별 구성원 수를 세야 합니다.');

// Phase 2: school scope answers.
$scope = new \CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopeService($repository, $permissions);
$check($scope->schoolKeysOf(99) === [0] && $scope->homeSchoolKey(99) === 0, '학교가 없는 사람은 기본 학교 소속입니다.');
$check($scope->keyOf(null) === 0 && $scope->keyOf($defaultId) === 0 && $scope->keyOf($hanbit) === $hanbit, '저장된 학교 번호를 학교 키로 바꿔야 합니다.');
$check($scope->storedIdOf(0) === null && $scope->storedIdOf($saebit) === $saebit, '기본 학교는 NULL로 저장합니다.');
$check($scope->schoolKeysOf(11) === [$hanbit, $saebit] && $scope->adminSchoolKeysOf(11) === [$saebit], '여러 학교 교사의 학교와 관리 학교를 알아야 합니다.');
$check($scope->homeSchoolKey(11) === $saebit && $scope->homeSchoolKey(12) === $hanbit, '학교 관리자는 관리하는 학교에, 다른 사람은 첫 학교에 만듭니다.');
$check($scope->userManagementSchoolKeysOf(11) === [$saebit] && $scope->userManagementSchoolKeysOf(12) === [] && $scope->userManagementSchoolKeysOf(1) === null,
    '학교 관리자는 관리하는 학교 사용자만, 사이트 운영자는 모두 관리합니다.');
$adminCaps = new \CodingPanda\OjPlatform\Modules\Auth\Application\SchoolAdminCapabilities($scope);
$check($adminCaps->implies(11, 'oj_manage_users') && $adminCaps->implies(11, 'oj_access_console') && ! $adminCaps->implies(12, 'oj_manage_users'),
    '학교 관리자만 사용자 관리 권한을 가진 것으로 봅니다.');
$check(! $adminCaps->implies(11, 'oj_manage_roles') && ! $adminCaps->implies(11, 'oj_manage_schools') && ! $adminCaps->implies(11, 'oj_view_deleted_users'),
    '역할·학교·삭제 사용자 권한은 학교 관리자에게 주지 않습니다.');
$check($scope->administers(11, $saebit) && ! $scope->administers(11, $hanbit) && $scope->administers(1, $hanbit), '학교 관리자와 사이트 운영자만 학교 전체를 다룹니다.');
$check($scope->shareSchool(11, 12) && ! $scope->shareSchool(12, 99), '같은 학교인지 알아야 합니다.');

echo "D-013 학교 단위 검사 통과: {$checks}개 확인\n";
