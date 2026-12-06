<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifest;
use CodingPanda\OjPlatform\Kernel\Addon\AddonMenuContributor;
use CodingPanda\OjPlatform\Kernel\Addon\AddonPublicMenuContributions;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AccessRouter\Application\RouteHandlerRegistry;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition;
use CodingPanda\OjPlatform\Modules\AdminConsole\Application\MenuTree;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\MenuDefinition;
use CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuAccessRuleRegistry;
use CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuResolver;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\PublicUi\Application\PublicMenuSettingsService;
use CodingPanda\OjPlatform\Modules\PublicUi\Domain\PublicMenuEntry;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSnapshot;

require __DIR__ . '/public-menu-settings-migration.php';
$activityChecks = 0;
function activityMenuCheck(bool $value, string $message): void {
    global $activityChecks;
    ++$activityChecks;
    if (! $value) { throw new RuntimeException($message); }
}
function activityEntriesByKey(array $entries): array {
    $result = [];
    foreach ($entries as $entry) { $result[$entry->key()] = $entry; }
    return $result;
}
function activityCopy(PublicMenuEntry $entry, ?string $parent = null, ?string $label = null, ?bool $enabled = null, ?string $scope = null): PublicMenuEntry {
    return new PublicMenuEntry($entry->key(), $label ?? $entry->label(), $entry->level(),
        $entry->level() === 1 ? null : ($parent ?? $entry->parentKey()), $entry->routeKey(), $entry->externalUrl(),
        $scope ?? $entry->scope(), $entry->order(), $entry->mobilePosition(), $enabled ?? $entry->enabled());
}
final class ActivityMenuSettings implements SettingsManager {
    public int $writes = 0;
    private int $revision = 1;
    public function __construct(public mixed $value = null) {}
    public function read(string $key, mixed $default = null): SettingsSnapshot { return new SettingsSnapshot($this->revision, $this->value ?? $default); }
    public function save(string $key, mixed $value, int $expectedRevision): SettingsSnapshot {
        if ($this->revision !== $expectedRevision) { throw new DomainException('설정이 변경되었습니다.'); }
        ++$this->writes;
        $this->value = $value;
        return new SettingsSnapshot(++$this->revision, $value);
    }
}
final class ActivityMenuAuthorization implements Authorization {
    public array $denied = [];
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool {
        return ! isset($this->denied[$capability]) && ($userId !== 2 || $capability !== 'oj_access_console');
    }
    public function canAny(int $userId, array $capabilities): bool {
        foreach ($capabilities as $capability) { if ($this->can($userId, $capability)) { return true; } }
        return false;
    }
    public function isSuperAdmin(int $userId): bool { return $userId === 1; }
}

