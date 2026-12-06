<?php
declare(strict_types=1);

use ReadContents\Library\Addon\ConsoleEditorPage;

require __DIR__ . '/reader-wordpress.php';
define('ABSPATH', __DIR__ . '/');
define('READCONTENTS_LIBRARY_PATH', dirname(__DIR__) . '/');
define('READCONTENTS_LIBRARY_URL', '/plugin/');
define('READCONTENTS_LIBRARY_VERSION', 'test');
function wp_max_upload_size(): int { return 1048576; }
function size_format(int $bytes): string { return $bytes . ' B'; }
function rest_url(): string { return '/rest/'; }
function wp_create_nonce(string $action): string { return 'fixture'; }
function esc_textarea(string $text): string { return esc_html($text); }

foreach ([false, true] as $publisher) {
    $readerCanEdit = $publisher;
    $body = ConsoleEditorPage::response('자료', $publisher ? '<details id="authorized-sharing"></details>' : '',
        $publisher ? '' : '<p role="status">읽기 전용</p>')->body();
    $dom = readerDom($body);
    readerCheck($dom->query('//*[@data-ojp-workbar]')->length === 1, 'One initial editor workbar');
    readerCheck($dom->query('//*[@id="contents-editor-admin-root"]')->length === 1, 'Native editor root');
    readerCheck($dom->query('//*[@popovertarget="rcis-workbar-tools"]')->length === ($publisher ? 2 : 0), 'No inaccessible action');
    readerCheck($dom->query('//*[@popover]//*[@id="authorized-sharing"]')->length === (int)$publisher, 'Authorized sharing only');
    readerCheck($dom->query('//*[@data-ojp-server-open]')->length === (int)$publisher, 'Publisher-only installer');
    readerCheck($dom->query('//p[@role="status" and not(ancestor::*[@popover])]')->length === (int)!$publisher, 'Read-only notice stays visible');
}
echo "Console response: native editor, publisher controls and visible read-only notice passed.\n";
