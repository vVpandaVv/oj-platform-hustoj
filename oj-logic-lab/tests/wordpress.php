<?php
/** Isolated real WordPress/MariaDB gate. Creates only a fresh test database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
function envLogic(string $key): string { $v = getenv('LOGIC_TEST_' . $key); if (!is_string($v) || $v === '') { throw new RuntimeException('Missing fixture setting: ' . $key); } return $v; }
$db = envLogic('DB_NAME'); if (!preg_match('/^release_logic_[a-z0-9_]+_test$/D', $db)) { throw new RuntimeException('Refusing non-test database'); }
[$host, $port] = explode(':', envLogic('DB_HOST')); if ($host !== '127.0.0.1') { throw new RuntimeException('Loopback database required'); }
$connection = new mysqli($host, 'root', envLogic('DB_PASSWORD'), '', (int) $port); $connection->query('CREATE DATABASE ' . $db . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); $connection->close();
$fixtureWpPath = envLogic('WP_PATH'); $site = envLogic('SITE_URL');
$config = "<?php\ndefine('DB_NAME', " . var_export($db, true) . ");\ndefine('DB_USER', 'root');\ndefine('DB_PASSWORD', " . var_export(envLogic('DB_PASSWORD'), true) . ");\ndefine('DB_HOST', " . var_export(envLogic('DB_HOST'), true) . ");\ndefine('DB_CHARSET', 'utf8mb4');\ndefine('DB_COLLATE', '');\ndefine('WP_HOME', " . var_export($site, true) . ");\ndefine('WP_SITEURL', WP_HOME);\ndefine('DISABLE_WP_CRON', true);\ndefine('WP_HTTP_BLOCK_EXTERNAL', true);\ndefine('FS_METHOD', 'direct');\ndefine('WP_DEBUG', false);\n";
foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $key) { $config .= "define('$key', '" . bin2hex(random_bytes(32)) . "');\n"; }
$config .= "\$table_prefix = 'logic_';\nif (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');\nrequire_once ABSPATH . 'wp-settings.php';\n";
file_put_contents($fixtureWpPath . '/wp-config.php', $config); define('WP_INSTALLING', true); $_SERVER['HTTP_HOST'] = parse_url($site, PHP_URL_HOST); $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/';
require $fixtureWpPath . '/wp-load.php'; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; require_once ABSPATH . 'wp-admin/includes/plugin.php'; require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
wp_install('Logic Lab release verification', 'logic_admin', 'logic_admin@example.invalid', false, '', bin2hex(random_bytes(16)));
$checks = 0; function checkLogic(bool $ok, string $label): void { global $checks; if (!$ok) throw new RuntimeException('FAIL: ' . $label); $checks++; echo 'PASS: ' . $label . PHP_EOL; }
wp_set_current_user(1); $core = activate_plugin('oj-platform/oj-platform.php'); checkLogic(!is_wp_error($core), 'real platform plugin activation');
$old = envLogic('OLD_ZIP'); $upgrader = new Plugin_Upgrader(new Automatic_Upgrader_Skin()); $installed = $upgrader->install($old); checkLogic($installed === true, '0.5.0 ZIP installed with WordPress upgrader');
$active = activate_plugin('oj-logic-lab/oj-logic-lab.php'); checkLogic(!is_wp_error($active) && is_plugin_active('oj-logic-lab/oj-logic-lab.php'), 'real addon activation with dependencies');
$beforeTables = $wpdb->get_col('SHOW TABLES'); $beforeQueries = $wpdb->num_queries; \OjLogicLab\Core\Plugin::activate(false); checkLogic($wpdb->num_queries === $beforeQueries, 'addon activation adds zero DB queries');
deactivate_plugins('oj-logic-lab/oj-logic-lab.php');
$baseVersion = envLogic('BASE_VERSION'); $targetVersion = envLogic('TARGET_VERSION');
$baseUpgrade = $upgrader->install(envLogic('BASE_ZIP'), ['overwrite_package' => true]); checkLogic($baseUpgrade === true, '0.5.0 replaced by immutable ' . $baseVersion . ' ZIP with WordPress upgrader');
$baseHeaders = get_plugin_data(WP_PLUGIN_DIR . '/oj-logic-lab/oj-logic-lab.php', false, false); checkLogic($baseHeaders['Version'] === $baseVersion, 'intermediate stable version');
$newZip = getenv('LOGIC_TEST_NEW_ZIP');
if ($newZip) { $upgraded = $upgrader->install($newZip, ['overwrite_package' => true]); checkLogic($upgraded === true, 'release ZIP replaced ' . $baseVersion . ' with WordPress upgrader'); }
else { $next = envLogic('NEW_DIR'); foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($next, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) { $relative = substr($file->getPathname(), strlen($next) + 1); $target = WP_PLUGIN_DIR . '/oj-logic-lab/' . $relative; if ($file->isDir()) { if (!is_dir($target)) mkdir($target, 0777, true); } else copy($file->getPathname(), $target); } }
$headers = get_plugin_data(WP_PLUGIN_DIR . '/oj-logic-lab/oj-logic-lab.php', false, false); checkLogic($headers['Version'] === $targetVersion, 'upgrade source version');
$active = activate_plugin('oj-logic-lab/oj-logic-lab.php'); checkLogic(!is_wp_error($active), 'reactivation after upgrade'); checkLogic($beforeTables === $wpdb->get_col('SHOW TABLES'), 'upgrade creates no addon DB tables');
$student = wp_insert_user(['user_login' => 'logic_student', 'user_pass' => bin2hex(random_bytes(16)), 'user_email' => 'logic_student@example.invalid', 'role' => 'subscriber']); $other = wp_insert_user(['user_login' => 'logic_other', 'user_pass' => bin2hex(random_bytes(16)), 'user_email' => 'logic_other@example.invalid', 'role' => 'subscriber']); checkLogic(is_int($student) && is_int($other), 'real separate WordPress users');
get_user_by('id', $student)->add_cap('oj_logic_lab_learn'); get_user_by('id', 1)->add_cap('oj_logic_lab_learn');
foreach ([0, $other, $student, 1] as $id) { wp_set_current_user($id); checkLogic(current_user_can('oj_logic_lab_learn') === in_array($id, [$student, 1], true), 'WordPress capability access user ' . $id); }
$keys = []; $handler = new \OjLogicLab\Addon\PageHandler();
foreach ([$student, $other] as $id) { wp_set_current_user($id); $response = $handler->handle(new \CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1('addon.oj_logic_lab.learn', $id, [], [], 'ko_KR', 'test')); preg_match('/data-storage-key="([a-f0-9]+)"/', $response->body(), $m); $keys[] = $m[1] ?? ''; }
checkLogic($keys[0] !== '' && $keys[0] !== $keys[1], 'account-specific browser storage namespaces');
function freshLogicRequest(): string { $process = proc_open(['D:/php/php.exe', '-d', 'extension=mysqli', '-d', 'extension=mbstring', '-r', 'require getenv("LOGIC_TEST_NEW_DIR") . "/tests/wordpress-upgraded.php";'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); $out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process); if ($exit !== 0) throw new RuntimeException('Fresh release request: ' . $error); return $out; }
$childOut = freshLogicRequest(); checkLogic(str_contains($childOut, $targetVersion . ' routeCases=4'), 'fresh request runs final code and checks all four real platform route statuses');
preg_match('/handlerQueries=(\d+)/', $childOut, $budget); $added = isset($budget[1]) ? (int) $budget[1] : -1; checkLogic($added === 0, '1000 steady-state page-handler renders add zero DB queries');
if ($newZip) {
    wp_set_current_user(1);
    deactivate_plugins('oj-logic-lab/oj-logic-lab.php');
    $deleted = delete_plugins(['oj-logic-lab/oj-logic-lab.php']);
    checkLogic($deleted === true && !is_dir(WP_PLUGIN_DIR . '/oj-logic-lab'), 'fixture addon files removed before clean final installation');
    $installedFinal = $upgrader->install($newZip);
    checkLogic($installedFinal === true, 'final ZIP clean installation with WordPress upgrader');
    checkLogic(!is_wp_error(activate_plugin('oj-logic-lab/oj-logic-lab.php')), 'final clean installation activation');
    $fresh = freshLogicRequest();
    checkLogic(str_contains($fresh, $targetVersion . ' routeCases=4') && str_contains($fresh, 'handlerQueries=0'), 'clean installation fresh request: routes and zero-query budget');
    checkLogic($beforeTables === $wpdb->get_col('SHOW TABLES'), 'clean installation creates no addon tables');
}
echo json_encode(['wordpress' => get_bloginfo('version'), 'checks' => $checks, 'handlerRenders' => $newZip ? 2000 : 1000, 'handlerAccount' => 'learner', 'addedHandlerQueries' => $added, 'tablesAddedByAddon' => 0, 'upgrade' => '0.5.0 -> ' . $baseVersion . ' -> ' . $targetVersion, 'cleanFinalInstallation' => (bool) $newZip, 'roleChecks' => ['anonymous', 'denied', 'learner', 'administrator']], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