$activityRoutes = new DefinitionRegistry('activity-routes', RouteDefinition::class);
foreach ($routes->all() as $routeDefinition) { $activityRoutes->register($routeDefinition); }
$activityMenus = new DefinitionRegistry('activity-menus', MenuDefinition::class);
foreach (require $pluginRoot . '/config/menus.php' as $definition) { $activityMenus->register(MenuDefinition::fromArray($definition)); }
$activityContributions = new AddonPublicMenuContributions();
$activityContributor = new AddonMenuContributor($activityMenus, $activityContributions);
// D-011: each addon declares its own group and the platform shows it there,
// unchanged. There is no hidden namespace-to-group table any more.
$activityCases = [
    ['hustoj_edu_games', '에듀 게임', 'learning_support', 'learning_support'],
    ['oj_code_arena', '코드 아레나', 'learning_support', 'learning_support'],
    ['oj_concept_lab', '개념 체험', 'learning_support', 'learning_support'],
    ['oj_code_lab', '코드 실습실', 'practice', 'practice'],
    ['oj_ml_playgrounds', 'ML 실습', 'practice', 'practice'],
    ['oj_primm', 'PRIMM 활동', 'practice', 'practice'],
    ['oj_network_lab', '네트워크 실습', 'practice', 'practice'],
    ['oj_logic_lab', '논리회로 실습', 'practice', 'practice'],
    ['oj_os_lab', '운영체제 실습', 'practice', 'practice'],
    ['readcontents_library', '읽기자료', 'classes', 'classes'],
    ['oj_essay_interview', '논술 문답 평가', 'classes', 'classes'],
    ['oj_physical_computing', '피지컬 컴퓨팅', 'physical_computing', 'physical_computing'],
];
$activityConsoleHandlers = new RouteHandlerRegistry();
$activityStub = (new PublicMenuMigrationHandlers())->find('stub');
foreach ($activityCases as $index => [$namespace, $label, $oldParent, $expectedParent]) {
    $publicKey = 'addon.' . $namespace . '.activity_menu';
    $publicRoute = 'addon.' . $namespace . '.activity';
    $consoleKey = 'addon.' . $namespace . '.activity_console';
    $consoleRoute = 'addon.' . $namespace . '.manage';
    $activityContributor->contribute(new AddonManifest(namespace: $namespace, version: '1.0.0', pluginFile: __FILE__,
        requiresPlatform: '^2.0', requiresAddonApi: '^1.0', diagnosticLabel: $label, supportReference: 'test',
        capabilities: [], consolePages: [], publicPages: [], consoleMenus: [new AddonConsoleMenuDefinitionV1($consoleKey,
            $label, $oldParent, $consoleRoute, $namespace . '_manage', $index + 10)],
        publicMenus: [new AddonPublicMenuDefinitionV1($publicKey, $label, $oldParent, $publicRoute,
            $namespace . '_learn', $index + 10, 'learner', true, true)], assetBundles: [], aiTasks: []));
    $activityRoutes->register(RouteDefinition::fromArray(['name' => $publicRoute, 'owner_module' => 'public_ui',
        'feature_key' => 'public_ui', 'path' => '/' . str_replace('.', '/', $publicRoute), 'area' => 'public',
        'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html']));
    $activityConsoleHandlers->register($consoleRoute, $activityStub);
    activityMenuCheck($activityMenus->find($consoleKey)->parent() === $expectedParent, $namespace . ' 콘솔 위치를 분류합니다.');
    $registered = activityEntriesByKey($activityContributions->all())[$publicKey];
    activityMenuCheck($registered->parentKey() === $expectedParent, $namespace . ' 공개 메뉴 위치를 분류합니다.');
}
$activityAuthorization = new ActivityMenuAuthorization();
$activityFactory = static fn (ActivityMenuSettings $settings, ?AddonPublicMenuContributions $contributions = null): PublicMenuSettingsService =>
    new PublicMenuSettingsService($settings, $activityRoutes, new PublicMenuMigrationHandlers(), new PublicMenuMigrationUrls(),
        new PublicMenuMigrationFeatures(), $activityAuthorization, $contributions ?? $activityContributions);
$activityStorage = new ActivityMenuSettings();
$activityService = $activityFactory($activityStorage);
$activityDefaults = activityEntriesByKey($activityService->entries());
activityMenuCheck($activityDefaults['learning_support']->label() === '에듀플레이', '호환 키를 유지하고 에듀플레이로 표시합니다.');
activityMenuCheck($activityDefaults['practice']->label() === '실습', '실습을 독립적인 1차 메뉴로 제공합니다.');
$activityLearner = new UserIdentity(2, 'learner', 'learner@example.test', '학습자', ['oj_learner']);
$activityPublic = activityEntriesByKey($activityService->resolve($activityLearner));
activityMenuCheck(count($activityPublic['learning_support']->children()) === 3, '에듀플레이에 게임과 개념 체험을 모읍니다.');
activityMenuCheck(count($activityPublic['practice']->children()) === 6, '실습 여섯 도구를 별도로 모읍니다.');
activityMenuCheck(isset($activityPublic['physical_computing']), '별도 피지컬 컴퓨팅을 유지합니다.');
$emptyPublic = activityEntriesByKey($activityFactory(new ActivityMenuSettings(), new AddonPublicMenuContributions())->resolve($activityLearner));
activityMenuCheck(! isset($emptyPublic['practice']) && ! isset($emptyPublic['learning_support']), '설치된 도구가 없으면 빈 묶음을 숨깁니다.');
$activityAuthorization->denied['oj_addon_oj_code_lab_learn'] = true;
$restrictedPublic = activityEntriesByKey($activityService->resolve($activityLearner));
activityMenuCheck(! isset(activityEntriesByKey($restrictedPublic['practice']->children())['addon.oj_code_lab.activity_menu']), '이동 이후에도 개별 권한을 검사합니다.');
unset($activityAuthorization->denied['oj_addon_oj_code_lab_learn']);

