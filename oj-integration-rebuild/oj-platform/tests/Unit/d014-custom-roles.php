<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonPermissionCatalog;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCapabilityLedger;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCapabilityLifecycle;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\Auth\Application\BuiltInRoleAddonCleanup;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopedUserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Application\UserRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserRoleAssignmentPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\CleanupBuiltInRoleAddonsActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\DeleteCustomRoleActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\SaveAddonCapabilityAssignmentsActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\SaveCustomRoleActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\SyncRolePresetsActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Console\RoleEditorPageHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Console\RoleListPageHandler;
use CodingPanda\OjPlatform\Modules\Permission\Application\PermissionInstaller;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionCatalog;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;
use CodingPanda\OjPlatform\Modules\Permission\Infrastructure\WordPress\WordPressRoleSynchronizer;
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

// WordPress role API over the in-memory world, for the real role synchronizer.
final class D014WpRole
{
    public array $capabilities = [];
    public function __construct(private readonly string $key) { $this->capabilities = $GLOBALS['d014_world']->roles[$key]['caps']; }
    public function add_cap(string $capability, bool $grant = true): void { $GLOBALS['d014_world']->roles[$this->key]['caps'][$capability] = $grant; $this->capabilities[$capability] = $grant; }
    public function remove_cap(string $capability): void { unset($GLOBALS['d014_world']->roles[$this->key]['caps'][$capability], $this->capabilities[$capability]); }
}
if (! function_exists('get_role')) {
    function get_role(string $key): ?object { return isset($GLOBALS['d014_world']->roles[$key]) ? new D014WpRole($key) : null; }
}
if (! function_exists('add_role')) {
    function add_role(string $key, string $label, array $caps): ?object { $GLOBALS['d014_world']->put($key, $label, array_keys(array_filter($caps))); return new D014WpRole($key); }
}

final class D014Ledger implements AddonCapabilityLedger
{
    public array $rows = [];
    public int $writes = 0;
    public function all(): array { return $this->rows; }
    public function remember(string $pluginFile, string $addon, string $label, array $levels): void
    {
        $row = ['addon' => $addon, 'label' => $label, 'levels' => $levels];
        if (($this->rows[$pluginFile] ?? null) !== $row) { $this->rows[$pluginFile] = $row; ++$this->writes; }
    }
    public function forget(string $pluginFile): void { unset($this->rows[$pluginFile]); }
}

$world = new D014RoleWorld();
$GLOBALS['d014_world'] = $world;
$builtIns = d014Roles($pluginRoot);
$capabilities = d014Capabilities($pluginRoot);
$config = require $pluginRoot . '/config/role-templates.php';
$reset = static function () use ($world, $builtIns): void {
    $world->roles = [];
    $world->userRoles = [];
    $world->userCaps = [];
    $world->put('administrator', '관리자', ['read', 'manage_options', 'oj_manage_schools', 'oj_addon_demo_learn', 'oj_addon_demo_teach', 'oj_addon_demo_settings']);
    $world->put('subscriber', '구독자', ['read']);
    foreach ($builtIns->all() as $role) {
        $world->put($role->key(), $role->label(), $role->capabilities());
    }
};
$reset();

$catalog = d014AddonCatalog();
$addons = new AcceptedAddonPermissionCatalog($catalog);
$log = new D014ChangeLog();
$scope = new D014SchoolScope();
// 1 site operator; 2 role manager of school 5; 9 another site operator.
$permissions = new D014Permissions([1 => ['oj_manage_schools', 'oj_manage_roles'], 2 => ['oj_manage_roles'], 9 => ['oj_manage_schools']]);
$changes = new ChangeLogService($log, new D014SchoolRepository(), $scope, $permissions);
$metadata = new D014Metadata();
$noInactive = new class implements AddonPermissionCatalog { public function groups(): array { return []; } };
$service = new CustomRoleService($world, $metadata, $builtIns, $capabilities, $addons, $world, $permissions, new D014Clock(), $config, $changes, $noInactive);
$cleanup = new BuiltInRoleAddonCleanup($world, $builtIns, $metadata, $changes);
$accounts = new D014Accounts(1);
$flash = new D014Flash();
$guard = new ActionGuard(new D014Security(), $accounts, $permissions, new D014Attempts());
$responder = new ActionResponder($flash);
$lastMessage = static fn () => $flash->messages[count($flash->messages) - 1];
$post = static fn (array $body): HttpRequest => new HttpRequest('POST', '/wp-admin/admin-post.php', [], $body);

