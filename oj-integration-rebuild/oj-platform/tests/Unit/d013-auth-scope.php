<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Auth\Application\AccountInputPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Application\AdminUserCreationService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopedPasswordResetTargetPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopedUserManagementTargetPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopedUserProfileQuery;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopedUserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserDirectoryService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AccountProtectionDiagnostic;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AuthTransaction;
use CodingPanda\OjPlatform\Modules\Auth\Contract\PasswordResetTargetDiagnostics;
use CodingPanda\OjPlatform\Modules\Auth\Contract\PasswordResetTargetPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserManagementTargetPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserPreferenceRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserProfileRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserSearchProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationRequirements;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserPreferences;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;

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

/** Users: 1 site operator; 2 user manager of school 5; 3 student of 5; 4 default-school user; 6 admin of 8; 7 teacher of 5 and 8. */
final class D013AuthSchools implements SchoolScope
{
    /** @var list<array{int, int, bool, int}> */
    public array $placed = [];
    /** @param array<int, list<int>> $members */
    public function __construct(public array $members = [2 => [5], 3 => [5], 6 => [8], 7 => [5, 8], 8 => [8]])
    {
    }
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? [0]; }
    public function adminSchoolKeysOf(int $userId): array { return $userId === 6 ? [8] : []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $userId === 1 || in_array($schoolKey, $this->adminSchoolKeysOf($userId), true); }
    public function userManagementSchoolKeysOf(int $userId): ?array { return $this->isSiteOperator($userId) ? null : array_values(array_unique(array_merge($this->schoolKeysOf($userId), $this->adminSchoolKeysOf($userId)))); }
    public function shareSchool(int $userId, int $otherUserId): bool { return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== []; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return $storedSchoolId ?? 0; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void
    {
        $this->placed[] = [$userId, $schoolKey, $asTeacher, $actorUserId];
    }
}

final class D013AuthUsers implements WordPressUserGateway
{
    /** @var array<int, UserIdentity> */
    public array $users = [];
    private int $next = 100;
    public function __construct()
    {
        foreach ([1, 2, 3, 4, 6, 7, 8] as $id) {
            $this->users[$id] = new UserIdentity($id, 'user' . $id, 'user' . $id . '@example.test', '사용자 ' . $id);
        }
    }
    public function currentUser(): ?UserIdentity { return null; }
    public function findById(int $userId): ?UserIdentity { return $this->users[$userId] ?? null; }
    public function findByLogin(string $userLogin): ?UserIdentity
    {
        foreach ($this->users as $user) {
            if ($user->userLogin() === $userLogin) {
                return $user;
            }
        }

        return null;
    }
    public function findByEmail(string $email): ?UserIdentity
    {
        foreach ($this->users as $user) {
            if (strcasecmp($user->email(), $email) === 0) {
                return $user;
            }
        }

        return null;
    }
    public function verifyCredentials(string $userLogin, string $password): ?UserIdentity { return $this->findByLogin($userLogin); }
    public function establishSession(int $userId, bool $remember): void {}
    public function createUser(string $userLogin, string $email, string $password, string $displayName, string $role): UserIdentity
    {
        $id = $this->next++;

        return $this->users[$id] = new UserIdentity($id, $userLogin, $email, $displayName, [$role]);
    }
    public function updateUser(int $userId, string $email, string $displayName): UserIdentity { throw new LogicException(); }
    public function setRoles(int $userId, array $roles): void {}
    public function setPassword(int $userId, string $password): void {}
    public function invalidateSessions(int $userId): void {}
    public function requestPasswordReset(string $userLogin): void {}
    public function resetPasswordWithKey(string $userLogin, string $resetKey, string $newPassword): void {}
    public function deleteUser(int $userId): void { unset($this->users[$userId]); }
    public function findMany(array $userIds): array { return array_values(array_filter(array_map(fn (int $id) => $this->users[$id] ?? null, $userIds))); }
}

class D013AuthProfiles implements UserProfileRepository
{
    /** @var array<int, UserProfile> */
    public array $profiles = [];
    public function find(int $userId): ?UserProfile { return $this->profiles[$userId] ?? null; }
    public function create(UserProfile $profile): void { $this->profiles[$profile->userId()] = $profile; }
    public function save(UserProfile $profile, ?int $changedByUserId = null): void { $this->profiles[$profile->userId()] = $profile; }
    public function recordLogin(int $userId): void {}
    public function saveRegistrationRequirements(int $userId, RegistrationRequirements $requirements): void {}
    public function registrationRequirements(int $userId): ?RegistrationRequirements { return null; }
    public function findPage(int $limit, int $offset = 0): array { return array_slice(array_values($this->profiles), $offset, $limit); }
    public function findByStatus(AccessStatus $status, int $limit, int $offset = 0): array { return $this->findFiltered(null, $status, $limit, $offset); }
    public function findFiltered(?array $userIds, ?AccessStatus $status, int $limit, int $offset = 0): array
    {
        return array_slice($this->matching($userIds, $status), $offset, $limit);
    }
    public function countFiltered(?array $userIds, ?AccessStatus $status): int { return count($this->matching($userIds, $status)); }
    /** @return list<UserProfile> */
    protected function matching(?array $userIds, ?AccessStatus $status): array
    {
        return array_values(array_filter(
            $this->profiles,
            static fn (UserProfile $p): bool => ($userIds === null || in_array($p->userId(), $userIds, true))
                && ($status === null || $p->accessStatus() === $status)
        ));
    }
}

