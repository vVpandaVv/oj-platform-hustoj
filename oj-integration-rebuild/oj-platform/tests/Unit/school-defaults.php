<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolDefaultsService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ChangeLogRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolDefaultsRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;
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
    try { $action(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
};

$store = new class implements SchoolDefaultsRepository {
    public array $defaults = [];
    public array $variants = [];
    public function findDefault(string $owner, string $key, int $schoolKey): ?array { return $this->defaults["$owner|$key|$schoolKey"] ?? null; }
    public function saveDefault(string $owner, string $key, int $schoolKey, int $revision, string $value, int $actorUserId): void
    { $this->defaults["$owner|$key|$schoolKey"] = ['revision' => $revision, 'value' => $value, 'updated_by' => $actorUserId, 'updated_at' => 'now']; }
    public function findVariant(string $owner, string $key, int $schoolKey, int $userId): ?array { return $this->variants["$owner|$key|$schoolKey|$userId"] ?? null; }
    public function saveVariant(string $owner, string $key, int $schoolKey, int $userId, int $baseRevision, string $value, bool $active): void
    { $this->variants["$owner|$key|$schoolKey|$userId"] = ['base_revision' => $baseRevision, 'value' => $value, 'active' => $active, 'updated_at' => 'now']; }
    public function setVariantActive(string $owner, string $key, int $schoolKey, int $userId, bool $active): void
    { $this->variants["$owner|$key|$schoolKey|$userId"]['active'] = $active; }
    public function activeVariants(string $owner, string $key, int $schoolKey): array
    {
        $out = [];
        foreach ($this->variants as $id => $v) {
            [$o, $k, $s, $u] = explode('|', $id);
            if ($o === $owner && $k === $key && (int) $s === $schoolKey && $v['active']) { $out[] = ['user_id' => (int) $u] + $v; }
        }
        return $out;
    }
};
// School 5: admin 7, teachers 11 and 12. Teacher 20 belongs to another school.
$scope = new class implements SchoolScope {
    public function isSiteOperator(int $userId): bool { return false; }
    public function schoolKeysOf(int $userId): array { return $userId === 20 ? [6] : [5]; }
    public function adminSchoolKeysOf(int $userId): array { return $userId === 7 ? [5] : []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->adminSchoolKeysOf($userId), true); }
    public function userManagementSchoolKeysOf(int $userId): ?array { return $this->adminSchoolKeysOf($userId); }
    public function shareSchool(int $userId, int $otherUserId): bool { return true; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return (int) $storedSchoolId; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
};
$log = new class implements ChangeLogRepository {
    public array $rows = [];
    public array $notices = [];
    public function record(array $row): int { $this->rows[] = $row; return count($this->rows); }
    public function notify(int $changeId, array $recipientUserIds): void { foreach ($recipientUserIds as $u) { $this->notices[] = [$changeId, $u]; } }
    public function find(int $changeId): ?ChangeRecord { return null; }
    public function recent(?array $schoolIds, int $limit, int $offset): array { return []; }
    public function inbox(int $userId, int $limit): array { return []; }
    public function unreadCount(int $userId): int { return count(array_filter($this->notices, static fn ($n) => $n[1] === $userId)); }
    public function markAllRead(int $userId): void {}
    public function usersWithCapability(array $capabilities): array { return []; }
};
$schools = new class implements SchoolRepository {
    public function all(): array { return []; }
    public function find(int $schoolId): ?School { return null; }
    public function defaultSchool(): ?School { return null; }
    public function create(string $name, bool $isDefault, int $actorUserId): int { return 0; }
    public function update(int $schoolId, string $name, string $status): void {}
    public function members(int $schoolId, int $limit, int $offset): array { return $schoolId === 5 ? [new SchoolMember(5, 7, SchoolRole::Admin), new SchoolMember(5, 8, SchoolRole::Admin)] : []; }
    public function memberCounts(): array { return []; }
    public function membershipsOf(int $userId): array { return []; }
    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void {}
    public function removeMember(int $schoolId, int $userId): void {}
};
$permissions = new class implements Authorization {
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool { return false; }
    public function canAny(int $userId, array $capabilities): bool { return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$service = new SchoolDefaultsService($store, $scope, new ChangeLogService($log, $schools, $scope, $permissions));
$O = 'addon:edu_games';
$K = 'closed_games';
$builtIn = ['binary' => true, 'cipher' => true, 'device' => true];

// Before anything is saved everyone gets the built-in value.
$check($service->effectiveValue($O, $K, 11, 5, $builtIn) === $builtIn && $service->schoolValue($O, $K, 5, $builtIn)['revision'] === 0, '저장 전에는 기본값을 씁니다.');

// Only the school's admins change the school default.
$fails(static fn () => $service->saveSchoolValue(11, $O, $K, '게임 공개', 5, $builtIn), '교사는 학교 기본값을 바꿀 수 없습니다.');
$v1 = $service->saveSchoolValue(7, $O, $K, '게임 공개', 5, ['binary' => true, 'cipher' => true, 'device' => false]);
$check($v1 === 1 && $service->effectiveValue($O, $K, 11, 5, $builtIn)['device'] === false, '학교 기본값 v1을 모든 교사가 따릅니다.');
$check($log->unreadCount(8) === 1 && $log->unreadCount(7) === 0, '다른 학교 관리자에게 알립니다.');

// A teacher's save forks from v1; the school default stays.
$service->saveOwnValue(11, $O, $K, 5, ['binary' => true, 'cipher' => false, 'device' => false]);
$state = $service->stateFor($O, $K, 11, 5, $builtIn);
$check($state->usingOwn() && $state->baseRevision() === 1 && $state->changedKeys() === ['cipher'], '교사 저장은 v1에서 갈라진 내 버전이 됩니다.');
$check($service->effectiveValue($O, $K, 12, 5, $builtIn)['cipher'] === true, '다른 교사는 여전히 학교 기본값을 씁니다.');
$fails(static fn () => $service->saveOwnValue(20, $O, $K, 5, []), '다른 학교 교사는 이 학교 설정을 고칠 수 없습니다.');

// The school default moves on: the forked teacher is told, nothing is overwritten.
$service->saveSchoolValue(7, $O, $K, '게임 공개', 5, ['binary' => false, 'cipher' => true, 'device' => false]);
$state = $service->stateFor($O, $K, 11, 5, $builtIn);
$check($state->schoolChangedSinceFork() && $state->effectiveValue()['cipher'] === false && $state->effectiveValue()['binary'] === true, '학교 기본값이 바뀌어도 내 버전은 그대로입니다.');
$check($log->unreadCount(11) === 1, '분기한 교사에게 학교 기본값 변경을 알립니다.');
$service->saveOwnValue(11, $O, $K, 5, ['binary' => true, 'cipher' => false, 'device' => true]);
$check($service->stateFor($O, $K, 11, 5, $builtIn)->baseRevision() === 1, '내 버전을 다시 고쳐도 분기 시점은 그대로입니다.');

// Back to the school default, then restore.
$service->returnToSchool(11, $O, $K, 5);
$state = $service->stateFor($O, $K, 11, 5, $builtIn);
$check(! $state->usingOwn() && $state->hasOwn() && $state->effectiveValue()['binary'] === false, '돌아가면 학교 기본값을 따르고 내 버전은 남습니다.');
$service->restoreOwn(11, $O, $K, 5);
$check($service->stateFor($O, $K, 11, 5, $builtIn)->effectiveValue()['device'] === true, '이전 내 버전을 다시 쓸 수 있습니다.');
$fails(static fn () => $service->restoreOwn(12, $O, $K, 5), '내 버전이 없으면 되살릴 수 없습니다.');

// A new fork after returning starts from the current school revision.
$service->returnToSchool(11, $O, $K, 5);
$service->saveOwnValue(11, $O, $K, 5, ['binary' => false, 'cipher' => false, 'device' => false]);
$check($service->stateFor($O, $K, 11, 5, $builtIn)->baseRevision() === 2, '돌아간 뒤 새로 고치면 지금 학교 판에서 다시 갈라집니다.');

// Fork status is for school admins.
$status = $service->forkStatus(7, $O, $K, 5);
$check(count($status) === 1 && $status[0]['user_id'] === 11 && $status[0]['changed_keys'] === ['cipher'], '학교 관리자는 분기 현황을 봅니다.');
$fails(static fn () => $service->forkStatus(11, $O, $K, 5), '교사는 분기 현황을 볼 수 없습니다.');

echo "D-013 학교 기본값·교사 분기 검사 통과: {$checks}개 확인\n";
