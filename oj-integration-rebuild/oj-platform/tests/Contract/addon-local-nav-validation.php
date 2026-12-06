<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavItemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCandidate;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifest;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifestValidator;
use CodingPanda\OjPlatform\Kernel\Addon\AddonNamespaceLedger;
use CodingPanda\OjPlatform\Kernel\Addon\CoreContributionSnapshot;
use CodingPanda\OjPlatform\Kernel\Addon\CoreContributionSnapshotProvider;

$pluginRoot = dirname(__DIR__, 2);
require_once $pluginRoot . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($pluginRoot);

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$core = new class implements CoreContributionSnapshotProvider {
    public function snapshot(): CoreContributionSnapshot
    {
        return new CoreContributionSnapshot([], [], [], ['classes', 'learning_support'], ['problems'], [], [], []);
    }
};
$ledger = new class implements AddonNamespaceLedger {
    public function ownerOf(string $namespace): string { return ''; }
    public function bind(string $namespace, string $addonId): void {}
};
$handler = new class implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        return AddonPageResponseV1::html('화면', '<p>본문</p>');
    }
};

/** @param list<AddonConsoleLocalNavItemV1> $localNav */
$manifest = static function (array $localNav) use ($handler): AddonManifest {
    return new AddonManifest(
        'navcheck',
        '1.0.0',
        dirname(__DIR__) . '/Fixtures/addons/addon-a/plugin.php',
        '^2.0',
        '^1.3',
        '내비 검사',
        'example.test/support',
        [new AddonCapabilityDefinitionV1('navcheck_teach', '수업 운영', 'educator')],
        [
            new AddonConsolePageDefinitionV1('addon.navcheck.home', '/oj-console/addons/addon-a', $handler, 'navcheck_teach'),
            new AddonConsolePageDefinitionV1('addon.navcheck.records', '/oj-console/addons/addon-a/records', $handler, 'navcheck_teach'),
        ],
        [],
        [new AddonConsoleMenuDefinitionV1('addon.navcheck.menu', '내비 검사', 'learning_support', 'addon.navcheck.home', 'navcheck_teach', 10)],
        [],
        [],
        [],
        $localNav
    );
};
$status = static function (array $localNav) use ($core, $ledger, $manifest): string {
    $validator = new AddonManifestValidator('2.1.0', '1.3.0', $core, $ledger);
    $entries = $validator->validate([AddonCandidate::manifest('addon-a', $manifest($localNav))]);

    return $entries[0]->status();
};
$item = static fn (string $key, string $menu, string $route, int $order = 10): AddonConsoleLocalNavItemV1
    => new AddonConsoleLocalNavItemV1('addon.navcheck.' . $key, '구획 ' . $key, $menu, $route, $order);

$assert($status([]) === 'accepted', '로컬 내비가 없는 1.2 방식 매니페스트는 계속 승인돼야 합니다.');
$assert(
    $status([
        $item('a', 'addon.navcheck.menu', 'addon.navcheck.home'),
        $item('b', 'addon.navcheck.menu', 'addon.navcheck.records', 20),
    ]) === 'accepted',
    '메뉴 화면과 하위 화면을 담은 로컬 내비는 승인돼야 합니다.'
);
$assert(
    $status([$item('b', 'addon.navcheck.menu', 'addon.navcheck.records')]) === 'rejected',
    '메뉴 자신의 화면이 빠진 로컬 내비는 거부해야 합니다.'
);
$assert(
    $status([
        $item('a', 'addon.navcheck.menu', 'addon.navcheck.home'),
        $item('b', 'addon.navcheck.other-menu', 'addon.navcheck.records'),
    ]) === 'rejected',
    '없는 메뉴를 가리키는 구획은 거부해야 합니다.'
);
$assert(
    $status([
        $item('a', 'addon.navcheck.menu', 'addon.navcheck.home'),
        $item('b', 'addon.navcheck.menu', 'addon.navcheck.missing'),
    ]) === 'rejected',
    '없는 콘솔 화면을 가리키는 구획은 거부해야 합니다.'
);
$assert(
    $status([
        $item('a', 'addon.navcheck.menu', 'addon.navcheck.home'),
        $item('b', 'addon.navcheck.menu', 'addon.navcheck.home'),
    ]) === 'rejected',
    '같은 화면을 두 번 담은 로컬 내비는 거부해야 합니다.'
);
$assert(
    $status([
        $item('a', 'addon.navcheck.menu', 'addon.navcheck.home'),
        $item('a', 'addon.navcheck.menu', 'addon.navcheck.records'),
    ]) === 'rejected',
    '구획 키가 겹치면 거부해야 합니다.'
);
try {
    new AddonConsoleLocalNavItemV1('addon.other.a', '<b>굵게</b>', 'addon.other.menu', 'addon.other.home', 1);
    $assert(false, '태그가 든 구획 이름은 거부해야 합니다.');
} catch (InvalidArgumentException) {
    ++$checks;
}

