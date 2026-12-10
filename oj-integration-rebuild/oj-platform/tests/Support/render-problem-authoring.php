<?php
declare(strict_types=1);

// Use the production editor and domain fixtures without calling a live site.
require dirname(__DIR__) . '/Unit/problem-categories.php';
$content = $categoryForm->render(
    $categoryGateway->find(new \CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId(1100)),
    $categoryMetadata->find(new \CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId(1100)),
    1100,
    true
);
$css = file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css');
$js = str_replace('</script', '<\/script', file_get_contents($pluginRoot . '/resources/ui/js/oj-ui.js'));
echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><head><meta charset="utf-8">'
    . '<meta name="viewport" content="width=device-width,initial-scale=1"><style>' . $css . '</style></head>'
    . '<body class="ojp-app"><header class="ojp-console-header"><div class="ojp-console-header__inner">OJ Platform</div></header>'
    . '<div class="ojp-console-layout"><aside class="ojp-console-sidebar" aria-label="콘솔 메뉴"></aside>'
    . '<main class="ojp-console-main"><header class="ojp-page-header"><h1>문제 수정</h1></header>'
    . $content . '</main></div><script>' . $js . '</script></body></html>';