// 1. Capability computation: read + OJ + addon levels, console access automatically.
$computed = $service->computeCapabilities(['oj_create_classes'], [], []);
$check($computed === ['read', 'oj_access_console', 'oj_create_classes'], 'OJ 권한이 있으면 콘솔 접근이 자동으로 들어가야 합니다.');
$computed = $service->computeCapabilities([], ['demo' => '1'], []);
$check($computed === ['read', 'oj_addon_demo_learn'], '참여만 있는 역할은 콘솔 접근이 없어야 합니다.');
$computed = $service->computeCapabilities([], [], ['demo' => 'admin', 'quiz' => 'bogus']);
$check($computed === ['read', 'oj_access_console', 'oj_addon_demo_teach', 'oj_addon_demo_settings'], '관리 단계는 운영을 포함하고 콘솔 접근을 엽니다. 알 수 없는 선택은 없음입니다.');
$check($throws(fn () => $service->computeCapabilities(['oj_manage_schools'], [], []), '사이트 운영'), '학교 관리(oj_manage_schools)는 역할에 넣을 수 없어야 합니다.');
$check($throws(fn () => $service->computeCapabilities(['oj_addon_demo_teach'], [], [])), '애드온 권한을 OJ 권한처럼 넣을 수 없어야 합니다.');
$selectable = array_map(static fn ($d) => $d->key(), $service->selectableCapabilities());
$check(! in_array('oj_manage_schools', $selectable, true) && ! in_array('oj_access_console', $selectable, true), '편집기에 학교 관리와 콘솔 접근을 직접 고르는 칸이 없어야 합니다.');

// 2. Templates produce the documented capabilities.
$teacher = $service->templateCapabilities('teacher');
foreach (['oj_access_console', 'oj_manage_classes', 'oj_create_classes', 'oj_edit_classes', 'oj_manage_class_members', 'oj_view_class_reports', 'oj_export_classes',
    'oj_create_groups', 'oj_manage_own_groups', 'oj_manage_contests', 'oj_create_contests', 'oj_edit_contests', 'oj_manage_contest_participants', 'oj_view_contest_reports', 'oj_export_contests',
    'oj_manage_problems', 'oj_create_problems', 'oj_edit_problems', 'oj_manage_testcases', 'oj_manage_problem_books', 'oj_manage_quizzes', 'oj_view_hidden_problems',
    'oj_addon_demo_teach', 'oj_addon_quiz_teach'] as $capability) {
    $check(in_array($capability, $teacher, true), '교사 견본에 ' . $capability . ' 권한이 있어야 합니다.');
}
foreach (['oj_manage_submissions', 'oj_view_submission_detail', 'oj_view_submission_code', 'oj_rejudge_submissions', 'oj_delete_submissions', 'oj_delete_problems', 'oj_change_problem_ids', 'oj_manage_problem_xml',
    'oj_manage_settings', 'oj_manage_system', 'oj_manage_smtp', 'oj_manage_schools', 'oj_manage_users', 'oj_addon_demo_learn', 'oj_addon_demo_settings'] as $capability) {
    $check(! in_array($capability, $teacher, true), '교사 견본에 ' . $capability . ' 권한이 있으면 안 됩니다.');
}
$schoolOperator = $service->templateCapabilities('school_operator');
$extra = array_values(array_diff($schoolOperator, $teacher));
sort($extra);
$check($extra === ['oj_approve_user_registrations', 'oj_create_users', 'oj_deactivate_users', 'oj_edit_users', 'oj_manage_submissions', 'oj_manage_users',
    'oj_rejudge_submissions', 'oj_view_submission_code', 'oj_view_submission_detail']
    && ! in_array('oj_delete_submissions', $schoolOperator, true)
    && array_diff($teacher, $schoolOperator) === [], '학교 운영 담당 견본은 교사 + 학교 사용자 관리 + 자기 학교 제출 조회·재채점이어야 합니다.');
$check($world->roleKeys() === array_keys($world->roles) && ! isset($world->roles['ojr_teacher']), '견본을 여는 것만으로는 역할이 만들어지지 않아야 합니다.');

