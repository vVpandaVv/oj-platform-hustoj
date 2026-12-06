<?php
declare(strict_types=1);

// Actual addon Page -> WorkbenchBar -> ConsoleShell. Only account/navigation/URL providers are fixtures.
$project = dirname(__DIR__, 3);
$core = $project . '/oj-integration-rebuild/oj-platform';
$before = getenv('OJEI_HEADER_BEFORE') ?: '';
require_once $core . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
if ($before !== '') {
    require $before . '/oj-integration-rebuild/oj-platform/src/Ui/View/WorkbenchBar.php';
}
if (!function_exists('rest_url')) { function rest_url(string $path): string { return '/api/'; } }
if (!function_exists('wp_create_nonce')) { function wp_create_nonce(string $action): string { return 'isolated-console-shell'; } }
if (!function_exists('get_current_user_id')) { function get_current_user_id(): int { return 1; } }
if (!function_exists('esc_attr')) { function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } }
if (!function_exists('wp_json_encode')) { function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); } }
require_once $project . '/oj-essay-interview/src/Rest.php';
require_once $project . '/oj-essay-interview/src/Core/Plugin.php';
require_once $project . '/oj-essay-interview/src/Participation.php';
require_once ($before !== '' ? $before : $project) . '/oj-essay-interview/src/Page.php';

$assets = new class implements \CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator {
    public function stylesheetUrl(): string { return '/resources/ui/css/oj-ui-system.css'; }
    public function scriptUrl(): string { return '/resources/ui/js/oj-ui.js'; }
    public function mathJaxLoaderUrl(): string { return '/resources/ui/js/mathjax-loader.js'; }
    public function iconSpriteUrl(): string { return '/resources/ui/icons/lucide.svg'; }
    public function faviconUrl(): string { return '/resources/ui/icons/favicon.svg'; }
};
$links = new class implements \CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider {
    public function logoutUrl(string $redirectPath = '/login'): string { return '/logout'; }
    public function logoutFields(): string { return '<input type="hidden" name="_nonce" value="fixture">'; }
};
$branding = new class implements \CodingPanda\OjPlatform\Modules\Settings\Contract\SiteBrandingProvider {
    public function serviceName(): string { return 'OJ Platform'; }
    public function shortDescription(): string { return ''; }
    public function supportLine(): string { return ''; }
};
$request = new \CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1('addon.oj_essay_interview.teacher', 1, [], [], 'ko-KR', 'teacher-header-console');
$body = (new \OJ\EssayInterview\Page(true))->handle($request)->body();
$body = '<span hidden data-ojp-teacher-surface></span>' . $body;
$body = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($body, '', \CodingPanda\OjPlatform\Ui\View\AssessmentShell::button(1)) ?? throw new RuntimeException('Actual workbar was not composed.');
$body = '<link rel="stylesheet" href="/assets/app.css">' . $body;
foreach (['workflow', 'teacher', 'app'] as $script) { $body .= '<script defer src="/assets/' . $script . '.js"></script>'; }
$menu = [
    new \CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuItem('dashboard', '대시보드', '/oj-console'),
    new \CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuItem('addon.oj_essay_interview', '논술 문답 평가', '/teacher', [
        new \CodingPanda\OjPlatform\Modules\AdminConsole\Navigation\ConsoleMenuItem('addon.oj_essay_interview.teacher', '평가 목록', '/teacher'),
    ]),
];
$console = new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell(new \CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer($assets), $links, $branding);
echo $console->render('논술 문답 평가', $body, 'addon.oj_essay_interview.teacher', new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity(1, 'teacher', 'teacher@example.test', '교사'), $menu);
