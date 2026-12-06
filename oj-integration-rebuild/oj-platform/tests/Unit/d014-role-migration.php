<?php

declare(strict_types=1);

/*
 * D-014 phase 3: 한 번에 정리해 옮기기 (/oj-console/roles/migrate).
 */

use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonPermissionCatalog;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\Auth\Application\BuiltInRoleAddonCleanup;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Application\RoleMigrationService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolAdminCapabilities;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolRoleGrantService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopedUserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolService;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\RoleMigrationActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Console\RoleMigrationPageHandler;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraft;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftReference;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftStore;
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

/** Capabilities from roles, single-user grants and school admin appointments. */
final class M3Permissions implements Authorization
{
    /** @param array<int, list<string>> $extra */
    public function __construct(private readonly D014RoleWorld $world, private readonly M3Schools $schools, public array $extra = []) {}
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

        return in_array(SchoolRole::Admin, $this->schools->rows[$userId] ?? [], true) && in_array($capability, SchoolAdminCapabilities::IMPLIED, true);
    }
    public function canAny(int $userId, array $capabilities): bool
    { foreach ($capabilities as $c) { if ($this->can($userId, $c)) { return true; } } return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
}

final class M3Schools implements SchoolRepository
{
    /** @var array<int, School> */
    public array $schools = [];
    /** @var array<int, array<int, SchoolRole>> */
    public array $rows = [];
    public int $memberQueries = 0;
    public function all(): array { return array_values($this->schools); }
    public function find(int $schoolId): ?School { return $this->schools[$schoolId] ?? null; }
    public function defaultSchool(): ?School { return null; }
    public function create(string $name, bool $isDefault, int $actorUserId): int { return 0; }
    public function update(int $schoolId, string $name, string $status): void {}
    public function members(int $schoolId, int $limit, int $offset): array
    {
        ++$this->memberQueries;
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

final class M3Scope implements SchoolScope
{
    public function __construct(private readonly M3Schools $repo) {}
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolKeysOf(int $userId): array { $keys = array_keys($this->repo->rows[$userId] ?? []); return $keys === [] ? [0] : $keys; }
    public function adminSchoolKeysOf(int $userId): array
    { return array_keys(array_filter($this->repo->rows[$userId] ?? [], static fn (SchoolRole $r): bool => $r === SchoolRole::Admin)); }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $userId === 1; }
    public function userManagementSchoolKeysOf(int $userId): ?array { return $userId === 1 ? null : $this->schoolKeysOf($userId); }
    public function shareSchool(int $userId, int $otherUserId): bool { return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== []; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return $storedSchoolId ?? 0; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
}

/** Every user id that has roles in the world exists; findMany counts its calls. */
final class M3Users implements WordPressUserGateway
{
    public int $findManyCalls = 0;
    public function __construct(private readonly D014RoleWorld $world) {}
    public function currentUser(): ?UserIdentity { return null; }
    public function findById(int $userId): ?UserIdentity
    {
        return isset($this->world->userRoles[$userId])
            ? new UserIdentity($userId, 'user' . $userId, 'user' . $userId . '@example.test', '사용자 ' . $userId, $this->world->userRoles[$userId])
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
    public function findMany(array $userIds): array
    { ++$this->findManyCalls; return array_values(array_filter(array_map(fn (int $id) => $this->findById($id), $userIds))); }
}

/** Owner-bound in-memory form drafts. */
final class M3Drafts implements FormDraftStore
{
    /** @var array<string, FormDraft> */
    public array $values = [];
    private int $next = 1;
    public function store(string $draftType, int $ownerUserId, string $targetType, string $targetKey, array $payload, int $ttlSeconds = 86400): FormDraftReference
    {
        $reference = new FormDraftReference(sprintf('draft:v1:%08x-0000-4000-8000-%012x', $this->next, $this->next));
        ++$this->next;
        $this->values[$reference->value()] = new FormDraft($reference, $draftType, $ownerUserId, $targetType, $targetKey, $payload, 1000, 1000 + $ttlSeconds);
        return $reference;
    }
    public function find(FormDraftReference $reference, int $ownerUserId): ?FormDraft
    {
        $draft = $this->values[$reference->value()] ?? null;
        return $draft !== null && $draft->ownerUserId() === $ownerUserId ? $draft : null;
    }
    public function discard(FormDraftReference $reference, int $ownerUserId): void
    {
        if ($this->find($reference, $ownerUserId) !== null) { unset($this->values[$reference->value()]); }
    }
    public function purgeExpired(int $limit = 100): int { return 0; }
}

final class M3Security implements ActionSecurity
{
    public bool $valid = true;
    public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '">'; }
    public function verify(string $actionKey, HttpRequest $request): bool { return $this->valid; }
}

/** One complete site: roles, schools, services, handlers. */
final class M3Site
{
    public D014RoleWorld $world;
    public M3Schools $repo;
    public M3Permissions $permissions;
    public D014ChangeLog $log;
    public CustomRoleService $roles;
    public M3Users $users;
    public M3Drafts $drafts;
    public RoleMigrationService $migration;
    public D014Accounts $accounts;
    public M3Security $security;
    public D014Flash $flash;
    public D014Responder $responder;
    public RoleMigrationPageHandler $page;
    /** @var array<string, RoleMigrationActionHandler> */
    public array $actions = [];

    public function __construct(string $pluginRoot, bool $withSchools)
    {
        $builtIns = d014Roles($pluginRoot);
        $capabilities = d014Capabilities($pluginRoot);
        $this->world = new D014RoleWorld();
        $this->world->put('administrator', '관리자', ['read', 'manage_options', 'oj_manage_schools', 'oj_manage_roles', 'oj_access_console', 'oj_addon_demo_settings']);
        $this->world->put('subscriber', '구독자', ['read', 'oj_addon_demo_learn']);
        foreach ($builtIns->all() as $role) {
            $this->world->put($role->key(), $role->label(), $role->capabilities());
        }
        $this->world->userRoles[1] = ['administrator'];
        $this->world->userRoles[9] = ['administrator'];
        $this->repo = new M3Schools();
        if ($withSchools) {
            foreach ([5 => 'OO고', 8 => '△△중'] as $id => $name) {
                $this->repo->schools[$id] = new School($id, $name, 'active', false);
            }
        }
        $scope = new M3Scope($this->repo);
        $this->permissions = new M3Permissions($this->world, $this->repo);
        $this->log = new D014ChangeLog();
        $changes = new ChangeLogService($this->log, $this->repo, $scope, $this->permissions);
        $metadata = new D014Metadata();
        $this->roles = new CustomRoleService($this->world, $metadata, $builtIns, $capabilities, new AcceptedAddonPermissionCatalog(d014AddonCatalog()), $this->world,
            $this->permissions, new D014Clock(), require $pluginRoot . '/config/role-templates.php', $changes);
        $this->users = new M3Users($this->world);
        $schoolService = new SchoolService($this->repo, $this->users, $this->permissions);
        $assignments = new UserRoleService($this->users, $builtIns, new SchoolScopedUserRoleAssignmentPolicy(
            new class implements UserRoleAssignmentPolicy {
                public function allows(int $actorUserId, UserIdentity $target): bool
                { return $actorUserId !== $target->userId() && ! in_array('administrator', $target->roles(), true); }
            },
            $scope
        ), $this->roles);
        $cleanup = new BuiltInRoleAddonCleanup($this->world, $builtIns, $metadata, $changes);
        $grants = new SchoolRoleGrantService($this->roles, $assignments, $this->users, $this->permissions, $changes);
        $this->drafts = new M3Drafts();
        $world = $this->world;
        $this->migration = new RoleMigrationService($this->roles, $this->world, $builtIns, $capabilities, $this->users, $schoolService, $this->permissions,
            $assignments, $cleanup, $grants, $this->drafts, $changes, SchoolAdminCapabilities::IMPLIED,
            static fn (int $userId): array => array_keys(array_filter($world->userCaps[$userId] ?? [])));
        $this->accounts = new D014Accounts(1);
        $this->security = new M3Security();
        $this->flash = new D014Flash();
        $guard = new ActionGuard($this->security, $this->accounts, $this->permissions, new D014Attempts());
        foreach ([RoleMigrationActionHandler::TEMPLATE, RoleMigrationActionHandler::SAVE, RoleMigrationActionHandler::APPLY] as $key) {
            $this->actions[$key] = new RoleMigrationActionHandler($key, $this->migration, $guard, new ActionResponder($this->flash));
        }
        $this->responder = new D014Responder();
        $this->page = new RoleMigrationPageHandler($this->responder, $this->migration, new D014ActionUrls(), $this->security, $this->accounts);
    }

    /** @param array<string, mixed> $body */
    public function post(string $action, array $body): HttpResponse
    {
        return $this->actions[$action]->handle(new HttpRequest('POST', '/wp-admin/admin-post.php', [], $body));
    }

    /** @return array<string, string> query of the last redirect */
    public function query(HttpResponse $response): array
    {
        parse_str((string) parse_url($response->headers()['Location'] ?? '', PHP_URL_QUERY), $query);
        return array_map('strval', $query);
    }

    /** @param array<string, string> $query */
    public function view(array $query): string
    {
        $route = new RouteMatch(RouteDefinition::fromArray(['name' => 'console.roles.migrate', 'owner_module' => 'permission', 'feature_key' => 'permission',
            'path' => '/oj-console/roles/migrate', 'area' => 'console', 'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html']), []);
        $this->page->handle($route, new HttpRequest('GET', '/oj-console/roles/migrate', $query));
        return $this->responder->content;
    }

    public function lastTone(): MessageTone { return $this->flash->messages[count($this->flash->messages) - 1]->tone(); }
    public function lastBody(): string { return $this->flash->messages[count($this->flash->messages) - 1]->body(); }
}

$capabilities = d014Capabilities($pluginRoot);
$label = static fn (string $capability): string => (string) $capabilities->find($capability)?->label();
$site = new M3Site($pluginRoot, true);
$world = $site->world;
$migration = $site->migration;

// Leftovers from D-012: addon levels on built-in roles people still hold.
$world->roles['oj_class_manager']['caps']['oj_addon_demo_teach'] = true;
$world->roles['oj_submission_manager']['caps']['oj_addon_demo_settings'] = true;
$world->put('ojr_ai', 'AI 활동지 담당', ['read', 'oj_access_console', 'oj_addon_quiz_teach']);
// 10: 교사 at OO고 with class + group manager. 11: submission manager only. 12: △△중 school admin with user + problem manager.
// 13: student. 14: administrator. 15: teacher membership only. 16: board manager + the same capability given directly. 17: custom role only.
$world->userRoles += [10 => ['subscriber', 'oj_class_manager', 'oj_group_manager'], 11 => ['subscriber', 'oj_submission_manager'],
    12 => ['subscriber', 'oj_user_manager', 'oj_problem_manager'], 13 => ['subscriber'], 14 => ['administrator', 'oj_class_manager'],
    15 => ['subscriber'], 16 => ['subscriber', 'oj_board_manager'], 17 => ['subscriber', 'ojr_ai']];
$world->userCaps[16] = ['oj_manage_board' => true];
$site->repo->rows = [10 => [5 => SchoolRole::Teacher], 12 => [8 => SchoolRole::Admin], 13 => [5 => SchoolRole::Student], 15 => [8 => SchoolRole::Teacher], 16 => [5 => SchoolRole::Teacher]];
$site->permissions->extra[2] = ['oj_manage_roles', 'oj_manage_users'];
$rolesBefore = $world->roleKeys();

// 1. Operator only: page, actions, template creation.
$site->accounts->userId = 2;
$site->view([]);
$check($site->responder->status === 403 && ! str_contains($site->responder->content, '<form'), '사이트 운영자가 아니면 정리해 옮기기 화면을 열 수 없어야 합니다.');
$site->post(RoleMigrationActionHandler::TEMPLATE, ['template' => 'teacher']);
$check($site->lastTone() === MessageTone::Danger && count($site->roles->customRoles()) === 1, '사이트 운영자가 아니면 견본으로 만들 수 없어야 합니다.');
$site->post(RoleMigrationActionHandler::SAVE, ['step' => '1', 'skip' => ['teacher' => '1', 'school_operator' => '1']]);
$check($site->lastTone() === MessageTone::Danger && $site->drafts->values === [], '사이트 운영자가 아니면 계획을 만들 수 없어야 합니다.');
$check($throws(fn () => $migration->createTemplateRole(2, 'teacher'), '사이트 운영자만') && $throws(fn () => $migration->apply(2, 'x'), '사이트 운영자만'), '서비스도 사이트 운영자만 허용해야 합니다.');
$site->accounts->userId = 1;

// 2. Nonce.
$site->security->valid = false;
$site->post(RoleMigrationActionHandler::TEMPLATE, ['template' => 'teacher']);
$check($site->lastTone() === MessageTone::Danger && str_contains($site->lastBody(), '만료') && count($site->roles->customRoles()) === 1, '요청 확인 정보가 틀리면 아무것도 만들지 않아야 합니다.');
$site->security->valid = true;

// 3. Step 1: templates. Nothing exists yet, so proceeding needs a role or an explicit skip.
$html = $site->view([]);
$check($site->responder->status === 200 && str_contains($html, 'aria-current="step"><span class="ojp-migrate-steps__chip"><span class="ojp-migrate-steps__number" aria-hidden="true">1</span><span>추천 역할 확인')
    && substr_count($html, 'value="oj_role_migration_template"') === 2 && str_contains($html, 'name="skip[teacher]"'), '1단계는 견본마다 만들기 버튼과 건너뛰기 칸을 보여 줘야 합니다.');
$check(! str_contains($html, ' style=') && ! str_contains($html, '<script'), '인라인 style과 스크립트 없이 그려야 합니다.');
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '1']);
$check($site->lastTone() === MessageTone::Danger && str_contains($site->lastBody(), '교사, 학교 운영 담당') && ($site->query($response)['step'] ?? '') === '1', '추천 역할이 없고 건너뛰지 않으면 2단계로 갈 수 없어야 합니다.');
$logRows = count($site->log->rows);
$site->post(RoleMigrationActionHandler::TEMPLATE, ['template' => 'teacher']);
$teacherKey = $migration->templateStatus()['teacher']['role'];
$check($site->lastTone() === MessageTone::Success && $teacherKey === 'ojr_teacher' && $site->roles->find($teacherKey)?->template() === 'teacher'
    && $site->roles->find($teacherKey)?->label() === '교사', '견본으로 만들기는 견본 이름·권한 그대로 역할을 만들어야 합니다.');