// 3. Operators make roles; the WordPress role holds exactly the computed capabilities.
$key = $service->save(1, '', '  교사  ', '수업 운영', $service->templateDraft('teacher')['capabilities'], [], ['demo' => 'operate', 'quiz' => 'operate'], 'teacher');
$check($key === 'ojr_teacher' && $world->capsOf('ojr_teacher') === (static function () use ($teacher) { $c = $teacher; sort($c); return $c; })(), '견본으로 만든 역할은 견본 권한과 같아야 합니다.');
$check($world->label('ojr_teacher') === '교사' && $metadata->rows['ojr_teacher']['template'] === 'teacher' && $metadata->rows['ojr_teacher']['created_by'] === 1, '이름·견본·만든 사람을 남겨야 합니다.');
$created = end($log->rows);
$check($created['source'] === '역할과 권한' && $created['item_key'] === 'role:ojr_teacher' && $created['before_value'] === null
    && in_array('oj_create_classes', json_decode($created['after_value'], true)['권한'], true), '역할 만들기를 변경 기록에 권한 목록과 함께 남겨야 합니다.');
$check(in_array(['user' => 9, 'change' => $created['id']], $log->notices, true) && ! in_array(['user' => 1, 'change' => $created['id']], $log->notices, true), '다른 사이트 운영자에게 알려야 합니다.');
$check($throws(fn () => $service->save(1, '', '교사', '', [], [], []), '같은 이름'), '같은 이름의 역할은 만들 수 없어야 합니다.');
$check($throws(fn () => $service->save(1, '', 'OJ 제출 관리자', '', [], [], [])), '기본 역할과 같은 이름은 쓸 수 없어야 합니다.');
$aiKey = $service->save(1, '', 'AI 활동지 담당', '', [], [], ['demo' => 'operate']);
$check($aiKey === 'ojr_role_1' && $world->capsOf('ojr_role_1') === ['oj_access_console', 'oj_addon_demo_teach', 'read'], '애드온 운영 하나만 담은 역할도 만들 수 있어야 합니다.');
$check($service->find('ojr_role_1')?->addonLevels()['demo'] === ['participate' => false, 'teacher' => 'operate', 'partial' => false], '저장한 단계를 다시 읽을 수 있어야 합니다.');

// 4. Decision 3: only site operators define roles or save addon levels.
$before = $world->roles;
$check($throws(fn () => $service->save(2, '', '역할 관리자가 만든 역할', '', [], [], []), '사이트 운영자만'), '역할 관리자는 역할을 만들 수 없어야 합니다.');
$check($throws(fn () => $service->save(2, 'ojr_teacher', '교사', '', [], [], [])), '역할 관리자는 역할을 고칠 수 없어야 합니다.');
$check($throws(fn () => $service->delete(2, 'ojr_role_1')), '역할 관리자는 역할을 지울 수 없어야 합니다.');
$check($throws(fn () => $service->saveAddonLevels(2, 'subscriber', ['demo' => '1'], [])), '역할 관리자는 애드온 단계를 저장할 수 없어야 합니다.');
$check($world->roles === $before, '거부된 요청은 아무것도 바꾸지 않아야 합니다.');

$saveAddons = new SaveAddonCapabilityAssignmentsActionHandler($service, $guard, $responder);
$accounts->userId = 2;
$saveAddons->handle($post(['role' => 'subscriber', 'participate' => ['demo' => '1']]));
$check($lastMessage()->tone() === MessageTone::Danger && $world->capsOf('subscriber') === ['read'], '애드온 권한 저장 동작도 사이트 운영자만 해야 합니다.');

