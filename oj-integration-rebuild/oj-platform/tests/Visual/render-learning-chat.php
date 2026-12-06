<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AI\Application\LearningAssistanceSettingsService;
use CodingPanda\OjPlatform\Modules\AI\Presentation\LearningAssistanceWidget;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionUrlProvider, ActionSecurity, HttpRequest};
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SettingsManager, SettingsSnapshot};
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer;

$root = dirname(__DIR__, 2);
require_once $root . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$view = $argv[1] ?? 'submission';
$paths = ['home' => '/', 'problems' => '/problems', 'problem' => '/problems/1101',
    'submission' => '/submissions/503', 'other' => '/submissions/999',
    'classes' => '/classes/7', 'class-problem' => '/problems/1101?class_id=7',
    'groups' => '/groups/3', 'board' => '/boards/1', 'profile' => '/profile',
    'addon' => '/addons/learning-materials/1', 'console' => '/oj-console/problems/1101',
    'physical' => '/oj-addons/oj-physical-computing?exerciseId=7&problem_id=1101&submission_id=503&class_id=7',
    'physical-connected' => '/oj-addons/oj-physical-computing?exerciseId=7',
    'contest' => '/contests/4/problems/1101', 'guest' => '/login'];
if (! isset($paths[$view])) { throw new RuntimeException('Unknown fixture view.'); }
$settings = new class($view === 'submission') implements SettingsManager {
    public function __construct(private bool $repeat) {}
    public function read(string $key, mixed $default = null): SettingsSnapshot { return new SettingsSnapshot(1, ['chat_enabled' => true, 'repeat_enabled' => $this->repeat]); }
    public function save(string $key, mixed $value, int $expectedRevision): SettingsSnapshot { return new SettingsSnapshot(2, $value); }
};
$urls = new class implements ActionUrlProvider {
    public function actionUrl(): string { return '/post'; }
    public function ajaxUrl(): string { return '/ajax'; }
};
$security = new class implements ActionSecurity {
    public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '"><input type="hidden" name="nonce" value="fixture-only">'; }
    public function verify(string $actionKey, HttpRequest $request): bool { return true; }
};
$assets = new class implements UiAssetLocator {
    public function stylesheetUrl(): string { return '/resources/ui/css/oj-ui-system.css'; }
    public function scriptUrl(): string { return '/resources/ui/js/oj-ui.js'; }
    public function mathJaxLoaderUrl(): string { return '/resources/features/mathjax/js/loader.js'; }
    public function iconSpriteUrl(): string { return '/resources/ui/icons/lucide.svg'; }
    public function faviconUrl(): string { return '/resources/ui/icons/favicon.svg'; }
};
$widget = new LearningAssistanceWidget(new LearningAssistanceSettingsService($settings), $urls, $security, new HtmlDocumentRenderer($assets));
$links = new class implements \CodingPanda\OjPlatform\Modules\PublicUi\Contract\AccountLinkProvider {
    public function logoutUrl(string $redirectPath = '/login'): string { return '/logout'; }
    public function logoutFields(): string { return ''; }
};
$branding = new class implements \CodingPanda\OjPlatform\Modules\Settings\Contract\SiteBrandingProvider, \CodingPanda\OjPlatform\Modules\Settings\Contract\SiteFooterProvider {
    public function serviceName(): string { return 'Coding Panda'; }
    public function shortDescription(): string { return ''; }
    public function supportLine(): string { return ''; }
    public function copyrightNotice(): string { return ''; }
    public function administratorEmail(): string { return ''; }
    public function footerLinks(): array { return []; }
};
$registration = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\RegistrationPolicyProvider {
    public function current(): \CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy { return \CodingPanda\OjPlatform\Modules\Auth\Domain\RegistrationPolicy::defaults(); }
};
$user = new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity(2, 'student', 'student@example.test', '학생');
$title = match ($view) {
    'home' => '학습 홈', 'problems' => '문제 목록', 'classes', 'class-problem' => '수업',
    'groups' => '그룹', 'board' => '게시판', 'profile' => '내 프로필', 'addon' => '학습 자료', 'physical', 'physical-connected' => '피지컬 컴퓨팅 문제',
    'console' => '문제 관리', 'contest' => '대회', 'guest' => '로그인', default => '문제 1101',
};
$content = '<header class="ojp-page-header"><h1>' . $title . '</h1></header>';
if ($view === 'physical' || $view === 'physical-connected') {
    $content .= '<section class="ojp-section"><h2>버튼으로 LED 켜기</h2><p>버튼을 누르면 LED가 켜지도록 작성하세요.</p>'
        . '<h3>예시코드</h3><pre>basic.showNumber(1)</pre><textarea data-oj-source-editor hidden>PRIVATE_ADDON_DRAFT</textarea></section>';
}
if ($view==='physical-connected') {
    $selector=['provider_key'=>'addon.oj_physical_computing.chat','page_key'=>'addon.oj_physical_computing.learn','resource_type'=>'exercise','resource_id'=>'7'];
    $content.='<span hidden data-ojp-chat-context="'.htmlspecialchars(json_encode($selector,JSON_THROW_ON_ERROR),ENT_QUOTES,'UTF-8').'"></span>';
}
if (in_array($view, ['submission', 'other', 'console', 'contest'], true)) {
    $content .= '<div data-oj-submission-complete data-problem-id="1101" data-submission-id="' . ($view === 'other' || $view === 'console' ? 999 : 503)
        . '" data-contest-id="' . ($view === 'contest' ? 4 : 0) . '" data-class-id="0"></div>';
}
if (in_array($view, ['submission', 'other', 'problem', 'class-problem', 'console', 'contest'], true)) {
    $content .= '<p>출력과 채점 결과</p><textarea data-oj-source-editor>print("초안")</textarea>';
}
for ($i = 1; $i <= 12; ++$i) { $content .= '<section class="ojp-section"><h2>학습 기록 ' . $i . '</h2><p>문제와 학습 활동을 확인합니다.</p></section>'; }
$documents = new HtmlDocumentRenderer($assets);
if ($view === 'console') {
    $shell = new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell($documents, $links, $branding);
    $shell->attachLearningAssistance($widget);
    echo $shell->render($title, $content, 'problems', $user, []);
} else {
    $shell = new \CodingPanda\OjPlatform\Modules\PublicUi\Shell\PublicShell($documents, $links, $registration, $branding, $branding);
    $shell->attachLearningAssistance($widget);
    echo $view === 'guest' ? $shell->guest($title, $content)
        : $shell->authenticated($title, $content, $user, [], false, parse_url($paths[$view], PHP_URL_PATH));
}