$check(count($site->log->rows) === $logRows + 1 && end($site->log->rows)['item_label'] === '교사 역할 만들기', '견본으로 만든 역할은 변경 기록에 남아야 합니다.');
$check($throws(fn () => $migration->createTemplateRole(1, 'teacher'), '이미 있습니다'), '같은 견본으로 두 번 만들지 않아야 합니다.');
$operatorKey = $migration->createTemplateRole(1, 'school_operator');
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '1']);
$plan = $site->query($response)['plan'] ?? '';
$check(($site->query($response)['step'] ?? '') === '2' && $migration->loadPlan($plan, 1) !== null, '두 역할이 있으면 2단계로 넘어가야 합니다.');
$check($migration->loadPlan($plan, 2) === null, '계획은 만든 운영자만 읽을 수 있어야 합니다.');

// 4. Candidates: no administrators, no plain students; operators kept separately.
$candidates = $migration->candidates();
$check($candidates['ids'] === [10, 11, 12, 15, 16, 17], '대상은 기본·운영 역할 또는 학교 교사·관리자 지정이 있는 사람이어야 합니다: ' . json_encode($candidates['ids']));
$check(array_map(static fn (UserIdentity $u): int => $u->userId(), $candidates['operators']) === [14], '업무 역할을 가진 사이트 운영자는 그대로 유지 목록에 있어야 합니다.');

