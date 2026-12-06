<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog;
use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonPermissionCatalog;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCatalogEntry;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifest;
use CodingPanda\OjPlatform\Kernel\Addon\AddonPermissionBaseline;
use CodingPanda\OjPlatform\Kernel\Addon\AddonPermissionBaselineStore;
use CodingPanda\OjPlatform\Kernel\Module\ModuleId;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Permission\Application\PermissionService;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityChecker;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityDefinition;
use CodingPanda\OjPlatform\Modules\Permission\Domain\CapabilityScope;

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

// 1. Super admins do not bypass addon capabilities (D-012), but still bypass core ones.
$registry = new DefinitionRegistry('capabilities', CapabilityDefinition::class);
$registry->register(new CapabilityDefinition('oj_manage_problems', new ModuleId('problems'), 'problems', CapabilityScope::Global, '문제 관리', '문제를 관리합니다.'));
$registry->register(new CapabilityDefinition('oj_addon_demo_teach', new ModuleId('addon_bridge'), 'addon_contribution', CapabilityScope::Global, '데모 운영', '데모 애드온이 선언한 권한'));
$checker = new class implements CapabilityChecker {
    public array $granted = [];
    public function userCan(int $userId, string $capability): bool { return isset($this->granted[$userId][$capability]); }
    public function isSuperAdmin(int $userId): bool { return $userId === 1; }
};
$permissions = new PermissionService($registry, $checker);
$check($permissions->can(1, 'oj_manage_problems'), '최고 관리자는 플랫폼 기본 권한을 계속 통과해야 합니다.');
$check(! $permissions->can(1, 'oj_addon_demo_teach'), '최고 관리자도 애드온 권한은 권한 화면에서 받아야 합니다.');
// D-013: an appointment may imply core capabilities, never addon capabilities.
$permissions->addImplication(new class implements \CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityImplication {
    public function implies(int $userId, string $capability): bool { return $userId === 7; }
});
$check($permissions->can(7, 'oj_manage_problems'), '임명으로 생긴 플랫폼 기본 권한은 통과해야 합니다.');
$check(! $permissions->can(7, 'oj_addon_demo_teach'), '임명으로 애드온 권한이 생기면 안 됩니다.');
$check(! $permissions->can(8, 'oj_manage_problems'), '임명이 없으면 권한도 없습니다.');
$checker->granted[1]['oj_addon_demo_teach'] = true;
$check($permissions->can(1, 'oj_addon_demo_teach'), '권한 화면에서 받은 애드온 권한은 통과해야 합니다.');

// 2. Every declared capability belongs to exactly one level.
$manifest = static fn (string $ns, array $caps): AddonManifest => new AddonManifest(
    $ns, '1.0.0', __FILE__, '^2.0', '^1.0', $ns === 'demo' ? '데모' : '가나다', 'example.test/support',
    $caps, [], [], [], [], [], []
);
$catalog = new AcceptedAddonCatalog();
$catalog->commitAndFreeze([
    new AddonCatalogEntry('demo', $manifest('demo', [
        new AddonCapabilityDefinitionV1('demo_learn', '데모 참여', 'learner'),
        new AddonCapabilityDefinitionV1('demo_teach', '데모 운영', 'educator'),
        new AddonCapabilityDefinitionV1('demo_report', '데모 보고서', 'educator'),
        new AddonCapabilityDefinitionV1('demo_settings', '데모 설정', 'operator'),
    ]), 'accepted', ''),
    new AddonCatalogEntry('later', $manifest('later', [
        new AddonCapabilityDefinitionV1('later_learn', '나중 참여', 'learner'),
    ]), 'accepted', ''),
]);
$groups = (new AcceptedAddonPermissionCatalog($catalog))->groups();
$check(count($groups) === 2 && $groups[0]->label() === '가나다', '애드온을 이름 순으로 묶어야 합니다.');
$demo = $groups[1];
$check($demo->capabilities(AddonPermissionGroup::PARTICIPATE) === ['oj_addon_demo_learn'], '학습자 권한은 참여 단계입니다.');
$check($demo->capabilities(AddonPermissionGroup::OPERATE) === ['oj_addon_demo_teach', 'oj_addon_demo_report'], '교사 권한은 모두 운영 단계입니다.');
$check($demo->teacherCapabilities(AddonPermissionGroup::ADMIN) === ['oj_addon_demo_teach', 'oj_addon_demo_report', 'oj_addon_demo_settings'], '관리는 운영을 포함합니다.');
$check($demo->teacherCapabilities('none') === [] && $demo->teacherCapabilities('bogus') === [], '알 수 없는 선택은 아무것도 주지 않습니다.');
$check(count($demo->allCapabilities()) === 4, '선언한 권한은 모두 어느 단계에 속해야 합니다.');

// 3. One-time conversion: only an upgrade, only previously installed addons, only once.
$gateway = new class implements AddonCapabilityAssignmentGateway {
    public array $roles = [];
    public function rolesGrantedTo(string $capabilityKey): array { return array_keys(array_filter($this->roles, static fn ($caps) => isset($caps[$capabilityKey]))); }
    public function grantToRole(string $roleKey, string $capabilityKey): void { $this->roles[$roleKey][$capabilityKey] = true; }
    public function revokeFromRole(string $roleKey, string $capabilityKey): void { unset($this->roles[$roleKey][$capabilityKey]); }
    public function grantsOutsideScreen(array $listedRoles, array $registeredCapabilities): array { return []; }
    public function removeGrant(string $kind, string $target, string $capabilityKey): void {}
};
$store = static fn (array $previous, bool $done = false): AddonPermissionBaselineStore => new class ($previous, $done) implements AddonPermissionBaselineStore {
    public int $writes = 0;
    public function __construct(private array $previous, private bool $done) {}
    public function isDone(): bool { return $this->done; }
    public function markDone(): void { $this->done = true; ++$this->writes; }
    public function previouslyInstalledNamespaces(): array { return $this->previous; }
};
$permissionCatalog = new AcceptedAddonPermissionCatalog($catalog);

