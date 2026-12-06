<?php
declare(strict_types=1);
$root = dirname(__DIR__);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') continue;
    $text = file_get_contents($file->getPathname());
    if (preg_match('/\$wpdb|\b(?:WP_Query|get_posts|get_users|update_option|add_option|update_user_meta|wp_remote_\w+)\s*\(/', $text)) throw new RuntimeException('Unexpected addon DB/network work: ' . $file->getFilename());
}
foreach (glob($root . '/resources/js/*.js') as $file) {
    $text = file_get_contents($file);
    if (basename($file) === 'share-design.js') {
        $expected = "fetch(button.dataset.endpoint, {method:'POST', body:form, credentials:'same-origin'})";
        if (substr_count($text, $expected) !== 1 || !str_contains($text, "button.addEventListener('click', async () => {")
            || !str_contains($text, "form.set('action', 'oj_logic_save_design')")) {
            throw new RuntimeException('The teacher must explicitly request a single design save.');
        }
        $text = str_replace($expected, '', $text);
    }
    if (preg_match('/\b(?:fetch|XMLHttpRequest|WebSocket|EventSource|sendBeacon)\s*\(/', $text)) {
        throw new RuntimeException('Unexpected browser network request: ' . basename($file));
    }
}
echo "DB budget checks passed: simulation, editing and recovery run locally; only an explicit teacher design save posts to WordPress.\n";