// 5. Recommendations and diffs.
$byId = [];
foreach ($migration->allPlans($migration->loadPlan($plan, 1)) as $person) {
    $byId[$person['userId']] = $person;
}
$p10 = $byId[10];
$check($p10['recommended'] === $teacherKey && str_contains($p10['reason'], 'OO고') && $p10['covered'] === ['oj_class_manager', 'oj_group_manager']
    && $p10['uncovered'] === [] && $p10['rolesAfter'] === [$teacherKey, 'subscriber'], '교사에게는 교사 역할을 추천하고 모두 담는 기본 역할은 빼야 합니다.');
$check($p10['lost'] === [] && in_array('oj_create_contests', $p10['gained'], true) && in_array('oj_addon_quiz_teach', $p10['gained'], true)
    && ! in_array('oj_addon_demo_teach', $p10['gained'], true) && in_array($label('oj_create_contests'), $p10['gainedLabels'], true)
    && in_array('퀴즈 운영', $p10['gainedLabels'], true), '이어지는 애드온 권한은 잃지도 새로 생기지도 않고, 새 권한은 이름으로 보여야 합니다.');
$p11 = $byId[11];
$check($p11['recommended'] === '' && $p11['target'] === '' && $p11['rolesAfter'] === $p11['rolesBefore'] && $p11['lost'] === ['oj_addon_demo_settings']
    && $p11['lostLabels'] === ['데모 관리'] && $p11['lostAddon'] === ['데모 관리'] && $p11['changed'], '추천이 없어도 기본 역할의 애드온 권한은 빠지므로 잃는 권한으로 보여야 합니다.');
