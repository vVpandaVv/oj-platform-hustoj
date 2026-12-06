<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AI\Application\LearningAssistanceSettingsService;
use CodingPanda\OjPlatform\Modules\AI\Presentation\LearningAssistanceWidget;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionUrlProvider, ActionSecurity, HttpRequest};
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SettingsManager, SettingsSnapshot, SiteBrandingProvider, SiteFooterProvider};
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\{AccountLinkProvider, LearningAssistanceWidgetProvider};
use CodingPanda\OjPlatform\Modules\PublicUi\Shell\PublicShell;
use CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{RegistrationPolicyProvider, UserIdentity};
use CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;

$root = dirname(__DIR__, 2);
require_once $root . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$checks = 0;
function surfaceCheck(bool $condition, string $message): void {
    global $checks; ++$checks;
    if (! $condition) { throw new RuntimeException($message); }
}
$settings = new class implements SettingsManager {
    public array $value = ['chat_enabled' => true];
    public function read(string $key, mixed $default = null): SettingsSnapshot { return new SettingsSnapshot(1, $this->value); }
    public function save(string $key, mixed $value, int $expectedRevision): SettingsSnapshot { throw new RuntimeException('Read-only fixture.'); }
};
$urls = new class implements ActionUrlProvider {
    public function actionUrl(): string { return '/post'; }
    public function ajaxUrl(): string { return '/ajax'; }
};
$security = new class implements ActionSecurity {
    public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '">'; }
    public function verify(string $actionKey, HttpRequest $request): bool { return true; }
};
$assets = new class implements UiAssetLocator {
    public function stylesheetUrl(): string { return '/style.css'; }
    public function scriptUrl(): string { return '/app.js'; }
    public function mathJaxLoaderUrl(): string { return '/math.js'; }
    public function iconSpriteUrl(): string { return '/icons.svg'; }
    public function faviconUrl(): string { return '/favicon.svg'; }
};
$documents = new HtmlDocumentRenderer($assets);
$widget = new LearningAssistanceWidget(new LearningAssistanceSettingsService($settings), $urls, $security, $documents);
foreach (['/', '/problems', '/classes', '/classes/7', '/groups/3', '/boards/1', '/profile', '/addons/readcontents/3', '/oj-console', '/contests/4/problems/1'] as $path) {
    $html = $widget->render($path);
    surfaceCheck(substr_count($html, 'data-chat-open') === 1, 'Chat launcher on ' . $path);
    surfaceCheck(str_contains($html, '#message-square') && str_contains($html, 'aria-label="AI 챗봇 열기"'), 'Accessible chat icon on ' . $path);
}
foreach (['/oj-console/submissions/999', '/contests/4/problems/1101'] as $path) {
    $html = $widget->render($path);
    surfaceCheck(str_contains($html, 'data-general-only="1"') && str_contains($html, 'data-submission-id="0"') && str_contains($html, 'data-problem-id="0"'), 'Restricted surfaces do not infer problem or submission IDs.');
}
surfaceCheck(str_contains($widget->render('/problems/1101'), 'data-problem-id="1101"'), 'Problem page connects its own context.');
surfaceCheck(str_contains($widget->render('/submissions/503'), 'data-submission-id="503"'), 'Submission page requests server authorization.');
surfaceCheck(str_contains($widget->render('/addons/tool/submissions/999'), 'data-submission-id="0"'), 'Addon resource IDs are not mistaken for judge submission IDs.');
foreach (['/oj-addons/oj-physical-computing', '/addons/tool', '/problems', '/boards/1', '/'] as $path) {
    surfaceCheck(str_contains($widget->render($path), 'data-general-only="1"'), 'Unconnected screens cannot infer evidence from addon query parameters or embedded controls: ' . $path);
    surfaceCheck(!str_contains($widget->render($path), 'data-chat-context-notice') && !str_contains($widget->render($path), 'data-chat-screen-preview'), 'Chat has no permanent screen diagnostics or admin preview link.');
}
surfaceCheck(str_contains($widget->render('/submit/1101'), 'data-problem-id="1101"')
    && str_contains($widget->render('/submit'), 'data-general-only="0"'), 'Native code submission forms retain authorized problem selection.');
$links = new class implements AccountLinkProvider {
    public function logoutUrl(string $redirectPath = '/login'): string { return '/logout'; }
    public function logoutFields(): string { return ''; }
};
$branding = new class implements SiteBrandingProvider, SiteFooterProvider {
    public function serviceName(): string { return 'Coding Panda'; }
    public function shortDescription(): string { return ''; }
    public function supportLine(): string { return ''; }
    public function copyrightNotice(): string { return ''; }
    public function administratorEmail(): string { return ''; }
    public function footerLinks(): array { return []; }
};
$registration = new class implements RegistrationPolicyProvider {
    public function current(): RegistrationPolicy { return RegistrationPolicy::defaults(); }
};
$user = new UserIdentity(2, 'student', 'student@example.test', '학생');
$public = new PublicShell($documents, $links, $registration, $branding, $branding);
$public->attachLearningAssistance($widget);
foreach (['/', '/problems', '/classes/7', '/groups/3', '/boards/1', '/profile', '/addons/tool', '/contests/4'] as $path) {
    surfaceCheck(substr_count($public->authenticated('화면', '<h1>화면</h1>', $user, [], false, $path), 'data-chat-open') === 1, 'Authenticated common shell owns exactly one widget.');
}
surfaceCheck(! str_contains($public->guest('로그인', '<h1>로그인</h1>'), 'data-chat-open'), 'Guest pages do not expose authenticated chat.');
$console = new ConsoleShell($documents, $links, $branding);
$console->attachLearningAssistance($widget);
surfaceCheck(str_contains($console->render('관리', '<h1>관리</h1>', 'dashboard', $user, []), 'data-chat-surface="console"'), 'Console shell includes a general-only chat widget.');
$broken = new class implements LearningAssistanceWidgetProvider {
    public function render(string $path): string { throw new RuntimeException('Optional widget unavailable.'); }
};
$console->attachLearningAssistance($broken);
surfaceCheck(str_contains($console->render('관리', '<h1>관리</h1>', 'dashboard', $user, []), '<h1>관리</h1>'), 'Chat failure cannot block the console.');
$settings->value = ['chat_enabled' => false, 'repeat_enabled' => true];
surfaceCheck($widget->render('/') === '' && $widget->render('/contests/4') === '', 'Repeat-only configuration does not silently enable global chat.');
surfaceCheck(str_contains($widget->render('/submissions/503'), 'data-chat-enabled="0"'), 'Repeat-only submission notice remains available.');
$settings->value = [];
surfaceCheck($widget->render('/') === '' && $widget->render('/submissions/503') === '', 'Global off hides both widget modes.');
echo "Learning chat surfaces: {$checks} checks passed.\n";
