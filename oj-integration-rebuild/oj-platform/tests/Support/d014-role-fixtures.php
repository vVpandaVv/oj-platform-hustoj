<?php

declare(strict_types=1);

/*
 * D-014 test doubles: an in-memory WordPress role/user capability store that
 * serves both the platform's RoleStore and the addon capability gateway, so
 * every path sees the same grants.
 */

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCatalogEntry;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifest;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AttemptLimiter;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ChangeLogRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CustomRoleMetadataStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RoleStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityDefinition;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Ui\Message\FlashStore;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;

final class D014RoleWorld implements RoleStore, AddonCapabilityAssignmentGateway
{
    /** @var array<string, array{name: string, caps: array<string, bool>}> */
    public array $roles = [];
    /** @var array<int, list<string>> */
    public array $userRoles = [];
    /** @var array<int, array<string, bool>> */
    public array $userCaps = [];

    public function roleKeys(): array { return array_keys($this->roles); }
    public function label(string $roleKey): ?string { return $this->roles[$roleKey]['name'] ?? null; }
    public function capabilities(string $roleKey): ?array
    {
        return isset($this->roles[$roleKey]) ? array_keys(array_filter($this->roles[$roleKey]['caps'])) : null;
    }
    public function put(string $roleKey, string $label, array $capabilities): void
    {
        $this->roles[$roleKey] = ['name' => $label, 'caps' => array_fill_keys($capabilities, true)];
    }
    public function removeCapabilities(string $roleKey, array $capabilities): void
    {
        foreach ($capabilities as $capability) { unset($this->roles[$roleKey]['caps'][$capability]); }
    }
    public function delete(string $roleKey): void { unset($this->roles[$roleKey]); }
    public function countHolders(string $roleKey): int { return count($this->holderIds($roleKey, PHP_INT_MAX)); }
    public function holderIds(string $roleKey, int $limit): array
    {
        $ids = [];
        foreach ($this->userRoles as $userId => $roles) {
            if (in_array($roleKey, $roles, true)) { $ids[] = $userId; }
        }
        return array_slice($ids, 0, $limit);
    }

    public function rolesGrantedTo(string $capabilityKey): array
    {
        $keys = array_keys(array_filter($this->roles, static fn (array $r): bool => ! empty($r['caps'][$capabilityKey])));
        sort($keys);
        return $keys;
    }
    public function grantToRole(string $roleKey, string $capabilityKey): void { if (isset($this->roles[$roleKey])) { $this->roles[$roleKey]['caps'][$capabilityKey] = true; } }
    public function revokeFromRole(string $roleKey, string $capabilityKey): void { unset($this->roles[$roleKey]['caps'][$capabilityKey]); }
    public function grantsOutsideScreen(array $listedRoles, array $registeredCapabilities): array
    {
        $found = [];
        foreach ($this->roles as $key => $role) {
            foreach (array_keys(array_filter($role['caps'])) as $capability) {
                if (! str_starts_with($capability, 'oj_addon_')) { continue; }
                $reason = ! in_array($capability, $registeredCapabilities, true) ? 'orphan' : (! in_array($key, $listedRoles, true) ? 'unlisted_role' : null);
                if ($reason !== null) {
                    $found[] = ['kind' => 'role', 'target' => (string) $key, 'targetLabel' => $role['name'], 'capability' => $capability, 'reason' => $reason];
                }
            }
        }
        foreach ($this->userCaps as $userId => $caps) {
            foreach (array_keys(array_filter($caps)) as $capability) {
                if (str_starts_with($capability, 'oj_addon_')) {
                    $found[] = ['kind' => 'user', 'target' => (string) $userId, 'targetLabel' => '사용자 ' . $userId, 'capability' => $capability, 'reason' => 'user'];
                }
            }
        }
        return $found;
    }
    public function removeGrant(string $kind, string $target, string $capabilityKey): void
    {
        if ($kind === 'role') { $this->revokeFromRole($target, $capabilityKey); }
        if ($kind === 'user') { unset($this->userCaps[(int) $target][$capabilityKey]); }
    }

    /** @return list<string> */
    public function capsOf(string $roleKey): array
    {
        $caps = $this->capabilities($roleKey) ?? [];
        sort($caps);
        return $caps;
    }
}