$p12 = $byId[12];
$check($p12['recommended'] === $operatorKey && str_contains($p12['reason'], '△△중') && $p12['covered'] === [] && $p12['uncovered'] === ['oj_problem_manager', 'oj_user_manager']
    && $p12['rolesAfter'] === ['oj_problem_manager', 'oj_user_manager', $operatorKey, 'subscriber'] && $p12['lost'] === [], '학교 관리자에게는 학교 운영 담당을 추천하고, 담지 못하는 기본 역할은 남겨야 합니다.');
$check($byId[15]['recommended'] === $teacherKey && $byId[15]['lost'] === [] && $byId[15]['added'] === [$teacherKey], '학교 교사 지정만 있어도 교사 역할을 추천해야 합니다.');
$check($byId[16]['uncovered'] === ['oj_board_manager'] && $byId[17]['recommended'] === '' && ! $byId[17]['changed'], '추천과 바뀌지 않는 사람이 맞아야 합니다.');
$needed = array_map(static fn (array $p): int => $p['userId'], $migration->needingConfirmation(array_values($byId)));
$check($needed === [11, 12, 16], '확인 필요에는 남는 기본 역할이나 잃는 권한이 있는 사람만 있어야 합니다: ' . json_encode($needed));

// 6. Step 2 page and choices.
$html = $site->view(['step' => '2', 'plan' => $plan]);
$check(str_contains($html, 'name="choice[10]"') && str_contains($html, '추천대로 (교사)') && str_contains($html, '<li class="ojp-migrate-lost">− 잃는 권한 1개: 데모 관리</li>')
    && str_contains($html, 'ojp-role-addon-table ojp-migrate-table') && str_contains($html, '그대로 유지: 사이트 운영자 1명'), '2단계는 추천, 잃는 권한(빨강), 고르기, 그대로 유지할 운영자를 보여 줘야 합니다.');
