<?php
declare(strict_types=1);

// One token source and one loaded component implementation for all product workspaces.
$root = dirname(__DIR__);
$directory = $root . '/resources/ui/css/';
$tokens = json_decode((string) file_get_contents($root . '/resources/ui/design-tokens.json'), true, 64, JSON_THROW_ON_ERROR);
$declarations = static function (array $values): string {
    $out = '';
    foreach ($values as $name => $value) {
        if (preg_match('/^--ojp-[a-z0-9-]+$/D', $name) !== 1 || ! is_string($value) || preg_match('/[;{}<>]/', $value) === 1) {
            throw new RuntimeException('Invalid shared design token: ' . $name);
        }
        $out .= '  ' . $name . ': ' . $value . ";\n";
    }
    return $out;
};
$dark = $declarations($tokens['dark']) . "  color-scheme: dark;\n";
$palette = "/* Generated from resources/ui/design-tokens.json. */\n:root {\n"
    . $declarations($tokens['light']) . "  color-scheme: light;\n}\n"
    . "html[data-ojp-scheme=\"dark\"]:not(:has([data-ojp-light-only])) {\n" . $dark . "}\n"
    . "@media (prefers-color-scheme: dark) {\nhtml[data-ojp-scheme=\"auto\"]:not(:has([data-ojp-light-only])) {\n" . $dark . "}\n}\n";
file_put_contents($directory . 'oj-ui-palette.css', $palette);
$output = "/* Clean Workspace v2. Generated from canonical tokens, fonts, components, views and assessment controls. */\n" . $palette;
foreach (['oj-ui-fonts.css', 'oj-workspace-foundation.css', 'oj-workspace-views.css', 'oj-ui-assessment.css'] as $file) {
    $bytes = file_get_contents($directory . $file);
    if ($bytes === false || str_starts_with($bytes, "\xEF\xBB\xBF") || preg_match('//u', $bytes) !== 1) {
        throw new RuntimeException('UI source must be UTF-8 without BOM: ' . $file);
    }
    $output .= "\n" . $bytes . "\n";
}
// Explicit hidden state wins over layout roles without important declarations.
$output .= "\n.ojp-app [hidden] { display: none; }\n";
file_put_contents($directory . 'oj-ui-system.css', $output);
echo hash('sha256', $output) . "  oj-ui-system.css\n";
