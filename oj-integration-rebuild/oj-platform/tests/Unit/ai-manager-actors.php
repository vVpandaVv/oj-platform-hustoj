<?php

declare(strict_types=1);

require __DIR__ . '/../Contract/addon-i06-context.php';
require __DIR__ . '/auth.php';

use CodingPanda\OjPlatform\Kernel\Integration\Operations\AiManagerActorResolver;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider, CurrentAccount, AccessStatus};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Permission\Contract\{Authorization, PermissionContext, AddonPermissionCatalog, AddonPermissionGroup};

$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void { if (!$ok) { throw new RuntimeException($message); } ++$checks; };
$users = new I06UserGateway(); $users->existing[7] = true;
$profiles = new AuthMemoryProfiles(); $profiles->create(new UserProfile(7, null, '2000-01-01', AccessStatus::Active, false));
$current = new class implements CurrentAccountProvider {
    public function current(): CurrentAccount { return new CurrentAccount(null, null); }
};
$classes = new I06ClassContextLedger(); $groups = new I06GroupContextLedger();
$classes->items = [1 => i06Class(1), 2 => i06Class(2, false), 3 => i06Class(3, true, true)];
$classes->learners = [1 => [7], 2 => [7], 3 => [7]];
$groups->items = [9 => i06Group(9), 10 => i06Group(10, false)];
$groups->learners = [9 => [7], 10 => [7]];
$permissions = new class implements Authorization {
    public array $allowed = [];
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool { return in_array($capability, $this->allowed, true); }
    public function canAny(int $userId, array $capabilities): bool { return array_intersect($capabilities, $this->allowed) !== []; }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$addons = new class implements AddonPermissionCatalog {
    public function groups(): array { return [new AddonPermissionGroup('fixture', 'Synthetic', [AddonPermissionGroup::OPERATE => ['oj_addon_fixture_assess']])]; }
};
$resolver = new AiManagerActorResolver($users, $profiles, $current, $classes, $groups, $permissions, $addons);
$assert($resolver(7) === ['actor_id' => 7, 'role' => 'student', 'course_ids' => ['class:1', 'group:9']], 'Background student uses only actual enabled memberships.');
$classes->learners[1] = [];
$assert($resolver(7)['course_ids'] === ['group:9'], 'Withdrawn membership disappears on the next request.');
$classes->managers = [1 => [7], 2 => [7], 3 => [7]]; $groups->managers = [9 => [7], 10 => [7]];
$assert($resolver(7) === ['actor_id' => 7, 'role' => 'teacher', 'course_ids' => ['class:1', 'group:9']], 'Teacher scope excludes disabled and deleted sources.');
$permissions->allowed = ['oj_manage_settings'];
$assert($resolver(7)['role'] === 'staff', 'Administrator is not silently downgraded to bypass Manager staff policy.');
$classes->managers = []; $groups->managers = []; $permissions->allowed = ['oj_addon_fixture_assess'];
$assert($resolver(7)['role'] === 'teacher', 'Accepted addon operating permission identifies an actual educator.');
$permissions->allowed = [];
try { $resolver(null); throw new RuntimeException('Missing current actor accepted.'); }
catch (DomainException) { $assert(true, 'An anonymous CLI worker does not become an implicit teacher.'); }
$profiles->save(new UserProfile(7, null, '2000-01-01', AccessStatus::Suspended, false));
try { $resolver(7); throw new RuntimeException('Suspended actor accepted.'); }
catch (DomainException) { $assert(true, 'Account suspension blocks later background requests.'); }
$profiles->save(new UserProfile(7, null, '2000-01-01', AccessStatus::Active, false));
$classes->items = []; $classes->learners = [];
foreach (range(1, 65) as $id) { $classes->items[$id] = i06Class($id); $classes->learners[$id] = [7]; }
try { $resolver(7); throw new RuntimeException('Oversized scope accepted.'); }
catch (DomainException) { $assert(true, 'Oversized scope is rejected instead of silently truncated.'); }
echo "AI Manager current actors: {$checks} checks passed (real resolver, synthetic contract repositories).\n";