// D-011 (Addon API 1.13): one sidebar entry per addon. Addons that still
// accept API 1.12 keep loading so a platform update never disables them.
$menuCount = static function (string $apiRange, int $menus) use ($core, $ledger, $handler): string {
    $pages = [];
    $consoleMenus = [];
    for ($i = 0; $i < $menus; ++$i) {
        $pages[] = new AddonConsolePageDefinitionV1('addon.navcheck.p' . $i, '/oj-console/addons/addon-a/p' . $i, $handler, 'navcheck_teach');
        $consoleMenus[] = new AddonConsoleMenuDefinitionV1('addon.navcheck.m' . $i, '메뉴 ' . $i, 'learning_support', 'addon.navcheck.p' . $i, 'navcheck_teach', 10 + $i);
    }
    $validator = new AddonManifestValidator('2.6.0', '1.13.0', $core, $ledger);
    $entries = $validator->validate([AddonCandidate::manifest('addon-a', new AddonManifest(
        'navcheck', '1.0.0', dirname(__DIR__) . '/Fixtures/addons/addon-a/plugin.php', '^2.0', $apiRange,
        '내비 검사', 'example.test/support',
        [new AddonCapabilityDefinitionV1('navcheck_teach', '수업 운영', 'educator')],
        $pages, [], $consoleMenus, [], [], [], []
    ))]);

    return $entries[0]->status();
};
$assert($menuCount('^1.13', 1) === 'accepted', 'API 1.13 애드온의 메뉴 1개는 승인해야 합니다.');
$assert($menuCount('^1.13', 2) === 'rejected', 'API 1.13 애드온이 사이드바 메뉴를 2개 이상 등록하면 거부해야 합니다.');
$assert($menuCount('^1.4', 2) === 'accepted', '1.12 이하를 받는 기존 애드온은 메뉴가 여러 개여도 계속 동작해야 합니다.');

$addonHeader = '<div><header class="ojp-page-header ojprimm-workbar" data-primm-header><h1>목록</h1></header><main>본문</main></div>';
$authorized = '<nav aria-label="이 기능의 화면"><a href="/settings">설정</a></nav>';
$merged = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($addonHeader, $authorized) ?? '';
$assert(substr_count($merged, 'href="/settings"') === 1 && str_contains($merged, '<div class="ojp-addon-views">'.$authorized)
    && str_contains($merged, 'data-ojp-return') && str_contains($merged, 'data-ojp-workbench-nav') && !str_contains($merged, '<details') && str_contains($merged, '<main>본문</main>'),
    '동적 애드온 헤더 옆에서 허용된 설정 링크와 실제 복귀 경로를 보존해야 합니다.');
$assert(!str_contains(\CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($addonHeader, '') ?? '', '<details'),
    '한 화면만 허용되면 빈 화면 선택기를 만들지 않습니다.');
$withItem = str_replace('<main>', '<nav data-ojp-item-nav>단계</nav><main>', $addonHeader);
$composedItem = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($withItem, '') ?? '';
$assert(substr_count($composedItem, 'data-ojp-item-nav') === 1 && substr_count($composedItem, 'data-ojp-workbench-nav') === 1,
    '구조용 작업줄은 애드온의 실제 단계 슬롯을 복제하지 않습니다.');

$assert(\CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon('<header class="ojp-page-header">목록</header>', $authorized) === null,
    '기존 애드온은 기존 로컬 내비 계약을 유지합니다.');

$shell = \CodingPanda\OjPlatform\Ui\View\AssessmentShell::class;
$assert($shell::addon('addon.oj_primm.teacher',$addonHeader) && !$shell::addon('addon.oj_primm.settings',$addonHeader),
    'Only the dedicated teacher route opts in implicitly.');
$assert($shell::addon('addon.example.assessment','<header data-ojp-assessment-shell></header>')
    && !$shell::addon('addon.example.other','<header></header><div data-ojp-assessment-shell></div>'),
    'A new addon opts in on its own first header, not content below it.');
