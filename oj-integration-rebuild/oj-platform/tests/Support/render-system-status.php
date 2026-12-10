<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\SystemStatusItem;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\SystemStatusReader;
use CodingPanda\OjPlatform\Modules\AdminConsole\Presentation\Console\SystemStatusPageHandler;

$base = dirname(__DIR__, 2);
$load = static function (string $file): array {
    ob_start();
    try {
        require $file;

        return get_defined_vars();
    } finally {
        ob_end_clean();
    }
};
ob_start();
try {
    require $base . '/tests/Unit/operations.php';
} finally {
    ob_end_clean();
}
$operations = get_defined_vars();
$shell = $load($base . '/tests/Unit/console-shell.php');
$home = $load($base . '/tests/Unit/home-dashboard-view.php');
$assets = new class implements \CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator {
    public function stylesheetUrl(): string { return '/resources/ui/css/oj-ui-system.css'; }
    public function scriptUrl(): string { return '/resources/ui/js/oj-ui.js'; }
    public function mathJaxLoaderUrl(): string { return 'data:text/javascript,'; }
    public function iconSpriteUrl(): string { return '/resources/ui/icons/lucide.svg'; }
    public function faviconUrl(): string { return '/resources/ui/icons/favicon.svg'; }
};
$console = new \CodingPanda\OjPlatform\Modules\AdminConsole\Shell\ConsoleShell(
    new \CodingPanda\OjPlatform\Ui\View\HtmlDocumentRenderer($assets, 'OJ Platform'),
    $shell['links'],
    $shell['branding']
);
$items = [
    new SystemStatusItem('addons', '애드온', 'success',
        '등록된 애드온이 모두 정상 승인되고 준비되었습니다.',
        '사용자 > 역할과 권한에서 필요한 애드온 권한을 배정하세요.',
        ['승인된 애드온' => '18개', '준비 상태' => '정상']),
    new SystemStatusItem('ai', 'AI 연결과 작업 배정', 'warning',
        '검사 완료 프로필 9개, 작업 배정 23개입니다.',
        'AI 연결 후보 검사와 작업별 배정을 완료하세요.',
        ['프로필 키' => 'essay-interview-gemma4, gemini, gemini-eval, gemini-primm, gemma4, gemma4-chat, lab-primm-design-gemma4, ml-design-gemma4, physical-design-gemma4',
            '미배정 작업' => 'webzine_editorial_draft, webzine_editorial_factcheck']),
    new SystemStatusItem('jobs', '백그라운드 작업', 'success',
        '작업 등록 시 즉시 실행하며 복구 예약도 등록되어 있습니다.',
        '실패 작업은 작업 상세 화면에서 확인하세요.',
        ['실행 방식' => '요청 시 즉시 실행 · 복구 예약 등록됨']),
    new SystemStatusItem('judge', 'Judge 데이터베이스', 'success',
        'HUSTOJ 필수 채점 테이블 8개와 연결 권한이 정상입니다.',
        '정기 연결 검사만 유지하세요.',
        ['연결 상태' => '정상', '필수 테이블' => '8개']),
    new SystemStatusItem('last_fatal', '마지막 기록 오류', 'success',
        '기록된 치명 오류가 없습니다.', '현재 조치가 필요하지 않습니다.'),
    new SystemStatusItem('runtime', 'PHP 실행 환경', 'success',
        '필수 PHP 확장과 현재 요청 실행 상태가 정상입니다.',
        '현재 조치가 필요하지 않습니다.',
        ['실행 환경' => '격리 테스트 환경', '필수 확장' => '정상']),
];
$reader = new class($items) implements SystemStatusReader {
    public function __construct(public array $items) {}
    public function current(): array { return $this->items; }
};
$permissions = $operations['lastFatalPermissions'];
$handler = new SystemStatusPageHandler(
    $operations['statusPages'], $reader, $operations['lastFatalSettingsService'],
    $operations['lastFatalAccounts'], $permissions,
    $operations['statusActionUrls'], $operations['statusSecurity']
);
$render = static function () use ($handler, $operations, $console, $home, $shell): string {
    $response = $handler->handle($operations['statusRoute'], new HttpRequest('GET', '/oj-console/system-status'));

    return str_replace('href="/lucide.svg#', 'href="/resources/ui/icons/lucide.svg#',
        $console->render('시스템 상태', $response->body(), 'operations.status', $home['identity'], $shell['menu']));
};
$pages = ['normal' => $render()];
$permissions->technical = false;
$pages['limited'] = $render();
$permissions->technical = true;
$reader->items[4] = new SystemStatusItem('last_fatal', '마지막 기록 오류', 'danger',
    '최근 요청에서 안전한 오류 요약이 기록되었습니다. 현재 요청의 재발 여부와는 별개입니다.',
    '서버 로그에서 추적 ID를 확인하세요. 화면 기록을 지워도 오류 원인이 해결되지는 않습니다.',
    ['추적 ID' => 'fixture-0123456789abcdef', '오류 코드' => 'rate_limit_storage_failed',
        '발생 위치' => 'oj-platform/modules/Auth/Infrastructure/WordPress/WordPressAttemptLimiter.php:46']);
$pages['fatal'] = $render();
$reader->items = [];
$pages['empty'] = $render();
$pages['unrelated'] = str_replace('href="/lucide.svg#', 'href="/resources/ui/icons/lucide.svg#',
    $console->render('대시보드', $home['dashboardHtml'], 'dashboard', $home['identity'], $shell['menu']));

echo 'OJ_STATUS_FIXTURE:' . json_encode($pages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