// 5. Built-in job roles are locked: no addon levels, no edits.
$accounts->userId = 1;
$saveAddons->handle($post(['role' => 'oj_submission_manager', 'teacher' => ['demo' => 'operate']]));
$check($lastMessage()->tone() === MessageTone::Danger && ! in_array('oj_addon_demo_teach', $world->capsOf('oj_submission_manager'), true), '기본 업무 역할에는 애드온 권한을 줄 수 없어야 합니다.');
$check($throws(fn () => $service->saveAddonLevels(1, 'oj_class_manager', [], ['demo' => 'operate']), '기본 업무 역할'), '서비스도 기본 업무 역할을 거부해야 합니다.');
$check($throws(fn () => $service->save(1, 'oj_class_manager', '수업', '', ['oj_manage_classes'], [], [])), '기본 업무 역할은 역할 저장으로 고칠 수 없어야 합니다.');
$saveRole = new SaveCustomRoleActionHandler($service, $guard, $responder);
$response = $saveRole->handle($post(['role' => 'oj_class_manager', 'label' => '바꾼 수업', 'capabilities' => ['oj_manage_classes']]));
$check($lastMessage()->tone() === MessageTone::Danger && $world->label('oj_class_manager') === 'OJ 수업 관리자', '역할 저장 동작도 기본 업무 역할을 거부해야 합니다.');
$check(! isset($service->addonPickerRoles()['oj_class_manager']) && array_slice(array_keys($service->addonPickerRoles()), 0, 2) === ['administrator', 'subscriber']
    && isset($service->addonPickerRoles()['ojr_teacher']), '애드온 권한 선택지는 관리자·학습자·운영 역할뿐이어야 합니다.');

$saveAddons->handle($post(['role' => 'subscriber', 'participate' => ['demo' => '1'], 'teacher' => ['demo' => 'admin']]));
$check($lastMessage()->tone() === MessageTone::Success && $world->capsOf('subscriber') === ['oj_addon_demo_learn', 'read'], '학습자는 참여만 받아야 합니다.');
$check(str_contains((string) end($log->rows)['item_label'], '애드온 권한'), '애드온 단계 저장을 변경 기록에 남겨야 합니다.');
$saveAddons->handle($post(['role' => 'ojr_role_1', 'participate' => ['demo' => '1'], 'teacher' => ['demo' => 'admin']]));
$check($world->capsOf('ojr_role_1') === ['oj_access_console', 'oj_addon_demo_learn', 'oj_addon_demo_settings', 'oj_addon_demo_teach', 'read'], '운영 역할의 애드온 단계도 표에서 저장해야 합니다.');

// 6. Role managers assign custom roles within their schools only.
$allowAll = new class implements UserRoleAssignmentPolicy { public function allows(int $actorUserId, UserIdentity $target): bool { return $actorUserId !== $target->userId(); } };
$users = new D014Users($world);
$assignments = new UserRoleService($users, $builtIns, new SchoolScopedUserRoleAssignmentPolicy($allowAll, $scope), $service);
$world->userRoles[3] = ['subscriber'];
$assignments->assign(2, 3, ['ojr_teacher', 'oj_group_manager']);
$check($world->userRoles[3] === ['subscriber', 'ojr_teacher', 'oj_group_manager'], '역할 관리자는 같은 학교 사용자에게 운영 역할을 줄 수 있어야 합니다.');
$check($throws(fn () => $assignments->assign(2, 4, ['ojr_teacher'])), '다른 학교 사용자에게는 역할을 줄 수 없어야 합니다.');
$check(! isset($world->userRoles[4]), '다른 학교 사용자의 역할은 그대로여야 합니다.');
$check($throws(fn () => $assignments->assign(2, 3, ['ojr_missing'])), '없는 역할은 줄 수 없어야 합니다.');
$assignments->assign(2, 3, ['oj_group_manager']);
$check($world->userRoles[3] === ['subscriber', 'oj_group_manager'], '운영 역할도 같은 방식으로 뺄 수 있어야 합니다.');
$assignments->assign(2, 3, ['ojr_teacher']);

// 7. Deleting a role someone holds is refused with the count.
$deleteRole = new DeleteCustomRoleActionHandler($service, $guard, $responder);
$deleteRole->handle($post(['role' => 'ojr_teacher']));
$check($lastMessage()->tone() === MessageTone::Danger && str_contains($lastMessage()->body(), '1명') && isset($world->roles['ojr_teacher']), '사람이 가진 역할은 인원과 함께 삭제를 거부해야 합니다.');
$assignments->assign(2, 3, []);
$deleteRole->handle($post(['role' => 'ojr_teacher']));
$check($lastMessage()->tone() === MessageTone::Success && ! isset($world->roles['ojr_teacher']) && ! isset($metadata->rows['ojr_teacher']), '아무도 없는 역할은 지울 수 있어야 합니다.');
$check(str_contains((string) end($log->rows)['item_label'], '지우기') && end($log->rows)['after_value'] === null, '역할 삭제를 변경 기록에 남겨야 합니다.');
$check($throws(fn () => $service->delete(1, 'oj_class_manager'), '기본 업무 역할'), '기본 업무 역할은 지울 수 없어야 합니다.');

