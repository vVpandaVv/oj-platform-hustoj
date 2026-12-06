<?php
$root = realpath((string)getenv('AUDIT_DIR'));
if (PHP_SAPI !== 'cli-server' || !$root || !str_starts_with(basename($root),'oj-ux-c-providers-') || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') {
    http_response_code(404); return;
}
$doc = realpath($root.'/wordpress');
$file = realpath($doc.'/'.rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)));
if ($file && str_starts_with($file,$doc.DIRECTORY_SEPARATOR) && is_file($file)) return false;
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
require $doc.'/index.php';