$check(str_contains($html, 'data-label="바뀌는 권한"') && ! str_contains($html, ' style='), '좁은 화면에서 행을 쌓는 표여야 합니다.');
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '2', 'plan' => $plan, 'page' => '1', 'go' => 'step3',
    'choice' => ['10' => 'recommended', '15' => 'none', '17' => 'ojr_ai', '11' => 'oj_class_manager']]);
$check($migration->loadPlan($plan, 1) === null, '단계를 저장하면 이전 계획은 지워야 합니다.');
$plan = $site->query($response)['plan'];
$stored = $migration->loadPlan($plan, 1);
$check(($site->query($response)['step'] ?? '') === '3' && $stored['choices'] === ['15' => 'none', '17' => 'ojr_ai'], '변경 없음과 운영 역할만 저장하고, 기본 업무 역할은 고를 수 없어야 합니다.');

// 7. Step 3: drop decisions, real effective permissions, accepting losses.
$html = $site->view(['step' => '3', 'plan' => $plan]);
$check(str_contains($html, 'name="decision[12][oj_user_manager]" value="drop"') && str_contains($html, 'name="accept"')
    && str_contains($html, '/oj-console/roles/edit?role=' . $operatorKey) === false && str_contains($html, '2단계에서 그 단계를 담은 운영 역할을 고르세요'), '3단계는 남길지 뺄지와 잃는 권한 확인을 보여 줘야 합니다.');
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '3', 'plan' => $plan, 'go' => 'step4', 'shown' => ['11', '12', '16'],
    'decision' => ['12' => ['oj_user_manager' => 'drop', 'oj_problem_manager' => 'keep'], '16' => ['oj_board_manager' => 'drop']]]);
$check($site->lastTone() === MessageTone::Danger && ($site->query($response)['step'] ?? '') === '3', '잃는 권한을 확인하지 않으면 4단계로 갈 수 없어야 합니다.');
$plan = $site->query($response)['plan'];
$plans = [];
foreach ($migration->allPlans($migration->loadPlan($plan, 1)) as $person) {
    $plans[$person['userId']] = $person;
}
$check($plans[12]['drops'] === ['oj_user_manager'] && $plans[12]['lost'] === ['oj_view_deleted_users'] && $plans[12]['lostLabels'] === [$label('oj_view_deleted_users')],
    '빼기로 고르면 그 역할에서만 오던 권한만 잃어야 합니다 (학교 관리자 지정·다른 역할로 이어지는 권한은 제외).');