// 8. Upgrade step: strip built-in addon leftovers nobody holds, keep the rest for 정리.
$reset();
$world->roles['oj_board_manager']['caps']['oj_addon_demo_teach'] = true;
$world->roles['oj_class_manager']['caps']['oj_addon_demo_teach'] = true;
$world->roles['oj_class_manager']['caps']['oj_addon_quiz_teach'] = true;
$world->userRoles[5] = ['subscriber', 'oj_class_manager'];
$service->save(1, '', '수업 애드온', '', [], [], ['demo' => 'operate']);
$world->roles['subscriber']['caps']['oj_addon_demo_learn'] = true;
$rowsBefore = count($log->rows);
$cleanup->migrateOnce();
$check(! in_array('oj_addon_demo_teach', $world->capsOf('oj_board_manager'), true), '담당자가 없는 기본 역할의 애드온 권한은 업그레이드 때 빠져야 합니다.');
$check(in_array('oj_addon_demo_teach', $world->capsOf('oj_class_manager'), true) && in_array('oj_addon_quiz_teach', $world->capsOf('oj_class_manager'), true), '담당자가 있는 기본 역할은 미리 빼지 않아야 합니다.');
$check(in_array('oj_addon_demo_teach', $world->capsOf('ojr_role_1'), true) && in_array('oj_addon_demo_learn', $world->capsOf('subscriber'), true)
    && in_array('oj_addon_demo_settings', $world->capsOf('administrator'), true), '운영 역할·학습자·관리자는 건드리지 않아야 합니다.');
$check(count($log->rows) === $rowsBefore + 1 && end($log->rows)['actor_user_id'] === 0 && str_contains(end($log->rows)['item_label'], 'OJ 게시판 관리자'), '업그레이드 정리를 플랫폼 기록으로 남겨야 합니다.');
$check(in_array('oj_manage_board', $world->capsOf('oj_board_manager'), true), '정리는 OJ 권한을 건드리지 않아야 합니다.');
$world->roles['oj_board_manager']['caps']['oj_addon_demo_teach'] = true;
$cleanup->migrateOnce();
$check(in_array('oj_addon_demo_teach', $world->capsOf('oj_board_manager'), true) && count($log->rows) === $rowsBefore + 1, '업그레이드 정리는 한 번만 실행되어야 합니다.');
unset($world->roles['oj_board_manager']['caps']['oj_addon_demo_teach']);

// 9. The roles page tells who still depends on a built-in role's addon grants.
$page = new RoleListPageHandler(new D014Responder(), $service, $cleanup, $builtIns, $world, $world, new D014ActionUrls(), new D014Security(),
    $accounts, $permissions, $users, static fn (int $userId): string => '한빛중');
$pageResponder = (new ReflectionProperty($page, 'pages'))->getValue($page);
$route = new RouteMatch(RouteDefinition::fromArray(['name' => 'console.roles.index', 'owner_module' => 'auth', 'feature_key' => 'auth', 'path' => '/oj-console/roles', 'area' => 'console', 'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html']), []);
$page->handle($route, new HttpRequest('GET', '/oj-console/roles'));
$html = $pageResponder->content;
$check(str_contains($html, '애드온 권한이 남아 있는 기본 업무 역할 1개') && str_contains($html, 'OJ 수업 관리자') && str_contains($html, '데모 운영')
    && str_contains($html, '퀴즈 운영') && str_contains($html, '사용자 5') && str_contains($html, 'user5') && str_contains($html, '한빛중'), '남은 애드온 권한·단계·담당자(이름·아이디·학교)를 보여 줘야 합니다.');
$check(str_contains($html, 'value="oj_cleanup_builtin_role_addons"') && str_contains($html, '새 역할'), '사이트 운영자에게는 정리 버튼과 새 역할 버튼이 있어야 합니다.');
$check(substr_count($html, 'href="/oj-console/roles/migrate"') === 2, 'D-014 3단계: 남은 권한 안내와 운영 역할 탭에 정리해 옮기기 입구가 있어야 합니다.');
$check(! str_contains($html, '<option value="oj_class_manager"') && str_contains($html, '<option value="ojr_role_1"'), '애드온 권한 선택지에 기본 업무 역할이 없어야 합니다.');
$check(str_contains($html, 'ojp-scope-tag--school') && str_contains($html, 'aria-current="page"'), '범위 표시와 현재 탭 표시가 있어야 합니다.');
$accounts->userId = 2;
$page->handle($route, new HttpRequest('GET', '/oj-console/roles'));
$check(! str_contains($pageResponder->content, 'value="oj_cleanup_builtin_role_addons"') && ! str_contains($pageResponder->content, 'roles/edit"')
    && str_contains($pageResponder->content, '사이트 운영자만') && ! str_contains($pageResponder->content, 'roles/migrate'), '역할 관리자에게는 정리·새 역할·애드온 저장·정리해 옮기기가 없어야 합니다.');