final class D014Metadata implements CustomRoleMetadataStore
{
    public array $rows = [];
    public array $flags = [];
    public function all(): array { return $this->rows; }
    public function save(string $roleKey, array $metadata): void { $this->rows[$roleKey] = $metadata; }
    public function delete(string $roleKey): void { unset($this->rows[$roleKey]); }
    public function flag(string $name): bool { return ! empty($this->flags[$name]); }
    public function setFlag(string $name): void { $this->flags[$name] = true; }
}

final class D014Clock implements Clock
{
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-11-25 09:00:00'); }
}

/** Capabilities per user; user 1 is the site operator (oj_manage_schools). */
final class D014Permissions implements Authorization
{
    /** @param array<int, list<string>> $grants */
    public function __construct(public array $grants = []) {}
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool
    { return in_array($capability, $this->grants[$userId] ?? [], true); }
    public function canAny(int $userId, array $capabilities): bool
    { foreach ($capabilities as $c) { if ($this->can($userId, $c)) { return true; } } return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
}

final class D014Accounts implements CurrentAccountProvider
{
    public function __construct(public int $userId = 1) {}
    public function current(): CurrentAccount
    {
        return new CurrentAccount(
            new UserIdentity($this->userId, 'user' . $this->userId, 'user' . $this->userId . '@example.test', '사용자 ' . $this->userId),
            new UserProfile($this->userId, null, null, AccessStatus::Active, false)
        );
    }
}

final class D014ChangeLog implements ChangeLogRepository
{
    public array $rows = [];
    public array $notices = [];
    public function record(array $row): int { $id = count($this->rows) + 1; $this->rows[$id] = $row + ['id' => $id, 'created_at' => '2026-11-25 10:00:00']; return $id; }
    public function notify(int $changeId, array $recipientUserIds): void { foreach ($recipientUserIds as $u) { $this->notices[] = ['user' => $u, 'change' => $changeId]; } }
    public function find(int $changeId): ?ChangeRecord { return isset($this->rows[$changeId]) ? ChangeRecord::fromRow($this->rows[$changeId]) : null; }
    public function recent(?array $schoolIds, int $limit, int $offset): array { return []; }
    public function inbox(int $userId, int $limit): array { return []; }
    public function unreadCount(int $userId): int { return 0; }
    public function markAllRead(int $userId): void {}
    public function usersWithCapability(array $capabilities): array { return [1, 9]; }
}

final class D014SchoolRepository implements SchoolRepository
{
    public function all(): array { return []; }
    public function find(int $schoolId): ?School { return null; }
    public function defaultSchool(): ?School { return null; }
    public function create(string $name, bool $isDefault, int $actorUserId): int { return 0; }
    public function update(int $schoolId, string $name, string $status): void {}
    public function members(int $schoolId, int $limit, int $offset): array { return []; }
    public function memberCounts(): array { return []; }
    public function membershipsOf(int $userId): array { return []; }
    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void {}
    public function removeMember(int $schoolId, int $userId): void {}
}

/** User 1 site operator; users 2, 3 in school 5; user 4 in school 8. */
final class D014SchoolScope implements SchoolScope
{
    public array $members = [2 => [5], 3 => [5], 4 => [8]];
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? [0]; }
    public function adminSchoolKeysOf(int $userId): array { return []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $userId === 1; }
    public function userManagementSchoolKeysOf(int $userId): ?array { return $userId === 1 ? null : $this->schoolKeysOf($userId); }
    public function shareSchool(int $userId, int $otherUserId): bool { return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== []; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return $storedSchoolId ?? 0; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
}

final class D014Users implements WordPressUserGateway
{
    public function __construct(private readonly D014RoleWorld $world) {}
    public function currentUser(): ?UserIdentity { return null; }
    public function findById(int $userId): ?UserIdentity
    {
        return $userId > 0 && $userId < 50
            ? new UserIdentity($userId, 'user' . $userId, 'user' . $userId . '@example.test', '사용자 ' . $userId, $this->world->userRoles[$userId] ?? ['subscriber'])
            : null;
    }
    public function findByLogin(string $userLogin): ?UserIdentity { return null; }
    public function findByEmail(string $email): ?UserIdentity { return null; }
    public function verifyCredentials(string $userLogin, string $password): ?UserIdentity { return null; }
    public function establishSession(int $userId, bool $remember): void {}
    public function createUser(string $userLogin, string $email, string $password, string $displayName, string $role): UserIdentity { throw new LogicException(); }
    public function updateUser(int $userId, string $email, string $displayName): UserIdentity { throw new LogicException(); }
    public function setRoles(int $userId, array $roles): void { $this->world->userRoles[$userId] = array_values($roles); }
    public function setPassword(int $userId, string $password): void {}
    public function invalidateSessions(int $userId): void {}
    public function requestPasswordReset(string $userLogin): void {}
    public function resetPasswordWithKey(string $userLogin, string $resetKey, string $newPassword): void {}
    public function deleteUser(int $userId): void {}
    public function findMany(array $userIds): array { return array_values(array_filter(array_map(fn (int $id) => $this->findById($id), $userIds))); }
}

final class D014Responder implements ConsoleResponder
{
    public string $content = '';
    public int $status = 200;
    public function respond(string $title, string $content, string $currentMenu, HttpRequest $request, int $status = 200): HttpResponse
    { $this->content = $content; $this->status = $status; return HttpResponse::html($content); }
}

final class D014ActionUrls implements ActionUrlProvider
{
    public function actionUrl(): string { return '/wp-admin/admin-post.php'; }
    public function ajaxUrl(): string { return '/wp-admin/admin-ajax.php'; }
}

final class D014Security implements ActionSecurity
{
    public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '">'; }
    public function verify(string $actionKey, HttpRequest $request): bool { return true; }
}

