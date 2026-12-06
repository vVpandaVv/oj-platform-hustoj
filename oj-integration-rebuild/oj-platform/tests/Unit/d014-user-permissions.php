<?php

declare(strict_types=1);

/*
 * D-014 phase 2: 사용자 › 권한 (where each capability comes from and where it
 * applies) and the school page's "역할도 함께 부여".
 */

use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonPermissionCatalog;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCapabilityLedger;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCapabilityLifecycle;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolAdminCapabilities;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolRoleGrantService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopedUserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolService;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserDirectoryService;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserPermissionSourceService;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserProfileRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserSearchProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationRequirements;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\SaveSchoolMembersActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Console\SchoolDetailPageHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Console\UserPermissionsPageHandler;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;

$pluginRoot = dirname(__DIR__, 2);
require_once $pluginRoot . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($pluginRoot);
require_once $pluginRoot . '/tests/Support/d014-role-fixtures.php';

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

/** Capabilities from the in-memory roles and single-user grants; user 1 is the site operator. */
final class P2Permissions implements Authorization
{
    /** @param array<int, list<string>> $extra */
    public function __construct(private readonly D014RoleWorld $world, public array $extra = []) {}
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool
    {
        if (in_array($capability, $this->extra[$userId] ?? [], true) || ! empty($this->world->userCaps[$userId][$capability])) {
            return true;
        }
        foreach ($this->world->userRoles[$userId] ?? [] as $role) {
            if (! empty($this->world->roles[$role]['caps'][$capability])) {
                return true;
            }
        }

        return false;
    }
    public function canAny(int $userId, array $capabilities): bool
    { foreach ($capabilities as $c) { if ($this->can($userId, $c)) { return true; } } return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
}

/** Schools 5 OO고, 8 △△중, 9 □□초; memberships kept in $rows. */
final class P2Schools implements SchoolRepository
{
    /** @var array<int, School> */
    public array $schools = [];
    /** @var array<int, array<int, SchoolRole>> user => school => role */
    public array $rows = [];
    public function __construct()
    {
        foreach ([5 => 'OO고', 8 => '△△중', 9 => '□□초'] as $id => $name) {
            $this->schools[$id] = new School($id, $name, 'active', false);
        }
    }
    public function all(): array { return array_values($this->schools); }
    public function find(int $schoolId): ?School { return $this->schools[$schoolId] ?? null; }
    public function defaultSchool(): ?School { return null; }
    public function create(string $name, bool $isDefault, int $actorUserId): int { return 0; }
    public function update(int $schoolId, string $name, string $status): void {}
    public function members(int $schoolId, int $limit, int $offset): array
    {
        $members = [];
        foreach ($this->rows as $userId => $schools) {
            if (isset($schools[$schoolId])) { $members[] = new SchoolMember($schoolId, $userId, $schools[$schoolId]); }
        }
        return array_slice($members, $offset, $limit);
    }
    public function memberCounts(): array { return []; }
    public function membershipsOf(int $userId): array
    {
        $members = [];
        foreach ($this->rows[$userId] ?? [] as $schoolId => $role) { $members[] = new SchoolMember($schoolId, $userId, $role); }
        return $members;
    }
    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void { $this->rows[$userId][$schoolId] = $role; }
    public function removeMember(int $schoolId, int $userId): void { unset($this->rows[$userId][$schoolId]); }
}

/** School facts read from P2Schools; user 1 operator, user 2 user/role manager of their schools. */
final class P2Scope implements SchoolScope
{
    public function __construct(private readonly P2Schools $repo) {}
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolKeysOf(int $userId): array { $keys = array_keys($this->repo->rows[$userId] ?? []); return $keys === [] ? [0] : $keys; }
    public function adminSchoolKeysOf(int $userId): array
    { return array_keys(array_filter($this->repo->rows[$userId] ?? [], static fn (SchoolRole $r): bool => $r === SchoolRole::Admin)); }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $userId === 1 || in_array($schoolKey, $this->adminSchoolKeysOf($userId), true); }
    public function userManagementSchoolKeysOf(int $userId): ?array { return $userId === 1 ? null : $this->schoolKeysOf($userId); }
    public function shareSchool(int $userId, int $otherUserId): bool { return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== []; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return $storedSchoolId ?? 0; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
}

/** D014Users plus logins "user<id>". */
final class P2Users implements WordPressUserGateway
{
    public function __construct(private readonly D014Users $inner) {}
    public function currentUser(): ?UserIdentity { return null; }
    public function findById(int $userId): ?UserIdentity { return $this->inner->findById($userId); }
    public function findByLogin(string $userLogin): ?UserIdentity
    { return preg_match('/^user(\d+)$/', $userLogin, $m) === 1 ? $this->inner->findById((int) $m[1]) : null; }
    public function findByEmail(string $email): ?UserIdentity { return null; }
    public function verifyCredentials(string $userLogin, string $password): ?UserIdentity { return null; }
    public function establishSession(int $userId, bool $remember): void {}
    public function createUser(string $userLogin, string $email, string $password, string $displayName, string $role): UserIdentity { throw new LogicException(); }
    public function updateUser(int $userId, string $email, string $displayName): UserIdentity { throw new LogicException(); }
    public function setRoles(int $userId, array $roles): void { $this->inner->setRoles($userId, $roles); }
    public function setPassword(int $userId, string $password): void {}
    public function invalidateSessions(int $userId): void {}
    public function requestPasswordReset(string $userLogin): void {}
    public function resetPasswordWithKey(string $userLogin, string $resetKey, string $newPassword): void {}
    public function deleteUser(int $userId): void {}
    public function findMany(array $userIds): array { return $this->inner->findMany($userIds); }
}

final class P2Profiles implements UserProfileRepository
{
    public function find(int $userId): ?UserProfile { return $userId > 0 && $userId < 50 ? new UserProfile($userId, null, null, AccessStatus::Active, false) : null; }
    public function create(UserProfile $profile): void {}
    public function save(UserProfile $profile, ?int $changedByUserId = null): void {}
    public function recordLogin(int $userId): void {}
    public function saveRegistrationRequirements(int $userId, RegistrationRequirements $requirements): void {}
    public function registrationRequirements(int $userId): ?RegistrationRequirements { return null; }
    public function findPage(int $limit, int $offset = 0): array { return []; }
    public function findByStatus(AccessStatus $status, int $limit, int $offset = 0): array { return []; }
    public function findFiltered(?array $userIds, ?AccessStatus $status, int $limit, int $offset = 0): array { return []; }
    public function countFiltered(?array $userIds, ?AccessStatus $status): int { return 0; }
}

final class P2Ledger implements AddonCapabilityLedger
{
    public array $rows = [];
    public function all(): array { return $this->rows; }
    public function remember(string $pluginFile, string $addon, string $label, array $levels): void { $this->rows[$pluginFile] = ['addon' => $addon, 'label' => $label, 'levels' => $levels]; }
    public function forget(string $pluginFile): void { unset($this->rows[$pluginFile]); }
}

$world = new D014RoleWorld();
$builtIns = d014Roles($pluginRoot);
$capabilities = d014Capabilities($pluginRoot);
$config = require $pluginRoot . '/config/role-templates.php';
$world->put('administrator', '관리자', ['read', 'manage_options', 'oj_manage_schools', 'oj_access_console', 'oj_manage_users', 'oj_create_classes', 'oj_manage_settings', 'oj_addon_demo_settings', 'oj_addon_demo_teach']);
$world->put('subscriber', '구독자', ['read']);
foreach ($builtIns->all() as $role) {
    $world->put($role->key(), $role->label(), $role->capabilities());
}
$repo = new P2Schools();
$scope = new P2Scope($repo);
$permissions = new P2Permissions($world, [1 => ['oj_manage_schools', 'oj_manage_roles', 'oj_manage_users'], 2 => ['oj_manage_roles', 'oj_manage_users']]);
$log = new D014ChangeLog();
$changes = new ChangeLogService($log, $repo, $scope, $permissions);
$metadata = new D014Metadata();
// "demo" is installed but turned off; "quiz" is on.
$ledger = new P2Ledger();
(new AddonCapabilityLifecycle(d014AddonCatalog(), $ledger, $world))->remember();
$inactive = (new AddonCapabilityLifecycle(d014AddonCatalog(['quiz']), $ledger, $world))->inactiveCatalog();
$roles = new CustomRoleService($world, $metadata, $builtIns, $capabilities, new AcceptedAddonPermissionCatalog(d014AddonCatalog(['quiz'])), $world, $permissions, new D014Clock(), $config, $changes, $inactive);
$users = new P2Users(new D014Users($world));
$schoolService = new SchoolService($repo, $users, $permissions);

// Roles: 교사 (template) with 퀴즈 운영, AI 활동지 담당 (demo 운영, demo is off now).
$teacherKey = $roles->save(1, '', '교사', '', $roles->templateDraft('teacher')['capabilities'], [], ['quiz' => 'operate'], 'teacher');
$world->roles[$teacherKey]['caps']['oj_addon_demo_teach'] = true; // granted while demo was on
$world->put('ojr_ai', 'AI 활동지 담당', ['read', 'oj_access_console', 'oj_addon_demo_teach']);
$metadata->save('ojr_ai', ['description' => '', 'template' => '', 'updated_at' => '2026-11-20 09:00:00']);
$world->put('ojr_rejudge', '제출 재채점 담당', ['read', 'oj_access_console', 'oj_rejudge_submissions']);

// User 20: 교사 + AI 활동지 담당; OO고 관리자, △△중 교사; one single-user grant.
$world->userRoles[20] = ['subscriber', $teacherKey, 'ojr_ai', 'ojr_rejudge'];
$repo->rows[20] = [5 => SchoolRole::Admin, 8 => SchoolRole::Teacher];
$world->userCaps[20] = ['oj_manage_board' => true];
$sources = new UserPermissionSourceService($roles, $world, $builtIns, $capabilities, $permissions, $scope, $schoolService,
    SchoolAdminCapabilities::IMPLIED, static fn (string $feature): bool => $feature !== 'contests');

$rowOf = static function (array $view, string $capability) use ($capabilities): ?array {
    $label = $capabilities->find($capability)?->label();
    foreach ($view['groups'] as $group) {
        foreach ($group['rows'] as $row) {
            if ($row['label'] === $label) {
                return $row + ['group' => $group];
            }
        }
    }

    return null;
};
$addonOf = static function (array $view, string $label): ?array {
    foreach ($view['addons'] as $addon) {
        if ($addon['label'] === $label) {
            return $addon;
        }
    }

    return null;
};

// 1. Roles and school memberships at the top.
$view = $sources->describe($users->findById(20));
$check($view['roles'] === ['학습자', '교사', 'AI 활동지 담당', '제출 재채점 담당'], '사용자의 역할 이름을 모두 보여 줘야 합니다.');
$check($view['schools'] === [['name' => 'OO고', 'role' => '관리자'], ['name' => '△△중', 'role' => '교사']], '학교 소속과 학교 역할을 보여 줘야 합니다.');

// 2. Sources: every role, the school admin appointment, single-user grants.
$classes = $rowOf($view, 'oj_create_classes');
$check($classes !== null && $classes['sources'] === ['교사'] && $classes['scope'] === 'school' && $classes['where'] === 'OO고 · △△중', '역할에서 온 학교 범위 권한은 사용자의 학교들에 적용되어야 합니다.');
$users_ = $rowOf($view, 'oj_manage_users');
$check($users_ !== null && $users_['sources'] === ['학교 관리자 지정 (OO고)'] && $users_['where'] === 'OO고', '학교 관리자 지정에서 온 권한은 관리하는 학교에만 적용되어야 합니다.');
$console = $rowOf($view, 'oj_access_console');
$check($console !== null && $console['sources'] === ['교사', 'AI 활동지 담당', '제출 재채점 담당', '학교 관리자 지정 (OO고)'], '같은 권한이 여러 곳에서 오면 모두 보여 줘야 합니다.');
$board = $rowOf($view, 'oj_manage_board');
$check($board !== null && $board['sources'] === ['개별 지정'] && $board['where'] === '사이트 전체', '사람에게 직접 준 권한은 개별 지정으로 보여 줘야 합니다.');
$rejudge = $rowOf($view, 'oj_rejudge_submissions');
$check($rejudge !== null && $rejudge['scope'] === 'school' && $rejudge['where'] === 'OO고 · △△중' && $rejudge['group']['scope'] === 'school', '2.8.0부터 제출 권한은 학교 범위여야 합니다.');
$check($rowOf($view, 'oj_manage_settings') === null && $rowOf($view, 'oj_manage_schools') === null, '가지지 않은 권한은 목록에 없어야 합니다.');
$contest = $rowOf($view, 'oj_create_contests');
$check($contest !== null && $contest['group']['off'] === true && $classes['group']['off'] === false, '꺼진 기능 묶음은 꺼짐으로 표시해야 합니다.');

// 3. Addons by level, with 꺼짐 for turned-off addons.
$quiz = $addonOf($view, '퀴즈');
$check($quiz !== null && ! $quiz['off'] && $quiz['rows'][0]['label'] === '운영' && $quiz['rows'][0]['sources'] === ['교사'] && $quiz['rows'][0]['where'] === 'OO고 · △△중', '켜진 애드온은 단계와 출처를 보여 줘야 합니다.');
$demo = $addonOf($view, '데모');
$check($demo !== null && $demo['off'] && count($demo['rows']) === 1 && $demo['rows'][0]['label'] === '운영'
    && $demo['rows'][0]['sources'] === ['교사', 'AI 활동지 담당'], '꺼진 애드온도 출처와 함께 꺼짐으로 보여 줘야 합니다.');

// 4. A site operator: school capabilities reach every school; site-only capabilities say 사이트 전체.
$world->userRoles[1] = ['administrator'];
$operatorView = $sources->describe($users->findById(1));
$check($rowOf($operatorView, 'oj_create_classes')['where'] === '모든 학교 (사이트 운영자)' && $rowOf($operatorView, 'oj_create_classes')['sources'] === ['관리자'], '사이트 운영자의 학교 범위 권한은 모든 학교입니다.');
$check($rowOf($operatorView, 'oj_manage_schools')['where'] === '사이트 전체' && $operatorView['schools'] === [['name' => '기본 학교', 'role' => '']], '사이트 운영 권한은 사이트 전체이고 학교가 없으면 기본 학교입니다.');
$check($addonOf($operatorView, '데모')['rows'][0]['label'] === '운영' && $addonOf($operatorView, '데모')['rows'][1]['label'] === '관리'
    && $addonOf($operatorView, '데모')['rows'][1]['where'] === '사이트 전체', '애드온 관리 단계는 사이트 전체입니다.');

// 5. The page: reachable within the actor's schools, read-only, stacks on narrow screens.
$responder = new D014Responder();
$accounts = new D014Accounts(2);
$repo->rows[2] = [5 => SchoolRole::Teacher];
$repo->rows[30] = [9 => SchoolRole::Teacher];
$world->userRoles[30] = ['subscriber', $teacherKey];
$directory = new UserDirectoryService(new P2Profiles(), $users, new class implements UserSearchProvider { public function searchUserIds(string $keyword, int $limit = 500): array { return []; } }, $scope);
$page = new UserPermissionsPageHandler($responder, $directory, $accounts, $permissions, $sources);
$route = static fn (int $userId): RouteMatch => new RouteMatch(RouteDefinition::fromArray(['name' => 'console.users.permissions', 'owner_module' => 'auth', 'feature_key' => 'auth',
    'path' => '/oj-console/users/{user_id}/permissions', 'area' => 'console', 'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html']), ['user_id' => (string) $userId]);
$response = $page->handle($route(20), new HttpRequest('GET', '/oj-console/users/20/permissions'));
$html = $responder->content;
$check($responder->status === 200 && str_contains($html, '역할: 학습자, 교사, AI 활동지 담당, 제출 재채점 담당 · 학교: OO고 (관리자), △△중 (교사)'), '머리에 역할과 학교 소속을 보여 줘야 합니다.');
$check(str_contains($html, '<li>학교 관리자 지정 (OO고)</li>') && str_contains($html, 'data-label="어디서 왔나"') && str_contains($html, 'ojp-role-addon-table'), '출처 목록과 좁은 화면용 표를 써야 합니다.');
$check(str_contains($html, '애드온 · 데모 <span class="ojp-off-tag"') && str_contains($html, 'href="/oj-console/users/20/roles">역할 바꾸기'), '꺼진 애드온과 역할 바꾸기 링크를 보여 줘야 합니다.');
$check(! str_contains($html, '<form') && ($response->headers()['Cache-Control'] ?? '') === 'private, no-store', '읽기 전용이고 캐시하지 않아야 합니다.');
$page->handle($route(30), new HttpRequest('GET', '/oj-console/users/30/permissions'));
$check($responder->status === 404, '다른 학교 사람의 권한은 볼 수 없어야 합니다.');
$accounts->userId = 1;
$page->handle($route(30), new HttpRequest('GET', '/oj-console/users/30/permissions'));
$check($responder->status === 200 && str_contains($responder->content, '□□초 (교사)'), '사이트 운영자는 모든 학교 사람의 권한을 볼 수 있어야 합니다.');

// 6. School page: 역할도 함께 부여.
$assignments = new UserRoleService($users, $builtIns, new SchoolScopedUserRoleAssignmentPolicy(
    new class implements UserRoleAssignmentPolicy { public function allows(int $actorUserId, UserIdentity $target): bool { return $actorUserId !== $target->userId(); } },
    $scope
), $roles);
$grants = new SchoolRoleGrantService($roles, $assignments, $users, $permissions, $changes);
$check($grants->defaultRoleFor(SchoolRole::Teacher) === $teacherKey && $grants->defaultRoleFor(SchoolRole::Admin) === null
    && $grants->defaultRoleFor(SchoolRole::Student) === null, '교사 기본 역할은 교사 견본 역할이고, 견본 역할이 없거나 학생이면 없어야 합니다.');
$newer = $roles->save(1, '', '교사 (2026)', '', ['oj_create_classes'], [], [], 'teacher');
$metadata->rows[$newer]['updated_at'] = '2026-11-26 08:00:00';
$check($grants->defaultRoleFor(SchoolRole::Teacher) === $newer, '견본 역할이 여럿이면 가장 최근에 고친 역할이어야 합니다.');
$metadata->rows[$newer]['updated_at'] = '2026-11-01 08:00:00';
$check($grants->defaultRoleFor(SchoolRole::Teacher) === $teacherKey, '최근 수정 시각으로 골라야 합니다.');

$schoolResponder = new D014Responder();
$schoolPage = new SchoolDetailPageHandler($schoolResponder, $schoolService, $users, new D014ActionUrls(), new D014Security(), $grants);
$schoolRoute = new RouteMatch(RouteDefinition::fromArray(['name' => 'console.users.school', 'owner_module' => 'auth', 'feature_key' => 'auth',
    'path' => '/oj-console/schools/{school_id}', 'area' => 'console', 'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html']), ['school_id' => '5']);
$schoolPage->handle($schoolRoute, new HttpRequest('GET', '/oj-console/schools/5'));
$html = $schoolResponder->content;
$check(str_contains($html, '<legend>역할도 함께 부여</legend>') && str_contains($html, 'name="grant_teacher" value="1" checked')
    && str_contains($html, '<option value="' . $teacherKey . '" selected>교사</option>'), '교사 배정에는 교사 견본 역할이 미리 골라진 체크 상자가 있어야 합니다.');
$check(str_contains($html, 'name="grant_admin" value="1" disabled') && str_contains($html, '학교 운영 담당 견본으로 만든 역할이 없습니다.')
    && str_contains($html, 'href="/oj-console/roles/edit?template=school_operator">견본으로 역할 만들기</a>'), '견본 역할이 없으면 체크 상자를 끄고 견본으로 만들기 링크를 보여 줘야 합니다.');
$check(! str_contains($html, 'grant_student') && str_contains($html, '학교에서 빼도 역할은 그대로 남습니다'), '학생은 역할 칸이 없고, 빼기에는 역할이 남는다는 안내가 있어야 합니다.');
$check(! str_contains($html, ' style='), '인라인 style을 쓰지 않아야 합니다.');

$flash = new D014Flash();
$accounts->userId = 1;
$guard = new ActionGuard(new D014Security(), $accounts, $permissions, new D014Attempts());
$action = new SaveSchoolMembersActionHandler($schoolService, $guard, new ActionResponder($flash), $grants);
$post = static fn (array $body): HttpRequest => new HttpRequest('POST', '/wp-admin/admin-post.php', [], $body);
$last = static fn () => $flash->messages[count($flash->messages) - 1];

$world->userRoles[21] = ['subscriber', 'oj_group_manager'];
$world->userRoles[22] = ['subscriber', $teacherKey];
$logRows = count($log->rows);
$action->handle($post(['school_id' => 5, 'operation' => 'assign', 'role' => 'teacher', 'logins' => "user21\nuser22\nnobody",
    'grant_teacher' => '1', 'grant_teacher_role' => $teacherKey]));
$check($world->userRoles[21] === ['subscriber', 'oj_group_manager', $teacherKey] && $world->userRoles[22] === ['subscriber', $teacherKey], '역할을 더하고 다른 역할은 그대로 두어야 합니다.');
$check(($repo->rows[21][5] ?? null) === SchoolRole::Teacher && str_contains($last()->body(), '교사 역할: 1명에게 부여, 1명은 이미 있음'), '배정과 함께 부여 결과를 알려야 합니다.');
$row = end($log->rows);
$check(count($log->rows) === $logRows + 1 && $row['source'] === '역할과 권한' && $row['item_key'] === 'school-role:' . $teacherKey
    && $row['scope'] === 'school' && in_array('user21', json_decode($row['after_value'], true)['부여한 사람'], true), '역할 함께 부여를 학교 변경 기록에 남겨야 합니다.');
$check(in_array(['user' => 20, 'change' => $row['id']], $log->notices, true), '학교의 다른 관리자에게 알려야 합니다.');

$world->userRoles[23] = ['subscriber'];
$action->handle($post(['school_id' => 5, 'operation' => 'assign', 'role' => 'teacher', 'logins' => 'user23', 'grant_teacher_role' => $teacherKey]));
$check($world->userRoles[23] === ['subscriber'] && ($repo->rows[23][5] ?? null) === SchoolRole::Teacher, '체크하지 않으면 역할 없이 배정만 해야 합니다.');
$world->userRoles[24] = ['subscriber'];
$action->handle($post(['school_id' => 5, 'operation' => 'assign', 'role' => 'student', 'logins' => 'user24', 'grant_student' => '1', 'grant_student_role' => $teacherKey]));
$check($world->userRoles[24] === ['subscriber'] && $last()->tone() === MessageTone::Success, '학생 배정은 역할을 주지 않아야 합니다.');
$action->handle($post(['school_id' => 5, 'operation' => 'assign', 'role' => 'teacher', 'logins' => 'user25', 'grant_teacher' => '1', 'grant_teacher_role' => 'oj_class_manager']));
$check($last()->tone() === MessageTone::Danger && ! isset($repo->rows[25]), '운영 역할이 아닌 역할은 거부하고 아무도 배정하지 않아야 합니다.');

$action->handle($post(['school_id' => 5, 'operation' => 'remove', 'user_ids' => [21]]));
$check(! isset($repo->rows[21][5]) && in_array($teacherKey, $world->userRoles[21], true) && str_contains($last()->body(), '역할은 그대로 남습니다'), '학교에서 빼도 역할은 남아야 합니다.');

// 7. Who may grant: site operators always; others only teachers with 역할 배정, within their schools.
$check($grants->canGrant(1, SchoolRole::Admin) && $grants->canGrant(2, SchoolRole::Teacher) && ! $grants->canGrant(2, SchoolRole::Admin)
    && ! $grants->canGrant(22, SchoolRole::Teacher) && ! $grants->canGrant(1, SchoolRole::Student), '역할 함께 부여 권한 규칙이 맞아야 합니다.');
$check($throws(fn () => $grants->assertCanGrant(2, SchoolRole::Admin, $teacherKey), '사이트 운영자만'), '학교 관리자 배정의 역할 부여는 사이트 운영자만 해야 합니다.');
$world->userRoles[26] = ['subscriber'];
$repo->rows[26] = [5 => SchoolRole::Teacher];
$world->userRoles[27] = ['subscriber'];
$repo->rows[27] = [9 => SchoolRole::Teacher];
$result = $grants->grant(2, 5, 'OO고', SchoolRole::Teacher, $teacherKey, [26, 27]);
$check($result['granted'] === ['user26'] && $result['refused'] === ['user27'] && $world->userRoles[27] === ['subscriber'], '역할 배정 담당은 자기 학교 사람에게만 역할을 줄 수 있어야 합니다.');
$accounts->userId = 2;
$before = $repo->rows;
$action->handle($post(['school_id' => 5, 'operation' => 'assign', 'role' => 'admin', 'logins' => 'user26', 'grant_admin' => '1', 'grant_admin_role' => $teacherKey]));
$check($last()->tone() === MessageTone::Danger && $repo->rows === $before, '거부되면 학교 배정도 바뀌지 않아야 합니다.');

echo "D-014 2단계 사용자 권한·학교 역할 검사 통과: {$checks}개 확인\n";