$check($plans[16]['drops'] === ['oj_board_manager'] && $plans[16]['lost'] === [], '개별 지정으로 계속 가진 권한은 잃는 권한이 아니어야 합니다.');
$check($plans[15]['target'] === '' && ! $plans[15]['changed'] && $plans[17]['target'] === 'ojr_ai' && ! $plans[17]['changed'], '변경 없음과 이미 가진 역할은 바뀌는 것이 없어야 합니다.');
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '3', 'plan' => $plan, 'go' => 'step4', 'accept' => '1', 'shown' => ['11', '12', '16'],
    'decision' => ['12' => ['oj_user_manager' => 'drop'], '16' => ['oj_board_manager' => 'drop']]]);
$plan = $site->query($response)['plan'];
$check(($site->query($response)['step'] ?? '') === '4' && is_array($migration->loadPlan($plan, 1)['snapshot']), '확인하면 4단계로 가고 확인한 내용을 기억해야 합니다.');

// 8. Step 4 summary; data changed since preview → nothing applied, re-confirm needed.
$html = $site->view(['step' => '4', 'plan' => $plan]);
$check(str_contains($html, '<dt>바뀌는 사람</dt><dd>4명</dd>') && str_contains($html, 'value="oj_role_migration_apply"') && str_contains($html, '<dt>애드온 권한을 정리할 기본 역할</dt><dd>2개</dd>'),
    '4단계는 요약과 적용 버튼을 보여 줘야 합니다.');
$world->userRoles[10][] = 'oj_contest_manager';
$beforeApply = $world->userRoles;
$response = $site->post(RoleMigrationActionHandler::APPLY, ['plan' => $plan]);
$check($site->lastTone() === MessageTone::Warning && str_contains($site->lastBody(), '사용자 10 (user10)') && $world->userRoles === $beforeApply
    && ! empty($world->roles['oj_class_manager']['caps']['oj_addon_demo_teach']), '미리보기 뒤 바뀌면 아무것도 적용하지 않고 바뀐 사람을 알려야 합니다.');
$html = $site->view(['step' => '4', 'plan' => $plan]);
$check(str_contains($html, '미리보기 뒤에 바뀐 사람 1명') && ! str_contains($html, 'value="oj_role_migration_apply"') && str_contains($html, '바뀐 내용으로 다시 확인'), '바뀌었으면 다시 확인을 요구해야 합니다.');
$site->repo->rows[18] = [5 => SchoolRole::Teacher];
$world->userRoles[18] = ['subscriber'];
$check(in_array('사용자 18 (user18) · 새로 대상이 됨', $migration->changedSinceSnapshot($migration->loadPlan($plan, 1), $migration->allPlans($migration->loadPlan($plan, 1))), true), '새로 대상이 된 사람도 바뀐 것으로 알려야 합니다.');
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '4', 'plan' => $plan]);
$plan = $site->query($response)['plan'];
$check($migration->changedSinceSnapshot($migration->loadPlan($plan, 1), $migration->allPlans($migration->loadPlan($plan, 1))) === [], '다시 확인하면 지금 내용이 확인한 내용이 되어야 합니다.');
$check($throws(fn () => $migration->apply(1, 'draft:v1:00000000-0000-4000-8000-000000000000'), '만료'), '없는 계획은 적용할 수 없어야 합니다.');

// 9. Apply.
$logRows = count($site->log->rows);
$notices = count($site->log->notices);
$response = $site->post(RoleMigrationActionHandler::APPLY, ['plan' => $plan]);
$query = $site->query($response);
$check($site->lastTone() === MessageTone::Success && ($query['step'] ?? '') === 'done' && $migration->loadPlan($plan, 1) === null, '적용하면 결과 화면으로 가고 계획은 지워야 합니다.');
$check($world->userRoles[10] === ['subscriber', 'oj_contest_manager', $teacherKey] || $world->userRoles[10] === ['subscriber', $teacherKey, 'oj_contest_manager'],
    '교사 역할을 더하고 모두 담는 기본 역할은 빼야 합니다: ' . json_encode($world->userRoles[10]));
$check($world->userRoles[11] === ['subscriber', 'oj_submission_manager'] && in_array('oj_problem_manager', $world->userRoles[12], true)
    && ! in_array('oj_user_manager', $world->userRoles[12], true) && in_array($operatorKey, $world->userRoles[12], true), '남기기·빼기 선택대로 바꿔야 합니다.');