final class D013AuthScopedProfiles extends D013AuthProfiles implements SchoolScopedUserProfileQuery
{
    /** @var list<list<int>> */
    public array $queries = [];
    public function __construct(private readonly SchoolScope $schools)
    {
    }
    public function findFilteredInSchools(?array $userIds, ?AccessStatus $status, array $schoolKeys, int $limit, int $offset = 0): array
    {
        $this->queries[] = $schoolKeys;

        return array_slice($this->inSchools($userIds, $status, $schoolKeys), $offset, $limit);
    }
    public function countFilteredInSchools(?array $userIds, ?AccessStatus $status, array $schoolKeys): int
    {
        return count($this->inSchools($userIds, $status, $schoolKeys));
    }
    /** @return list<UserProfile> */
    private function inSchools(?array $userIds, ?AccessStatus $status, array $schoolKeys): array
    {
        return array_values(array_filter(
            $this->matching($userIds, $status),
            fn (UserProfile $p): bool => array_intersect($this->schools->schoolKeysOf($p->userId()), $schoolKeys) !== []
        ));
    }
}

$schools = new D013AuthSchools();
$users = new D013AuthUsers();
$search = new class implements UserSearchProvider {
    public function searchUserIds(string $keyword, int $limit = 500): array { return $keyword === '학생' ? [3, 4, 8] : []; }
};
$fillProfiles = static function (D013AuthProfiles $profiles): D013AuthProfiles {
    foreach ([1, 2, 3, 4, 6, 7, 8] as $id) {
        $profiles->create(new UserProfile($id, null, null, $id === 8 ? AccessStatus::Pending : AccessStatus::Active, false));
    }

    return $profiles;
};
$identity = static fn (int $id): UserIdentity => $users->findById($id) ?? throw new LogicException();

// Target policies: shared school or site operator, on top of the existing checks.
$allowAll = new class implements UserManagementTargetPolicy, UserRoleAssignmentPolicy {
    public function allows(int $actorUserId, UserIdentity $target, string $capability = 'oj_edit_users'): bool { return true; }
};
$management = new SchoolScopedUserManagementTargetPolicy($allowAll, $schools);
$roles = new SchoolScopedUserRoleAssignmentPolicy($allowAll, $schools);
$check($management->allows(2, $identity(3)) && ! $management->allows(2, $identity(4)), '사용자 관리자는 같은 학교 사용자만 관리해야 합니다.');
$check($management->allows(1, $identity(4)) && $management->allows(1, $identity(6)), '사이트 운영자는 모든 사용자를 관리해야 합니다.');
$check($management->allows(6, $identity(8), 'oj_approve_user_registrations') && ! $management->allows(6, $identity(3), 'oj_approve_user_registrations'), '학교 관리자는 자기 학교 가입만 승인해야 합니다.');
$check($management->allows(7, $identity(3)) && $management->allows(7, $identity(8)), '여러 학교 교사는 소속 학교 모두의 사용자를 관리해야 합니다.');
$check($roles->allows(2, $identity(3)) && ! $roles->allows(2, $identity(6)), '역할 변경도 같은 학교 사용자만 가능해야 합니다.');
$denyInner = new class implements UserManagementTargetPolicy {
    public function allows(int $actorUserId, UserIdentity $target, string $capability = 'oj_edit_users'): bool { return false; }
};
$check(! (new SchoolScopedUserManagementTargetPolicy($denyInner, $schools))->allows(2, $identity(3)), '기존 보호 규칙은 그대로 적용되어야 합니다.');

$innerReset = new class implements PasswordResetTargetPolicy, PasswordResetTargetDiagnostics {
    public function allows(int $actorUserId, UserIdentity $target, UserProfile $profile): bool { return true; }
    public function protectsTarget(UserIdentity $target): bool { return $target->userId() === 1; }
    public function inspectTarget(UserIdentity $target): AccountProtectionDiagnostic { return new AccountProtectionDiagnostic(false, 'not_protected'); }
};
$reset = new SchoolScopedPasswordResetTargetPolicy($innerReset, $schools);
$profile = new UserProfile(4, null, null, AccessStatus::Active, false);
$check(! $reset->allows(2, $identity(4), $profile) && $reset->allows(1, $identity(4), $profile), '비밀번호 초기화는 같은 학교 사용자만 가능해야 합니다.');
$check($reset->protectsTarget($identity(1)) && ! $reset->inspectTarget($identity(4))->isProtected(), '보호 계정 진단은 그대로 전달해야 합니다.');