$fresh = $store([]);
(new AddonPermissionBaseline($permissionCatalog, $gateway, $fresh))->apply();
$check($gateway->roles === [] && $fresh->isDone(), '새로 설치한 사이트는 아무 권한도 주지 않고 전환을 끝냅니다.');

$empty = new AcceptedAddonCatalog();
$empty->commitAndFreeze([]);
$noAddons = $store([]);
(new AddonPermissionBaseline(new AcceptedAddonPermissionCatalog($empty), $gateway, $noAddons))->apply();
$check($noAddons->writes === 0, '애드온이 없는 부팅은 아무것도 쓰지 않습니다.');

$upgrade = $store(['demo']);
(new AddonPermissionBaseline($permissionCatalog, $gateway, $upgrade))->apply();
$check(array_keys($gateway->roles['administrator'] ?? []) === ['oj_addon_demo_learn', 'oj_addon_demo_teach', 'oj_addon_demo_report', 'oj_addon_demo_settings'],
    '업그레이드 때 관리자 역할이 기존 애드온의 모든 단계를 받아야 합니다.');
$check(! isset($gateway->roles['administrator']['oj_addon_later_learn']), '이번에 새로 설치한 애드온은 아무 권한도 받지 않습니다.');
$check(! isset($gateway->roles['subscriber']), '관리자 외 역할은 바뀌지 않습니다.');
$gateway->roles = [];
(new AddonPermissionBaseline($permissionCatalog, $gateway, $upgrade))->apply();
$check($gateway->roles === [] && $upgrade->writes === 1, '전환은 한 번만 실행됩니다.');

// 4. The screen: one role at a time, 참여 checkbox and a teacher level per addon.
// D-014: only administrator, subscriber and custom roles are offered.
require_once $pluginRoot . '/tests/Support/d014-role-fixtures.php';
$world = new D014RoleWorld();
$world->put('administrator', '관리자', ['read']);
$world->put('subscriber', '구독자', ['read', 'oj_addon_later_learn']);
$world->put('ojr_teacher', '교사', ['read', 'oj_access_console', 'oj_addon_demo_teach', 'oj_addon_demo_report']);
$roleRegistry = new DefinitionRegistry('roles', \CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition::class);
$roleRegistry->register(new \CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition('oj_group_manager', 'OJ 그룹 관리자', ['oj_access_console']));
$world->put('oj_group_manager', 'OJ 그룹 관리자', ['read', 'oj_access_console']);
$operators = new D014Permissions([1 => ['oj_manage_schools']]);
$service = new \CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService(
    $world, new D014Metadata(), $roleRegistry, $registry, $permissionCatalog, $world, $operators, new D014Clock(), require $pluginRoot . '/config/role-templates.php'
);
$responder = new D014Responder();
$page = new \CodingPanda\OjPlatform\Modules\Auth\Presentation\Console\RoleListPageHandler(
    $responder, $service, new \CodingPanda\OjPlatform\Modules\Auth\Application\BuiltInRoleAddonCleanup($world, $roleRegistry, new D014Metadata()),
    $roleRegistry, $world, $world, new D014ActionUrls(), new D014Security(), new D014Accounts(1), $operators, new D014Users($world)
);
$route = new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch(\CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition::fromArray(['name' => 'console.roles.index', 'owner_module' => 'auth', 'feature_key' => 'auth', 'path' => '/oj-console/roles', 'area' => 'console', 'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html']), []);
$page->handle($route, new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET', '/oj-console/roles', ['role' => 'ojr_teacher']));
$html = $responder->content;
$check(str_contains($html, '<option value="ojr_teacher" selected>'), '고른 역할을 보여 줘야 합니다.');
$check(! str_contains($html, '<option value="oj_group_manager"'), '기본 업무 역할은 애드온 권한 선택지에 없어야 합니다.');
$check(str_contains($html, 'name="teacher[demo]"') && str_contains($html, '<option value="operate" selected>운영</option>'), '운영 권한을 모두 가진 역할은 운영으로 보여야 합니다.');
$check(str_contains($html, '<option value="admin">관리 (운영 포함)</option>'), '관리 단계를 고를 수 있어야 합니다.');
$check(! str_contains($html, 'name="teacher[later]"'), '교사 권한이 없는 애드온은 교사 단계를 고르지 않습니다.');
$check(! str_contains($html, '일부만 부여됨'), '단계와 맞는 부여는 일부 표시가 없어야 합니다.');
$world->roles['ojr_teacher']['caps'] = ['read' => true, 'oj_addon_demo_teach' => true];
$page->handle($route, new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET', '/oj-console/roles', ['role' => 'ojr_teacher']));
$check(str_contains($responder->content, '일부만 부여됨'), '단계에 맞지 않는 부여는 일부만 부여됨으로 보여야 합니다.');
$page->handle($route, new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest('GET', '/oj-console/roles', ['role' => 'subscriber']));
$check(! str_contains($responder->content, 'name="teacher[') && str_contains($responder->content, 'name="participate[later]" value="1" checked'),
    '콘솔을 쓰지 않는 학습자 역할은 참여만 고릅니다.');

echo "D-012 애드온 권한 단계 검사 통과: {$checks}개 확인\n";
