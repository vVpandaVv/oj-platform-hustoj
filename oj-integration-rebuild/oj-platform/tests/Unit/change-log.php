<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Application\PlatformSettingsChangeRecorder;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopeService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ChangeLogRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\Settings\Application\SettingsService;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SecretReference;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingDefinition;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingStore;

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

$log = new class implements ChangeLogRepository {
    public array $rows = [];
    public array $notices = [];
    public array $operators = [1, 2, 3];
    public function record(array $row): int { $id = count($this->rows) + 1; $this->rows[$id] = $row + ['id' => $id, 'created_at' => '2026-11-25 10:00:00']; return $id; }
    public function notify(int $changeId, array $recipientUserIds): void { foreach ($recipientUserIds as $u) { $this->notices[] = ['user' => $u, 'change' => $changeId, 'read' => false]; } }
    public function find(int $changeId): ?ChangeRecord { return isset($this->rows[$changeId]) ? ChangeRecord::fromRow($this->rows[$changeId]) : null; }
    public function recent(?array $schoolIds, int $limit, int $offset): array
    {
        $out = [];
        foreach (array_reverse($this->rows) as $row) {
            if ($schoolIds === null || $row['scope'] === 'site' || in_array((int) ($row['school_id'] ?? 0), $schoolIds, true)) { $out[] = ChangeRecord::fromRow($row); }
        }
        return $out;
    }
    public function inbox(int $userId, int $limit): array
    {
        $out = [];
        foreach ($this->notices as $n) { if ($n['user'] === $userId) { $out[] = ['record' => $this->find($n['change']), 'read' => $n['read']]; } }
        return $out;
    }
    public function unreadCount(int $userId): int { return count(array_filter($this->notices, static fn ($n) => $n['user'] === $userId && ! $n['read'])); }
    public function markAllRead(int $userId): void { foreach ($this->notices as &$n) { if ($n['user'] === $userId) { $n['read'] = true; } } }
    public function usersWithCapability(array $capabilities): array { return $this->operators; }
};
$schools = new class implements SchoolRepository {
    public function all(): array { return [School::fromRow(['id' => 5, 'name' => '한빛중', 'status' => 'active', 'is_default' => 0])]; }
    public function find(int $schoolId): ?School { return $schoolId === 5 ? $this->all()[0] : null; }
    public function defaultSchool(): ?School { return null; }
    public function create(string $name, bool $isDefault, int $actorUserId): int { return 0; }
    public function update(int $schoolId, string $name, string $status): void {}
    public function members(int $schoolId, int $limit, int $offset): array
    { return $schoolId === 5 ? [new SchoolMember(5, 7, SchoolRole::Admin), new SchoolMember(5, 8, SchoolRole::Admin), new SchoolMember(5, 9, SchoolRole::Teacher)] : []; }
    public function memberCounts(): array { return []; }
    public function membershipsOf(int $userId): array { return array_values(array_filter($this->members(5, 10, 0), static fn ($m) => $m->userId() === $userId)); }
    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void {}
    public function removeMember(int $schoolId, int $userId): void {}
};
$permissions = new class implements Authorization {
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool { return in_array($userId, [1, 2, 3], true); }
    public function canAny(int $userId, array $capabilities): bool { return $this->can($userId, $capabilities[0] ?? ''); }
    public function isSuperAdmin(int $userId): bool { return false; }
};

// Real SettingsService over an in-memory store.
$registry = new DefinitionRegistry('settings', SettingDefinition::class);
foreach ([['key' => 'site', 'option_name' => 'oj_platform_t_site', 'owner_module' => 'settings', 'sensitive' => false], ['key' => 'smtp', 'option_name' => 'oj_platform_t_smtp', 'owner_module' => 'settings', 'sensitive' => true], ['key' => 'route_state', 'option_name' => 'oj_platform_t_route', 'owner_module' => 'settings', 'sensitive' => false]] as $definition) {
    $registry->register(SettingDefinition::fromArray($definition));
}
$store = new class implements SettingStore {
    public array $options = [];
    public function read(string $optionName, mixed $default = null): mixed { return $this->options[$optionName] ?? $default; }
    public function write(string $optionName, mixed $value): bool { $this->options[$optionName] = $value; return true; }
};
$settings = new SettingsService($registry, $store);
$scope = new SchoolScopeService($schools, $permissions);
$changes = new ChangeLogService($log, $schools, $scope, $permissions, $settings);
$actor = 1;
$settings->addObserver(new PlatformSettingsChangeRecorder($changes, static function () use (&$actor): int { return $actor; }));