$legacyEntries = [];
foreach ($activityService->defaults() as $entry) {
    if ($entry->key() === 'practice') { continue; }
    if ($entry->key() === 'learning_support') { $entry = activityCopy($entry, label: '학습 활동'); }
    if ($activityContributions->legacyParent($entry->key()) !== null) { $entry = activityCopy($entry, parent: 'learning_support'); }
    $legacyEntries[] = $entry;
}
$legacyValue = ['items' => array_map(fn ($entry) => $entry->toArray(), $legacyEntries)];
$legacyStorage = new ActivityMenuSettings($legacyValue);
$legacyService = $activityFactory($legacyStorage);
$migrated = activityEntriesByKey($legacyService->entries());
activityMenuCheck($migrated['addon.oj_code_lab.activity_menu']->parentKey() === 'practice', '저장된 실습 메뉴도 새 묶음으로 옮깁니다.');
activityMenuCheck($migrated['addon.readcontents_library.activity_menu']->parentKey() === 'classes', '읽기자료를 수업으로 옮깁니다.');
activityMenuCheck($migrated['addon.oj_essay_interview.activity_menu']->parentKey() === 'classes', '저장된 논술 문답 평가도 수업으로 옮깁니다(D-011).');
activityMenuCheck($legacyStorage->writes === 0, '배치를 읽는 동안 설정을 쓰지 않습니다.');
$customizedLegacy = array_map(static fn ($entry) => $entry->key() === 'addon.oj_code_lab.activity_menu'
    ? new PublicMenuEntry($entry->key(), '우리 반 코드 실습', 2, 'learning_support', $entry->routeKey(), null, 'staff', 91, 'more', false)
    : $entry, $legacyEntries);
$customized = activityEntriesByKey($activityFactory(new ActivityMenuSettings(['items' => array_map(fn ($entry) => $entry->toArray(), $customizedLegacy)]))->entries());
$customizedCodeLab = $customized['addon.oj_code_lab.activity_menu'];
activityMenuCheck($customizedCodeLab->parentKey() === 'practice' && $customizedCodeLab->label() === '우리 반 코드 실습', '사용자 지정 이름을 유지하고 부모만 옮깁니다.');
activityMenuCheck(! $customizedCodeLab->enabled() && $customizedCodeLab->scope() === 'staff'
    && $customizedCodeLab->order() === 91 && $customizedCodeLab->mobilePosition() === 'more', '기존 숨김·대상·순서·모바일 위치를 보존합니다.');
$otherParentLegacy = array_map(static fn ($entry) => $entry->key() === 'addon.oj_code_lab.activity_menu'
    ? activityCopy($entry, parent: 'classes') : $entry, $legacyEntries);
$otherParent = activityEntriesByKey($activityFactory(new ActivityMenuSettings([
    'items' => array_map(static fn ($entry) => $entry->toArray(), $otherParentLegacy),
]))->entries());
activityMenuCheck($otherParent['addon.oj_code_lab.activity_menu']->parentKey() === 'classes', '관리자가 다른 묶음에 둔 항목은 자동 이동하지 않습니다.');
$customizedRootLegacy = array_map(fn ($entry) => $entry->key() === 'learning_support'
    ? activityCopy($entry, label: '우리 학교 활동') : $entry, $legacyEntries);