$check($world->userRoles[16] === ['subscriber', $teacherKey] && $world->userRoles[15] === ['subscriber'] && $world->userRoles[18] === ['subscriber', $teacherKey], '빼기와 변경 없음과 새 대상이 반영되어야 합니다.');
$check($world->userRoles[13] === ['subscriber'] && $world->userRoles[14] === ['administrator', 'oj_class_manager'] && $world->userRoles[1] === ['administrator'], '학생과 사이트 운영자는 그대로여야 합니다.');
foreach (d014Roles($pluginRoot)->all() as $role) {
    $check($world->capsOf($role->key()) === (static function (array $c): array { sort($c); return $c; })($role->capabilities()), '기본 업무 역할은 정의된 권한만 남아야 합니다: ' . $role->key());
}
$newRoles = array_values(array_diff($world->roleKeys(), $rolesBefore));
sort($newRoles);
$check($newRoles === [$operatorKey, $teacherKey], '견본 역할 말고는 역할을 만들지 않아야 합니다 (이전용 역할 없음): ' . json_encode($newRoles));
foreach ($world->roles as $role) {
    $check(! str_contains($role['name'], '(이전)') && ! str_contains($role['name'], '-애드온'), '이전용 역할 이름이 없어야 합니다.');
}
$rows = array_slice($site->log->rows, $logRows);
$personRows = array_values(array_filter($rows, static fn (array $r): bool => str_starts_with($r['item_key'], 'user-roles:')));
$summaryRows = array_values(array_filter($rows, static fn (array $r): bool => $r['item_key'] === 'role-migration'));
$cleanupRows = array_values(array_filter($rows, static fn (array $r): bool => str_starts_with($r['item_key'], 'role:oj_')));
$check(array_map(static fn (array $r): string => $r['item_key'], $personRows) === ['user-roles:10', 'user-roles:11', 'user-roles:12', 'user-roles:16', 'user-roles:18'],
    '바뀐 사람마다 변경 기록이 한 줄씩 있어야 합니다: ' . json_encode(array_column($personRows, 'item_key')));
$row12 = json_decode($personRows[2]['after_value'], true);
$check(json_decode($personRows[2]['before_value'], true)['역할'] === ['OJ 문제 관리자', 'OJ 사용자 관리자', '학습자'] && in_array('학교 운영 담당', $row12['역할'], true)
    && $row12['잃은 권한'] === [$label('oj_view_deleted_users')] && $personRows[2]['source'] === '역할과 권한', '변경 기록에 이전·이후 역할과 권한 차이가 있어야 합니다.');
$summary = json_decode($summaryRows[0]['after_value'] ?? 'null', true);
$check(count($summaryRows) === 1 && $summary['바뀐 사람'] === 5 && $summary['애드온 권한을 정리한 기본 역할'] === 2 && count($cleanupRows) === 2, '요약 기록 한 줄과 기본 역할 정리 기록이 있어야 합니다.');
$newNotices = array_slice($site->log->notices, $notices);
$summaryNotices = array_values(array_filter($newNotices, static fn (array $n): bool => $n['change'] === $summaryRows[0]['id']));
$personNotices = array_values(array_filter($newNotices, static fn (array $n): bool => in_array($n['change'], array_column($personRows, 'id'), true)));
$check($summaryNotices === [['user' => 9, 'change' => $summaryRows[0]['id']]] && $personNotices === [], '다른 사이트 운영자에게 요약을 한 번 알리고 사람별 기록은 알리지 않아야 합니다.');
$html = $site->view($query);
$check(str_contains($html, '<dt>바뀐 사람</dt><dd>5명</dd>') && str_contains($html, 'href="/oj-console/changes"') && str_contains($html, 'href="/oj-console/roles"'), '결과 화면은 개수와 돌아갈 링크를 보여 줘야 합니다.');
$site->accounts->userId = 9;
$site->view($query);
$check(str_contains($site->responder->content, '적용 결과를 찾지 못했습니다'), '결과는 적용한 운영자만 볼 수 있어야 합니다.');
$site->accounts->userId = 1;