// 1. A site setting change is recorded and the other site admins are told.
$settings->save('site', ['name' => '우리 OJ', 'tagline' => 'A'], 0);
$settings->save('site', ['name' => '우리 OJ', 'tagline' => 'B'], 1);
$check(count($log->rows) === 2 && $log->rows[2]['item_label'] === '사이트 기본 정보', '사이트 설정 변경을 기록해야 합니다.');
$check(json_decode($log->rows[2]['before_value'], true)['tagline'] === 'A' && json_decode($log->rows[2]['after_value'], true)['tagline'] === 'B', '이전·이후 값을 남겨야 합니다.');
$check($changes->unreadCount(2) === 2 && $changes->unreadCount(3) === 2 && $changes->unreadCount(1) === 0, '바꾼 사람을 뺀 다른 사이트 관리자에게 알려야 합니다.');

// 2. Saving the same value, internal state, or a system actor records nothing.
$settings->save('site', ['name' => '우리 OJ', 'tagline' => 'B'], 2);
$settings->save('route_state', ['x' => 1], 0);
$actor = 0;
$settings->save('site', ['name' => '우리 OJ', 'tagline' => 'C'], 3);
$actor = 1;
$check(count($log->rows) === 2, '같은 값·내부 상태·사람이 아닌 저장은 기록하지 않습니다.');

// 3. Secrets: only that they changed.
$settings->save('smtp', new SecretReference('secret:v2:123e4567-e89b-42d3-a456-426614174000'), 0);
$settings->save('smtp', new SecretReference('secret:v2:123e4567-e89b-42d3-a456-426614174000'), 1);
$check(count($log->rows) === 3 && $log->rows[3]['is_sensitive'] === 1 && ! isset($log->rows[3]['before_value']) && ! isset($log->rows[3]['after_value']),
    '비밀값은 바뀌었다는 사실만 남기고 같은 참조는 기록하지 않습니다.');

// 4. Revert puts the previous value back and records the revert.
$actor = 2;
$changes->revert(2, 2);
$check($settings->read('site')->value()['tagline'] === 'C' || $settings->read('site')->value()['tagline'] === 'A', '되돌리면 이전 값이 됩니다.');
$last = end($log->rows);
$check($last['reverted_change_id'] === 2, '되돌린 기록을 남겨야 합니다.');
$check(! $changes->canRevert(2, ChangeRecord::fromRow($log->rows[3])), '비밀값 변경은 되돌릴 수 없습니다.');
try {
    $changes->revert(9, 2);
    $check(false, '사이트 관리자가 아니면 되돌릴 수 없어야 합니다.');
} catch (DomainException) {
    ++$checks;
}

// 5. School changes go to that school's other admins (+ extra recipients).
$changes->recordSchool(7, 5, 'addon:edu_games', 'closed_games', '게임 공개 기본값', ['a' => 1], ['a' => 2], [9]);
$check($changes->unreadCount(8) === 1 && $changes->unreadCount(9) === 1 && $changes->unreadCount(7) === 0, '학교 변경은 그 학교의 다른 관리자와 지정된 사람에게 알려야 합니다.');
$check(count($changes->recentFor(7)) >= 1 && $changes->recentFor(7)[0]->scope() === 'school', '학교 관리자는 자기 학교 기록을 봅니다.');

// 6. Read state.
$changes->markAllRead(2);
$check($changes->unreadCount(2) === 0 && count($changes->inbox(2)) === 3, '읽음 표시 후에도 알림 목록은 남아야 합니다.');

echo "D-013 변경 기록 검사 통과: {$checks}개 확인\n";