$page->handle($route, new HttpRequest('GET', '/oj-console/roles', ['tab' => 'builtin']));
$check(str_contains($pageResponder->content, '애드온 권한 남음') && str_contains($pageResponder->content, '잠금'), '기본 업무 역할 탭은 잠금과 남은 권한을 보여 줘야 합니다.');
$page->handle($route, new HttpRequest('GET', '/oj-console/roles', ['tab' => 'templates']));
$check(str_contains($pageResponder->content, '학교 운영 담당') && ! str_contains($pageResponder->content, 'template=teacher'), '견본 탭은 운영자에게만 시작 버튼을 보여 줘야 합니다.');

// 10. 역할 동기화 keeps held leftovers, strips unheld ones, never touches custom/admin/subscriber.
$world->roles['oj_board_manager']['caps']['oj_addon_quiz_teach'] = true;
$world->roles['oj_class_manager']['caps']['oj_manage_board'] = true; // an OJ extra the definition lacks
$sync = new SyncRolePresetsActionHandler(new PermissionInstaller($capabilities, $builtIns, new WordPressRoleSynchronizer()), $guard, $responder, $cleanup);
$customBefore = $world->capsOf('ojr_role_1');
$sync->handle($post([]));
$check($lastMessage()->tone() === MessageTone::Success && str_contains($lastMessage()->body(), '그대로 두었습니다'), '역할 동기화는 담당자가 있어 남긴 역할을 알려야 합니다.');
$check(! in_array('oj_addon_quiz_teach', $world->capsOf('oj_board_manager'), true), '역할 동기화는 담당자 없는 기본 역할의 애드온 권한을 빼야 합니다.');
$check(in_array('oj_addon_demo_teach', $world->capsOf('oj_class_manager'), true) && ! in_array('oj_manage_board', $world->capsOf('oj_class_manager'), true), '담당자가 있으면 애드온 권한은 남기고 OJ 권한만 정의에 맞춰야 합니다.');
$check($world->capsOf('ojr_role_1') === $customBefore && in_array('oj_addon_demo_learn', $world->capsOf('subscriber'), true)
    && in_array('oj_addon_demo_settings', $world->capsOf('administrator'), true), '역할 동기화는 운영 역할·학습자·관리자의 애드온 권한을 건드리지 않아야 합니다.');

// 11. The operator's 정리 button strips the rest and logs it.
$cleanupAction = new CleanupBuiltInRoleAddonsActionHandler($cleanup, $guard, $responder);
$accounts->userId = 2;
$cleanupAction->handle($post([]));
$check($lastMessage()->tone() === MessageTone::Danger && in_array('oj_addon_demo_teach', $world->capsOf('oj_class_manager'), true), '정리는 사이트 운영자만 해야 합니다.');
$accounts->userId = 1;
$rowsBefore = count($log->rows);
$cleanupAction->handle($post([]));
$check($lastMessage()->tone() === MessageTone::Success && $cleanup->leftovers() === [] && in_array('oj_manage_classes', $world->capsOf('oj_class_manager'), true), '정리하면 기본 역할에 OJ 권한만 남아야 합니다.');
$check(count($log->rows) === $rowsBefore + 1 && end($log->rows)['actor_user_id'] === 1 && str_contains(end($log->rows)['item_label'], '담당자 1명'), '정리를 운영자 이름으로 기록해야 합니다.');
$page->handle($route, new HttpRequest('GET', '/oj-console/roles'));
$check(! str_contains($pageResponder->content, '애드온 권한이 남아 있는 기본 업무 역할'), '정리가 끝나면 안내가 사라져야 합니다.');