activityMenuCheck(activityEntriesByKey($activityFactory(new ActivityMenuSettings(['items' => array_map(fn ($entry) => $entry->toArray(), $customizedRootLegacy)]))->entries())['learning_support']->label() === '우리 학교 활동', '사용자 지정 상위 이름을 덮어쓰지 않습니다.');
$manual = [];
foreach ($migrated as $entry) {
    if ($entry->key() === 'addon.oj_code_lab.activity_menu') { $entry = activityCopy($entry, parent: 'learning_support'); }
    if ($entry->key() === 'learning_support') { $entry = activityCopy($entry, label: '학습 활동'); }
    $manual[] = $entry;
}
$saved = $legacyService->save($manual, 1);
activityMenuCheck($saved->value()['activity_menu_version'] === 2, '새 배치 저장 여부를 기록합니다.');
$reopened = activityEntriesByKey($legacyService->entries());
activityMenuCheck($reopened['addon.oj_code_lab.activity_menu']->parentKey() === 'learning_support'
    && $reopened['learning_support']->label() === '학습 활동', '이후 수동 변경은 재이관하지 않습니다.');
foreach ([['all', false], ['staff', true]] as [$scope, $enabled]) {
    $restrictedLegacy = array_map(fn ($entry) => $entry->key() === 'learning_support'
        ? activityCopy($entry, enabled: $enabled, scope: $scope) : $entry, $legacyEntries);
    $restricted = activityEntriesByKey($activityFactory(new ActivityMenuSettings(['items' => array_map(fn ($entry) => $entry->toArray(), $restrictedLegacy)]))->entries());
    activityMenuCheck($restricted['practice']->enabled() === $enabled && $restricted['practice']->scope() === $scope, '기존 상위 메뉴의 숨김·대상을 상속합니다.');
    activityMenuCheck($restricted['addon.readcontents_library.activity_menu']->parentKey() === 'learning_support', '제한된 읽기자료의 표시 범위를 자동 확대하지 않습니다.');
}
$activityConsoleResolver = new ConsoleMenuResolver(new MenuTree($activityMenus), $activityConsoleHandlers,
    new PublicMenuMigrationUrls(), new PublicMenuMigrationFeatures(), $activityAuthorization, new ConsoleMenuAccessRuleRegistry());
$activityConsole = activityEntriesByKey($activityConsoleResolver->resolve(1));
activityMenuCheck(count($activityConsole['learning_support']->children()) === 3 && count($activityConsole['practice']->children()) === 6, '콘솔도 같은 기준으로 구분합니다.');
activityMenuCheck(! isset(activityEntriesByKey($activityConsoleResolver->resolve(2))['practice']), '학습자에게 관리 실습 메뉴를 노출하지 않습니다.');
echo 'Activity menu grouping: ' . $activityChecks . ' checks passed.' . PHP_EOL;

if (in_array('--render-activity-public', $argv, true) || in_array('--render-activity-console', $argv, true)) {
    $publicMenuForRender = array_values($activityPublic);
    $consoleMenuForRender = array_values($activityConsole);
    require __DIR__ . '/web.php';
    if (in_array('--render-activity-console', $argv, true)) {
        $activityShell = new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell(
            (new ReflectionProperty($shell, 'documents'))->getValue($shell),
            (new ReflectionProperty($shell, 'accountLinks'))->getValue($shell),
            (new ReflectionProperty($shell, 'branding'))->getValue($shell)
        );
        echo $activityShell->render('실습', '<h1>실습</h1>', 'addon.oj_code_lab.activity_console', new UserIdentity(1, 'admin', '', '관리자'), $consoleMenuForRender);
    } else {
        echo $shell->authenticated('실습', '<h1>실습</h1>', $activityLearner, $publicMenuForRender, false, '/addon/oj_code_lab/activity');
    }
}