final class D014Flash implements FlashStore
{
    /** @var list<UiMessage> */
    public array $messages = [];
    public function issue(UiMessage $message, int $userId = 0): string { $this->messages[] = $message; return ''; }
    public function consume(string $token, int $userId = 0): ?UiMessage { return null; }
}

final class D014Attempts implements AttemptLimiter
{
    public function consume(string $scope, string $identifier, int $limit, int $windowSeconds): bool { return true; }
    public function resetAll(): int { return 0; }
}

/** @return DefinitionRegistry<CapabilityDefinition> */
function d014Capabilities(string $pluginRoot): DefinitionRegistry
{
    $config = require $pluginRoot . '/config/capabilities.php';
    $registry = new DefinitionRegistry('capabilities', CapabilityDefinition::class);
    foreach ($config['capabilities'] as $item) {
        $registry->register(CapabilityDefinition::fromArray($item));
    }

    return $registry;
}

/** @return DefinitionRegistry<RoleDefinition> */
function d014Roles(string $pluginRoot): DefinitionRegistry
{
    $config = require $pluginRoot . '/config/capabilities.php';
    $registry = new DefinitionRegistry('roles', RoleDefinition::class);
    foreach ($config['roles'] as $item) {
        $registry->register(RoleDefinition::fromArray($item));
    }

    return $registry;
}

/**
 * Accepted addons: "demo" (참여·운영·관리) and "quiz" (운영 only).
 *
 * @param list<string> $only namespaces to accept
 */
function d014AddonCatalog(array $only = ['demo', 'quiz']): AcceptedAddonCatalog
{
    $manifests = [
        'demo' => [
            new AddonCapabilityDefinitionV1('demo_learn', '데모 참여', 'learner'),
            new AddonCapabilityDefinitionV1('demo_teach', '데모 운영', 'educator'),
            new AddonCapabilityDefinitionV1('demo_settings', '데모 설정', 'operator'),
        ],
        'quiz' => [
            new AddonCapabilityDefinitionV1('quiz_teach', '퀴즈 운영', 'educator'),
        ],
    ];
    $entries = [];
    foreach ($only as $namespace) {
        $entries[] = new AddonCatalogEntry($namespace, new AddonManifest(
            $namespace, '1.0.0', '/var/www/wp-content/plugins/' . $namespace . '/' . $namespace . '.php', '^2.0', '^1.0',
            $namespace === 'demo' ? '데모' : '퀴즈', 'example.test/support',
            $manifests[$namespace], [], [], [], [], [], []
        ), 'accepted', '');
    }
    $catalog = new AcceptedAddonCatalog();
    $catalog->commitAndFreeze($entries);

    return $catalog;
}