// 10. Idempotent: a second run has nothing pending.
$again = $migration->allPlans($migration->newPlan());
$pending = array_values(array_map(static fn (array $p): int => $p['userId'], array_filter($again, static fn (array $p): bool => $p['changed'])));
$check($pending === [15] && $migration->needingConfirmation($again) === [] && $migration->leftoverRoleCount() === 0,
    '다시 열면 이미 옮긴 사람은 바뀔 것이 없고, 변경 없음으로 두었던 사람만 다시 추천되어야 합니다: ' . json_encode($pending));
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '1']);
$plan = $site->query($response)['plan'];
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '2', 'plan' => $plan, 'go' => 'step3', 'choice' => ['15' => 'none']]);
$plan = $site->query($response)['plan'];
$response = $site->post(RoleMigrationActionHandler::SAVE, ['step' => '3', 'plan' => $plan, 'go' => 'step4']);
$plan = $site->query($response)['plan'];
$html = $site->view(['step' => '4', 'plan' => $plan]);
$check(str_contains($html, '옮길 사람이 없습니다') && ! str_contains($html, 'value="oj_role_migration_apply"'), '다시 실행하면 적용할 것이 없다고 보여 줘야 합니다.');

// 11. Skipping a template: school admins fall back to the 교사 role; skipped templates are never recommended.
$skipPlan = ['skip' => ['school_operator' => true]] + $migration->newPlan();
$world->userRoles[19] = ['subscriber'];
$site->repo->rows[19] = [8 => SchoolRole::Admin];
$migration->candidates();
$p19 = $migration->plansFor([19], $skipPlan)[0];
$check($p19['recommended'] === $teacherKey && $migration->plansFor([19], ['skip' => ['school_operator' => true, 'teacher' => true]] + $migration->newPlan())[0]['recommended'] === '',
    '건너뛴 견본은 추천하지 않아야 합니다.');

// 12. A default-school-only site, pagination and efficiency.
$single = new M3Site($pluginRoot, false);
$single->world->roles['oj_group_manager']['caps']['oj_addon_quiz_teach'] = true;
for ($id = 100; $id < 160; ++$id) {
    $single->world->userRoles[$id] = ['subscriber', 'oj_group_manager'];
}
$single->world->userRoles[160] = ['subscriber', 'oj_notice_manager'];
$single->migration->createTemplateRole(1, 'teacher');
$response = $single->post(RoleMigrationActionHandler::SAVE, ['step' => '1', 'skip' => ['school_operator' => '1']]);
$singlePlan = $single->query($response)['plan'];
$check(($single->query($response)['step'] ?? '') === '2', '견본 하나를 건너뛰면 2단계로 갈 수 있어야 합니다.');
$single->users->findManyCalls = 0;
$html = $single->view(['step' => '2', 'plan' => $singlePlan, 'page' => '2']);
$check(str_contains($html, '대상 61명') && str_contains($html, '<span>2 / 2</span>') && substr_count($html, 'name="choice[') === 11
    && str_contains($html, 'name="choice[160]"') && ! str_contains($html, 'name="choice[100]"'), '한 쪽에 50명씩 나눠 보여 줘야 합니다.');
$check($single->users->findManyCalls === 2 && $single->repo->memberQueries === 0, '사람 목록은 쪽마다 한꺼번에 읽어야 합니다.');
$response = $single->post(RoleMigrationActionHandler::SAVE, ['step' => '2', 'plan' => $singlePlan, 'page' => '2', 'go' => 'prev', 'choice' => ['160' => 'none']]);
$check(($single->query($response)['page'] ?? '') === '' && ($single->query($response)['step'] ?? '') === '2', '이전 쪽으로 가면서 선택을 저장해야 합니다.');
$singlePlan = $single->query($response)['plan'];
$response = $single->post(RoleMigrationActionHandler::SAVE, ['step' => '3', 'plan' => $singlePlan, 'go' => 'step4']);
$singlePlan = $single->query($response)['plan'];
$single->post(RoleMigrationActionHandler::APPLY, ['plan' => $singlePlan]);
$teacher = $single->migration->templateStatus()['teacher']['role'];
$check($single->lastTone() === MessageTone::Success && $single->world->userRoles[100] === ['subscriber', $teacher] && $single->world->userRoles[159] === ['subscriber', $teacher]
    && $single->world->userRoles[160] === ['subscriber', 'oj_notice_manager'] && $single->world->capsOf('oj_group_manager') === ['oj_access_console', 'oj_create_groups', 'oj_manage_own_groups', 'read'],
    '기본 학교만 쓰는 사이트도 업무 역할로 교사를 추천해 옮겨야 합니다.');
$check($single->migration->summarize($single->migration->allPlans($single->migration->newPlan()))['changed'] === 0, '기본 학교 사이트도 다시 실행하면 바뀔 것이 없어야 합니다.');

echo "D-014 3단계 정리해 옮기기 검사 통과: {$checks}개 확인\n";