// 12. Addon deleted: its grants leave every role and user once; others stay.
$reset();
$ledger = new D014Ledger();
$deletions = [];
$lifecycle = new AddonCapabilityLifecycle($catalog, $ledger, $world, static function (string $addon, string $label, int $removed, array $targets) use (&$deletions): void {
    $deletions[] = [$addon, $label, $removed, $targets];
});
$lifecycle->remember();
$check(array_keys($ledger->rows) === ['demo/demo.php', 'quiz/quiz.php'] && $ledger->rows['demo/demo.php']['levels'][AddonPermissionGroup::ADMIN] === ['oj_addon_demo_settings'], '등록된 애드온의 플러그인 파일과 권한을 기억해야 합니다.');
$writes = $ledger->writes;
$lifecycle->remember();
$check($ledger->writes === $writes, '바뀐 것이 없으면 다시 쓰지 않아야 합니다.');
$world->put('ojr_mixed', '섞인 역할', ['read', 'oj_access_console', 'oj_create_classes', 'oj_addon_demo_teach', 'oj_addon_quiz_teach']);
$world->roles['subscriber']['caps']['oj_addon_demo_learn'] = true;
$world->userCaps[7] = ['oj_addon_demo_learn' => true, 'oj_addon_quiz_teach' => true];
$lifecycle->onDeletedPlugin('demo/demo.php', false);
$check(in_array('oj_addon_demo_teach', $world->capsOf('ojr_mixed'), true) && $deletions === [], '삭제가 실패했으면 아무것도 하지 않아야 합니다.');
$lifecycle->onDeletedPlugin('demo/demo.php', true);
$check($world->capsOf('ojr_mixed') === ['oj_access_console', 'oj_addon_quiz_teach', 'oj_create_classes', 'read'], '지운 애드온의 권한만 운영 역할에서 빠져야 합니다.');
$check(! in_array('oj_addon_demo_learn', $world->capsOf('subscriber'), true) && ! in_array('oj_addon_demo_settings', $world->capsOf('administrator'), true)
    && in_array('oj_manage_schools', $world->capsOf('administrator'), true), '학습자·관리자에게서도 빠지고 플랫폼 권한은 남아야 합니다.');
$check($world->userCaps[7] === ['oj_addon_quiz_teach' => true], '사용자 개별 부여에서도 그 애드온 권한만 빠져야 합니다.');
$check(count($deletions) === 1 && $deletions[0][0] === 'demo' && $deletions[0][2] === 6 && in_array('섞인 역할', $deletions[0][3], true), '삭제를 한 번 기록해야 합니다.');
$check(! isset($ledger->rows['demo/demo.php']) && isset($ledger->rows['quiz/quiz.php']), '지운 애드온만 기억에서 빠져야 합니다.');
$world->roles['ojr_mixed']['caps']['oj_addon_demo_teach'] = true;
$lifecycle->onDeletedPlugin('demo/demo.php', true);
$check(count($deletions) === 1 && in_array('oj_addon_demo_teach', $world->capsOf('ojr_mixed'), true), '두 번째 삭제 알림은 아무것도 하지 않아야 합니다.');
$lifecycle->onDeletedPlugin('unknown/unknown.php', true);
$check(count($deletions) === 1, '모르는 플러그인 삭제는 무시해야 합니다.');

// 13. Addon turned off: grants survive a role save; the editor marks 꺼짐.
$reset();
$ledger = new D014Ledger();
(new AddonCapabilityLifecycle($catalog, $ledger, $world))->remember();
$quizOnly = d014AddonCatalog(['quiz']);
$offLifecycle = new AddonCapabilityLifecycle($quizOnly, $ledger, $world);
$inactive = $offLifecycle->inactiveCatalog();
$check(count($inactive->groups()) === 1 && $inactive->groups()[0]->key() === 'demo', '꺼진 애드온을 알아야 합니다.');
$offService = new CustomRoleService($world, $metadata, $builtIns, $capabilities, new AcceptedAddonPermissionCatalog($quizOnly), $world, $permissions, new D014Clock(), $config, $changes, $inactive);
$world->put('ojr_off', '꺼진 애드온 역할', ['read', 'oj_access_console', 'oj_addon_demo_teach', 'oj_addon_demo_learn', 'oj_addon_quiz_teach']);
$offService->save(1, 'ojr_off', '꺼진 애드온 역할', '', ['oj_create_classes'], [], ['quiz' => 'none']);
$check($world->capsOf('ojr_off') === ['oj_access_console', 'oj_addon_demo_learn', 'oj_addon_demo_teach', 'oj_create_classes', 'read'], '꺼진 애드온의 권한은 역할을 저장해도 남아야 합니다.');
$check(in_array('oj_addon_demo_teach', $offService->registeredAddonCapabilities(), true), '꺼진 애드온 권한은 화면 밖 권한(정리 대상)이 아니어야 합니다.');
$offService->saveAddonLevels(1, 'subscriber', [], []);
$editorResponder = new D014Responder();
$editor = new RoleEditorPageHandler($editorResponder, $offService, new D014ActionUrls(), new D014Security(), $users,
    static fn (string $feature): bool => $feature !== 'contests', static fn (int $userId): string => '한빛중');