$control = $shell::button(17);
$withControl = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($addonHeader,$authorized,$control);
$assert(str_contains($withControl,'<header class="ojp-page-header ojprimm-workbar" data-primm-header><h1>목록</h1></header>')
    && str_contains($withControl,'<main>본문</main>') && substr_count($withControl,$control)===1
    && substr_count($withControl,'href="/settings"')===1 && str_contains($control,'aria-pressed="false"')
    && $shell::button(0)==='', 'Secondary controls preserve the addon-owned header and authorized nav.');
$slottedHeader = '<header class="ojp-workspace__header example-workbar"><a data-ojp-return href="/list">목록</a><div><h1>평가</h1><div class="extra" data-ojp-workbar-secondary></div></div></header><main>본문</main>';
$slotted = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($slottedHeader, $authorized, $control) ?? '';
$assert(str_contains($slotted, '<div class="extra" data-ojp-workbar-secondary>'.$control.'</div>')
    && substr_count($slotted, $control)===1 && substr_count($slotted,'data-ojp-return')===1
    && !str_contains($slotted, '<div class="ojp-heading-actions">') && str_contains($slotted,'<main>본문</main>'),
    'An explicit empty secondary slot keeps one control inside the addon-owned header and preserves its return destination.');
foreach ([' data-ojp-workbar-secondary="width"', " data-ojp-workbar-secondary='width'", ' data-ojp-workbar-secondary = ""'] as $attribute) {
    $sample = '<header data-ojp-workbar><div'.$attribute.'>  </div></header>';
    $joined = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($sample, '', $control) ?? '';
    $assert(str_contains($joined, $attribute.'>'.$control.'  </div>') && substr_count($joined,$control)===1,
        'Named and whitespace-only secondary slots retain their attributes and receive one trusted control.');
}
foreach ([' data-other="data-ojp-workbar-secondary"', ' data-ojp-workbar-secondary-extra', ' data-ojp-workbar-secondary'] as $index => $attribute) {
    $sample = '<header data-ojp-workbar><div'.$attribute.'>'.($index===2?'기존 도구':'').'</div></header>';
    $joined = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($sample, '', $control) ?? '';
    $assert(str_contains($joined, '<div class="ojp-heading-actions">'.$control.'</div>')
        && str_contains($joined, $sample) && substr_count($joined,$control)===1,
        'Absent, lookalike and occupied slots preserve the legacy secondary-action fallback without replacing addon controls.');
}
foreach (['title=" data-ojp-workbar-secondary"', "title=' data-ojp-workbar-secondary'", 'title=" data-ojp-workbar-secondary=width"', 'title=" > data-ojp-workbar-secondary"'] as $attribute) {
    $sample = '<header data-ojp-workbar><div '.$attribute.'></div></header>';
    $joined = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($sample, '', $control) ?? '';
    $assert(str_contains($joined,$sample) && str_contains($joined,'<div class="ojp-heading-actions">'.$control.'</div>'),
        'Marker-like text inside a quoted attribute value never declares a secondary slot.');
}
foreach (['ojp-back-link', 'extra ojp-workbar-back after', 'ojp-back-link ojp-action-link'] as $class) {
    $sample = '<header data-ojp-workbar><a class="'.$class.'" hidden href="/list">목록</a><h1>평가</h1></header>';
    $joined = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon($sample, '', $control) ?? '';
    $assert(!str_contains($joined, 'href="/oj-console"') && str_contains($joined,$sample),
        'An addon-owned return anchor, including an initially hidden dynamic return, prevents a duplicate dashboard arrow.');
}
foreach (['<a class="ojp-button" href="/action">동작</a>', '<a class="extra-ojp-back-link" href="/action">동작</a>', '<div class="ojp-back-link">설명</div>', '<a data-class="ojp-back-link" href="/action">동작</a>', '<a title=\' class="ojp-back-link"\' href="/action">동작</a>'] as $content) {
    $joined = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon('<header data-ojp-workbar>'.$content.'</header>', '', '') ?? '';
    $assert(str_contains($joined,'href="/oj-console"') && str_contains($joined,$content),
        'Only exact return class tokens on anchors suppress the dashboard fallback; ordinary actions and descriptive elements do not.');
}
$assert($shell::breadcrumb('//elsewhere.example','bad','bad')==='' && str_contains($shell::breadcrumb('/list','A&B','<view>'),'A&amp;B')
    && !str_contains($shell::breadcrumb('/list','A&B','<view>'),'<view>'),
    'Back links escape labels and reject non-local destinations.');

echo "Addon API 1.3 로컬 내비 검증 통과: {$checks}개 확인\n";
