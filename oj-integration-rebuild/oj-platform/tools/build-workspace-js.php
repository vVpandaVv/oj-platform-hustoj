<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$tokens = json_decode((string) file_get_contents($root . '/resources/ui/design-tokens.json'), true, 64, JSON_THROW_ON_ERROR);
$output = "/* Clean Workspace v2. Generated tokens and shared UI behavior. Edit the source files. */\n"
    . 'window.OJP=window.OJP||{};window.OJP.designTokens=Object.freeze({version:' . json_encode($tokens['version'], JSON_THROW_ON_ERROR)
    . ',light:Object.freeze(' . json_encode($tokens['light'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    . '),dark:Object.freeze(' . json_encode(array_replace($tokens['light'], $tokens['dark']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ")});\n";
foreach (['oj-theme.js', 'oj-ui-runtime.js', 'oj-form-guard.js'] as $name) {
    $bytes = file_get_contents($root . '/resources/ui/js/' . $name);
    if ($bytes === false || str_starts_with($bytes, "\xEF\xBB\xBF") || preg_match('//u', $bytes) !== 1) {
        throw new RuntimeException('UI source must be UTF-8 without BOM: ' . $name);
    }
    $output .= $bytes . "\n";
}
file_put_contents($root . '/resources/ui/js/oj-ui.js', $output);
echo hash('sha256', $output) . "  oj-ui.js\n";