$editRoute = new RouteMatch(RouteDefinition::fromArray(['name' => 'console.roles.edit', 'owner_module' => 'auth', 'feature_key' => 'auth', 'path' => '/oj-console/roles/edit', 'area' => 'console', 'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html']), []);
$editor->handle($editRoute, new HttpRequest('GET', '/oj-console/roles/edit', ['role' => 'ojr_off']));
$html = $editorResponder->content;
$check(preg_match('/<tr class="is-off"><th scope="row">데모 <span class="ojp-off-tag"[^>]*>꺼짐<\/span>/u', $html) === 1, '꺼진 애드온은 꺼짐으로 표시해야 합니다.');
$check(preg_match('/대회<\/span> <span class="ojp-scope-tag ojp-scope-tag--school">학교<\/span> <span class="ojp-off-tag"/u', $html) === 1, '꺼진 기능 묶음은 꺼짐으로 표시해야 합니다.');
$check(str_contains($html, '제출</span> <span class="ojp-scope-tag ojp-scope-tag--school">학교</span>')
    && str_contains($html, '사이트 설정</span> <span class="ojp-scope-tag ojp-scope-tag--site">사이트 전체</span>')
    && str_contains($html, 'ojp-risk-tag--destructive'), '권한 묶음마다 범위를(2.8.0부터 제출은 학교), 되돌릴 수 없는 권한은 따로 표시해야 합니다.');
$check(preg_match('/<strong>제출 설정 관리<\/strong><small>\s*<span class="ojp-scope-tag ojp-scope-tag--site">사이트 전체<\/span><\/small>/u', $html) === 1, '제출 설정은 사이트 전체로 따로 표시해야 합니다.');
$check(! str_contains($html, 'value="oj_manage_schools"') && str_contains($html, 'value="oj_create_classes" checked'), '편집기는 현재 권한을 보여 주고 학교 관리는 고를 수 없어야 합니다.');
$check(str_contains($html, '운영 (학교)') && str_contains($html, '역할 지우기'), '애드온 운영 단계는 학교로, 아무도 없는 역할은 지우기 버튼을 보여야 합니다.');
$fullEditorResponder = new D014Responder();
(new RoleEditorPageHandler($fullEditorResponder, $service, new D014ActionUrls(), new D014Security(), $users))
    ->handle($editRoute, new HttpRequest('GET', '/oj-console/roles/edit', ['template' => 'teacher']));
$check(str_contains($fullEditorResponder->content, '<option value="admin">관리 (운영 포함, 사이트 전체)</option>')
    && str_contains($fullEditorResponder->content, '<option value="operate" selected>운영 (학교)</option>'), '교사 견본은 애드온 운영을 미리 고르고 관리 단계는 사이트 전체로 표시해야 합니다.');
$editor->handle($editRoute, new HttpRequest('GET', '/oj-console/roles/edit', ['template' => 'school_operator']));
$check(str_contains($editorResponder->content, 'value="학교 운영 담당"') && str_contains($editorResponder->content, 'value="oj_manage_users" checked')
    && str_contains($editorResponder->content, 'name="template" value="school_operator"') && ! isset($world->roles['ojr_school_operator']), '견본 편집 화면은 미리 채우되 아무것도 만들지 않아야 합니다.');
$editor->handle($editRoute, new HttpRequest('GET', '/oj-console/roles/edit', ['role' => 'oj_class_manager']));
$check($editorResponder->status === 403, '기본 업무 역할은 편집 화면을 열 수 없어야 합니다.');

echo "D-014 운영 역할 검사 통과: {$checks}개 확인\n";
