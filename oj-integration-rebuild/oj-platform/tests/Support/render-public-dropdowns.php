<?php

declare(strict_types=1);

// Real production menu resolver/settings/contributor/shell; isolated permission,
// handler and addon registrations. No WordPress bootstrap or production writes.
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifest;
use CodingPanda\OjPlatform\Kernel\Addon\AddonMenuContributor;
use CodingPanda\OjPlatform\Kernel\Addon\AddonPublicMenuContributions;
use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AccessRouter\Application\RouteHandlerRegistry;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteUrlProvider;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\MenuDefinition;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RegistrationPolicyProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Modules\PublicUi\Application\PublicMenuSettingsService;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider;
use CodingPanda\OjPlatform\Modules\PublicUi\Domain\PublicMenuEntry;
use CodingPanda\OjPlatform\Modules\PublicUi\Navigation\PublicMenuItem;
use CodingPanda\OjPlatform\Modules\PublicUi\Navigation\PublicMenuResolver;
use CodingPanda\OjPlatform\Modules\PublicUi\Shell\PublicShell;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSnapshot;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SiteBrandingProvider;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SiteFooterProvider;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;

$base = getenv('OJ_PUBLIC_DROPDOWNS_ROOT') ?: dirname(__DIR__, 2);
require_once $base . '/src/Kernel/Autoloader.php';
Autoloader::register($base);
$routes = new DefinitionRegistry('public-dropdown-routes', RouteDefinition::class);
$handlers = new RouteHandlerRegistry();
$handler = new class implements RouteHandler {
    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        throw new RuntimeException('Menu fixture never dispatches a destination.');
    }
};
$coreRouteRows = (static fn (string $file): array => require $file)($base . '/config/routes.php');
foreach ($coreRouteRows as $row) {
    $definition = RouteDefinition::fromArray($row);
    $routes->register($definition);
    $handlers->register($definition->key(), $handler);
}
$contributions = new AddonPublicMenuContributions();
$contributor = new AddonMenuContributor(new DefinitionRegistry('public-dropdown-console-menus', MenuDefinition::class), $contributions);
// Dynamic children are deliberately registered through the official manifest
// contributor, not hard-coded as PublicMenuItem objects in the rendered HTML.
$addons = [
    ['dropdown_edu', '에듀 게임', 'learning_support', 'all'],
    ['dropdown_arena', '코드 아레나', 'learning_support', 'all'],
    ['dropdown_concept', '개념 체험', 'learning_support', 'all'],
    ['dropdown_code', '코드 실습실', 'practice', 'all'],
    ['dropdown_ml', 'ML 실습', 'practice', 'all'],
    ['dropdown_primm', 'PRIMM 활동', 'practice', 'all'],
    ['dropdown_network', '네트워크 실습', 'practice', 'all'],
    ['dropdown_logic', '논리회로 실습', 'practice', 'all'],
    ['dropdown_os', '운영체제 실습', 'practice', 'all'],
    ['dropdown_reading', '읽기자료', 'classes', 'all'],
    ['dropdown_teacher', '교사용 동적 메뉴', 'classes', 'staff'],
    ['dropdown_learner', '학습자 전용 메뉴', 'classes', 'learner'],
    ['dropdown_denied', '허가하지 않은 메뉴', 'practice', 'all'],
    ['dropdown_physical', '피지컬 컴퓨팅', 'physical_computing', 'all'],
];
foreach ($addons as $index => [$namespace, $label, $parent, $scope]) {
    $route = 'addon.' . $namespace . '.index';
    $routes->register(RouteDefinition::fromArray([
        'name' => $route, 'owner_module' => 'public_ui', 'feature_key' => 'public_ui',
        'path' => '/fixture-addons/' . $namespace, 'area' => 'public',
        'methods' => ['GET'], 'authentication' => 'authenticated', 'response_type' => 'html',
    ]));
    $handlers->register($route, $handler);
    $contributor->contribute(new AddonManifest(
        namespace: $namespace, version: '1.0.0', pluginFile: __FILE__,
        requiresPlatform: '^2.17', requiresAddonApi: '^1.16', diagnosticLabel: $label,
        supportReference: 'Isolated public dropdown fixture', capabilities: [],
        consolePages: [], publicPages: [], consoleMenus: [],
        publicMenus: [new AddonPublicMenuDefinitionV1(
            'addon.' . $namespace . '.menu', $label, $parent, $route,
            $namespace . '_view', $index + 40, 'learner', true, true
        )], assetBundles: [], aiTasks: []
    ));
}
$routes->freeze();
$urls = new class($routes) implements RouteUrlProvider {
    public function __construct(private readonly DefinitionRegistry $routes) {}
    public function path(string $routeName, array $parameters = []): string
    {
        $path = $this->routes->find($routeName)->path();
        foreach ($parameters as $key => $value) {
            $path = str_replace('{' . $key . '}', rawurlencode((string) $value), $path);
        }
        return $path;
    }
};
$storage = new class implements SettingsManager {
    public mixed $value = null;
    public function read(string $key, mixed $default = null): SettingsSnapshot { return new SettingsSnapshot(1, $this->value ?? $default); }
    public function save(string $key, mixed $value, int $expectedRevision): SettingsSnapshot { throw new RuntimeException('Read-only fixture.'); }
};
$authorization = new class implements Authorization {
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool
    {
        return $capability !== 'oj_addon_dropdown_denied_view'
            // The teacher fixture has no explicit grant for this learner-only tool.
            && ! ($userId === 10 && $capability === 'oj_addon_dropdown_learner_view')
            && ($capability !== 'oj_access_console' || $userId === 10);
    }
    public function canAny(int $userId, array $capabilities): bool
    {
        foreach ($capabilities as $capability) { if ($this->can($userId, $capability)) { return true; } }
        return false;
    }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$features = new class implements FeatureFlags { public function isEnabled(string $featureKey): bool { return true; } };
$settings = new PublicMenuSettingsService($storage, $routes, $handlers, $urls, $features, $authorization, $contributions);
$entries = $settings->defaults();
$scopes = [];
foreach ($addons as [$namespace, $label, $parent, $scope]) { $scopes['addon.' . $namespace . '.menu'] = $scope; }
// The API contributes learner defaults; an operator can change the saved menu
// audience to all/staff. Exercise that real settings path for teacher/student.
$entries = array_map(static fn (PublicMenuEntry $entry): PublicMenuEntry => new PublicMenuEntry(
    $entry->key(), $entry->label(), $entry->level(), $entry->parentKey(), $entry->routeKey(),
    $entry->externalUrl(), $scopes[$entry->key()] ?? $entry->scope(), $entry->order(),
    $entry->mobilePosition(), $entry->enabled()
), $entries);
// A supported operator customization makes the default leaf 제출 a dropdown.
$entries[] = new PublicMenuEntry('submissions.create', '새 제출', 2, 'submissions', 'submissions.form', null, 'all', 10, 'primary', true);
$storage->value = ['activity_menu_version' => 2, 'items' => array_map(static fn (PublicMenuEntry $entry): array => $entry->toArray(), $entries)];
$resolver = new PublicMenuResolver($settings);
$assets = new class implements UiAssetLocator {
    public function stylesheetUrl(): string { return '/resources/ui/css/oj-ui-system.css'; }
    public function scriptUrl(): string { return '/resources/ui/js/oj-ui.js'; }
    public function mathJaxLoaderUrl(): string { return 'data:text/javascript,'; }
    public function iconSpriteUrl(): string { return '/resources/ui/icons/lucide.svg'; }
    public function faviconUrl(): string { return '/resources/ui/icons/favicon.svg'; }
};
$links = new class implements AccountLinkProvider {
    public function logoutUrl(string $redirectPath = '/login'): string { return '/logout'; }
    public function logoutFields(): string { return '<input type="hidden" name="nonce" value="fixture-only">'; }
};
$branding = new class implements SiteBrandingProvider {
    public function serviceName(): string { return 'OJ Platform'; }
    public function shortDescription(): string { return ''; }
    public function supportLine(): string { return ''; }
};
$registration = new class implements RegistrationPolicyProvider { public function current(): RegistrationPolicy { return RegistrationPolicy::defaults(); } };
$footer = new class implements SiteFooterProvider {
    public function copyrightNotice(): string { return ''; }
    public function administratorEmail(): string { return ''; }
    public function footerLinks(): array { return []; }
};
$shell = new PublicShell(new HtmlDocumentRenderer($assets), $links, $registration, $branding, $footer);
$fixtures = [];
foreach (['teacher' => new UserIdentity(10, 'teacher', '', '교사', ['oj_teacher']), 'student' => new UserIdentity(20, 'learner', '', '학습자', ['oj_learner'])] as $role => $identity) {
    $menu = $resolver->resolve($identity);
    $serialize = static fn (PublicMenuItem $item): array => [
        'key' => $item->key(), 'label' => $item->label(), 'href' => $item->url(),
        'children' => array_map(static fn (PublicMenuItem $child): array => [
            'key' => $child->key(), 'label' => $child->label(), 'href' => $child->url(),
        ], $item->children()),
    ];
    $fixtures[$role] = [
        'menu' => array_map($serialize, $menu),
        'html' => $shell->authenticated('사용자 메뉴 회귀', '<h1>사용자 메뉴 회귀</h1><button class="ojp-button ojp-button--secondary" id="outside-menu">본문 작업</button>', $identity, $menu, $role === 'teacher', '/classes'),
    ];
}
echo 'OJ_PUBLIC_DROPDOWNS:' . json_encode($fixtures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