// Directory: list, count and detail limited to shared schools (fallback scan and SQL filter path).
foreach ([new D013AuthProfiles(), new D013AuthScopedProfiles($schools)] as $store) {
    $directory = new UserDirectoryService($fillProfiles($store), $users, $search, $schools);
    $listed = static fn (array $managed): array => array_map(static fn ($m): int => $m->identity()->userId(), $managed);
    $kind = $store instanceof SchoolScopedUserProfileQuery ? 'SQL' : '탐색';
    $check($listed($directory->pageFor(2, null)) === [2, 3, 7], $kind . ': 같은 학교 사용자만 목록에 보여야 합니다.');
    $check($directory->countFor(2, null) === 3, $kind . ': 목록 수도 학교 범위여야 합니다.');
    $check($listed($directory->pageFor(1, null)) === [1, 2, 3, 4, 6, 7, 8] && $directory->countFor(1, null) === 7, $kind . ': 사이트 운영자는 모두 봐야 합니다.');
    $check($listed($directory->pageFor(4, null)) === [1, 4], $kind . ': 기본 학교 사용자는 학교가 없는 사람만 봐야 합니다.');
    $check($listed($directory->pageFor(6, AccessStatus::Pending)) === [8] && $directory->countFor(2, AccessStatus::Pending) === 0, $kind . ': 승인 대기 목록도 학교 범위여야 합니다.');
    $check($listed($directory->pageFor(7, null, 50, 0, '학생')) === [3, 8], $kind . ': 검색 결과도 학교 범위여야 합니다.');
    $check($listed($directory->pageFor(7, null, 1, 1)) === [3], $kind . ': 쪽 나눔이 학교 범위 안에서 동작해야 합니다.');
    $check($directory->findFor(2, 3) !== null && $directory->findFor(2, 4) === null && $directory->findFor(1, 4) !== null, $kind . ': 다른 학교 사용자 상세는 찾을 수 없어야 합니다.');
    $check($directory->find(4) !== null && count($directory->page(null)) === 7, $kind . ': 범위 없는 조회는 기존과 같아야 합니다.');
}
$single = new D013AuthSchools([]);
$singleDirectory = new UserDirectoryService($fillProfiles(new D013AuthProfiles()), $users, $search, $single);
$check(count($singleDirectory->pageFor(2, null)) === 7 && $singleDirectory->countFor(2, null) === 7, '기본 학교만 있으면 모든 사용자가 보여야 합니다.');

// New accounts made by non-operators join the maker's home school.
$creation = new AdminUserCreationService(
    $users,
    new D013AuthProfiles(),
    new class implements UserPreferenceRepository {
        /** @var array<int, UserPreferences> */
        public array $items = [];
        public function find(int $userId): ?UserPreferences { return $this->items[$userId] ?? null; }
        public function save(UserPreferences $preferences): void { $this->items[$preferences->userId()] = $preferences; }
    },
    new AccountInputPolicy(),
    new class implements AuthTransaction {
        public function begin(): void {}
        public function commit(): void {}
        public function rollBack(): void {}
    },
    $schools
);
$student = $creation->create('newstudent', 'newstudent@example.test', 'Strong-pass-1234', '새 학생', null, null, 'subscriber', 7);
$check($schools->placed === [[$student->userId(), 5, false, 7]], '교사가 만든 학생 계정은 교사의 첫 학교 학생이어야 합니다.');
$teacher = $creation->createIdempotently('newteacher', 'newteacher@example.test', 'Strong-pass-1234', '새 교사', null, null, 'oj_teacher', 6);
$check($schools->placed[1] === [$teacher->userId(), 8, true, 6], '운영 역할을 받은 계정은 교사로 배치해야 합니다.');
$creation->createIdempotently('newteacher', 'newteacher@example.test', 'Strong-pass-1234', '새 교사', null, null, 'oj_teacher', 6);
$check(count($schools->placed) === 3 && $schools->placed[2][0] === $teacher->userId(), '재시도한 일괄 등록도 같은 계정을 배치해야 합니다(배치는 멱등).');
$creation->create('opmade', 'opmade@example.test', 'Strong-pass-1234', '운영자 생성', null, null, 'subscriber', 1);
$creation->create('nobodymade', 'nobodymade@example.test', 'Strong-pass-1234', '행위자 없음', null, null, 'subscriber');
$creation->provisionLearner('learner', 'learner@example.test', 'Strong-pass-1234', '학습자');
$check(count($schools->placed) === 3, '사이트 운영자와 행위자 없는 생성은 기본 학교에 남아야 합니다.');

echo "D-013 사용자 관리 학교 범위 검사 통과: {$checks}개 확인\n";
