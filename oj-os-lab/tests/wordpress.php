<?php
/** Isolated real WordPress/MariaDB gate. Creates only a fresh test database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
function envOs(string $key): string { $v = getenv('OS_TEST_' . $key); if (!is_string($v) || $v === '') { throw new RuntimeException('Missing fixture setting: ' . $key); } return $v; }
$db = envOs('DB_NAME'); if (!preg_match('/^release_os_[a-z0-9_]+_test$/D', $db)) { throw new RuntimeException('Refusing non-test database'); }
[$host, $port] = explode(':', envOs('DB_HOST')); if ($host !== '127.0.0.1') { throw new RuntimeException('Loopback database required'); }
$connection = new mysqli($host, 'root', envOs('DB_PASSWORD'), '', (int) $port); $connection->query('CREATE DATABASE ' . $db . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); $connection->close();
$fixtureWpPath = envOs('WP_PATH'); $site = envOs('SITE_URL');
$config = "<?php\ndefine('DB_NAME', " . var_export($db, true) . ");\ndefine('DB_USER', 'root');\ndefine('DB_PASSWORD', " . var_export(envOs('DB_PASSWORD'), true) . ");\ndefine('DB_HOST', " . var_export(envOs('DB_HOST'), true) . ");\ndefine('DB_CHARSET', 'utf8mb4');\ndefine('DB_COLLATE', '');\ndefine('WP_HOME', " . var_export($site, true) . ");\ndefine('WP_SITEURL', WP_HOME);\ndefine('DISABLE_WP_CRON', true);\ndefine('WP_HTTP_BLOCK_EXTERNAL', true);\ndefine('FS_METHOD', 'direct');\ndefine('WP_DEBUG', false);\n";
foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $key) { $config .= "define('$key', '" . bin2hex(random_bytes(32)) . "');\n"; }
$config .= "\$table_prefix = 'os_';\nif (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');\nrequire_once ABSPATH . 'wp-settings.php';\n";
file_put_contents($fixtureWpPath . '/wp-config.php', $config); define('WP_INSTALLING', true); $_SERVER['HTTP_HOST'] = parse_url($site, PHP_URL_HOST); $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/';
require $fixtureWpPath . '/wp-load.php'; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; require_once ABSPATH . 'wp-admin/includes/plugin.php'; require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
wp_install('OS Lab release verification', 'os_admin', 'os_admin@example.invalid', false, '', bin2hex(random_bytes(16)));
$checks = 0;
function checkOs(bool $ok, string $label): void { global $checks; if (!$ok) { throw new RuntimeException('FAIL: ' . $label); } $checks++; echo 'PASS: ' . $label . PHP_EOL; }
wp_set_current_user(1);
checkOs(!is_wp_error(activate_plugin('oj-platform/oj-platform.php')), 'real platform activation');
$zip = getenv('OS_TEST_NEW_ZIP');
if ($zip) { $upgrader = new Plugin_Upgrader(new Automatic_Upgrader_Skin()); checkOs($upgrader->install($zip) === true, 'release ZIP installed through WordPress upgrader'); }
else {
    $source = envOs('NEW_DIR');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
        $target = WP_PLUGIN_DIR . '/oj-os-lab/' . substr($file->getPathname(), strlen($source) + 1);
        if ($file->isDir()) { if (!is_dir($target)) { mkdir($target, 0777, true); } } else { copy($file->getPathname(), $target); }
    }
}
$before = $wpdb->get_col('SHOW TABLES');
wp_clean_plugins_cache(true);
$activation = activate_plugin('oj-os-lab/oj-os-lab.php');
if (is_wp_error($activation)) { throw new RuntimeException($activation->get_error_code() . ': ' . $activation->get_error_message()); }
checkOs(true, 'real OS addon activation');
checkOs(defined('OJ_OS_LAB_VERSION') && OJ_OS_LAB_VERSION === (require envOs('NEW_DIR').'/plugin-package.php')['version'], 'loaded addon version');
checkOs(count(array_diff($wpdb->get_col('SHOW TABLES'), $before)) === 1, 'only dedicated OS project table added');
checkOs(get_option('oj_os_lab_schema') === '1', 'real installer verified schema');
$student = wp_insert_user(['user_login' => 'os_student', 'user_pass' => bin2hex(random_bytes(16)), 'user_email' => 'os_student@example.invalid', 'role' => 'subscriber']);
$other = wp_insert_user(['user_login' => 'os_other', 'user_pass' => bin2hex(random_bytes(16)), 'user_email' => 'os_other@example.invalid', 'role' => 'subscriber']);
$learnerCap = \CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(\OjOsLab\Addon\Registration::LEARN);
get_user_by('id', $student)->add_cap($learnerCap);
get_user_by('id', 1)->add_cap($learnerCap);
require envOs('NEW_DIR') . '/tests/wordpress-route.php';
get_user_by('id', $other)->add_cap($learnerCap);
\OjOsLab\Core\Plugin::$runtime = new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public function snapshot(): \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1 { return new \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1('oj-os-lab', OJ_OS_LAB_VERSION, '>=2.16.0 <3.0.0', OJ_PLATFORM_VERSION, '^1.16', OJ_PLATFORM_ADDON_API_VERSION, 'accepted', '', 'fixture', [], 'fixture:os'); }
    public function contexts(): \CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1 { throw new LogicException(); }
    public function aiTasks(): \CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1 { throw new LogicException(); }
};
$server = rest_get_server(); \OjOsLab\Addon\RestController::registerRoutes();
function requestOs(string $method, string $path, ?array $body = null, ?string $nonce = null): WP_REST_Response {
    $r = new WP_REST_Request($method, '/oj-os-lab/v1/' . $path); $r->set_header('X-WP-Nonce', $nonce ?? wp_create_nonce('wp_rest'));
    if ($body !== null) { if (isset($body['project']) && isset($GLOBALS['osNativeProject'])) { $native = json_decode(wp_json_encode($GLOBALS['osNativeProject'])); $native->title = $body['project']['title']; $body['project'] = $native; } $r->set_header('Content-Type', 'application/json'); $r->set_body(wp_json_encode($body)); }
    return rest_get_server()->dispatch($r);
}
$fixture = dirname(envOs('NEW_DIR')) . '/_notes/verification/oj-os-lab-1.0.0-rc.21/engine-export.oslab';
$resultDir = envOs('RESULT_DIR');
$project = json_decode(file_get_contents($fixture), true, 64, JSON_THROW_ON_ERROR);
$GLOBALS['osNativeProject'] = json_decode(file_get_contents($fixture), false, 64, JSON_THROW_ON_ERROR);
checkOs($project['checkpoint']['state']['time'] === 100, 'actual JS engine checkpoint loaded for PHP roundtrip');
$osIntroSource = $project['intro']['expression']; $osCompareSources = $project['introComparison']['expressions']; $osIntroVariables = $project['intro']['variables'];
wp_set_current_user($student);
checkOs(requestOs('GET', 'projects', null, 'invalid')->get_status() === 403, 'real nonce rejection');
$nativeValid = $GLOBALS['osNativeProject'];
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->introComparison->expressions = (object) ['0' => $project['introComparison']['expressions'][0], '1' => $project['introComparison']['expressions'][1]];
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '22222222-2222-4222-8222-222222222222'])->get_status() === 400, 'native JSON numeric-key object cannot bypass free-form comparison expression array validation');
$nativeInvalid = json_decode(wp_json_encode($nativeValid));
$nativeInvalid->intro->expression = '2+3'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->intro->variables = [];
$nativeInvalid->introComparison->expressions = ['2+3', '4+5']; $nativeInvalid->introComparison->cursor = 0; $nativeInvalid->introComparison->variables = [];
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '33333333-3333-4333-8333-333333333333'])->get_status() === 400, 'native JSON variable arrays are rejected even for formulas without identifier references');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->expression = 'i=(i=1)'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->expressions[0] = 'i=(i=1)'; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '44444444-4444-4444-8444-444444444444'])->get_status() === 400, 'native JSON nested assignment is rejected before persisting an execution');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); unset($nativeInvalid->intro->variables->sum, $nativeInvalid->introComparison->variables->sum);
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '55555555-5555-4555-8555-555555555555'])->get_status() === 400, 'native JSON missing a later statement variable is rejected before any execution is stored');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->variables->values = (object) ['0' => 2, '1' => 4, '2' => 6]; $nativeInvalid->introComparison->variables->values = (object) ['0' => 2, '1' => 4, '2' => 6]; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '66666666-6666-4666-8666-666666666666'])->get_status() === 400, 'native JSON numeric-key objects cannot masquerade as list values');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->variables->values = [[2], 4, 6]; $nativeInvalid->introComparison->variables->values = [[2], 4, 6]; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '77777777-7777-4777-8777-777777777777'])->get_status() === 400, 'native JSON nested list values are rejected before storing a project');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->expression = 'while(i<3){sum=sum+values[i];'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->expressions[0] = $nativeInvalid->intro->expression; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '88888888-8888-4888-8888-888888888888'])->get_status() === 400, 'native JSON unterminated while body is rejected before storing a project');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->expression = 'for(i=0;i<values.length;i=i+1{sum=sum+values[i];}'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->expressions[0] = $nativeInvalid->intro->expression; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => '99999999-9999-4999-8999-999999999999'])->get_status() === 400, 'native JSON malformed for header is rejected');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->expression = 'function id(x){return x;} sum=missing(2);'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->expressions[0] = $nativeInvalid->intro->expression; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->get_status() === 400, 'native JSON unknown function call is rejected');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->expression = 'function id(x){return x;} sum=id(1,2);'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->expressions[0] = $nativeInvalid->intro->expression; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'])->get_status() === 400, 'native JSON wrong function arity is rejected');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->expression = 'function id(x){return x;} return 2;'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->expressions[0] = $nativeInvalid->intro->expression; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc'])->get_status() === 400, 'native JSON return outside a function is rejected');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->callStack = [(object) ['function' => 'total', 'base' => 0]];
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'])->get_status() === 400, 'native JSON cannot inject an execution call stack into source settings');
$nativeInvalid = json_decode(wp_json_encode($nativeValid)); $nativeInvalid->intro->expression = 'function total(items){return items.length;} sum=total(2);'; $nativeInvalid->intro->cursor = 0; $nativeInvalid->introComparison->expressions[0] = $nativeInvalid->intro->expression; $nativeInvalid->introComparison->cursor = 0;
$GLOBALS['osNativeProject'] = $nativeInvalid;
checkOs(requestOs('POST', 'projects', ['project' => $project, 'clientId' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'])->get_status() === 400, 'native JSON scalar cannot satisfy a list parameter');
$GLOBALS['osNativeProject'] = $nativeValid;
$saved = requestOs('POST', 'projects', ['project' => $project, 'clientId' => '11111111-1111-4111-8111-111111111111']);
checkOs($saved->get_status() === 200, 'real REST saves JS checkpoint'); $record = $saved->get_data();
checkOs($record['revision'] === 1 && json_decode(wp_json_encode($record['project']), true, 64, JSON_THROW_ON_ERROR)['checkpoint'] === $project['checkpoint'], 'checkpoint data roundtrips exactly');
checkOs(json_decode(wp_json_encode($record['project']), true, 64, JSON_THROW_ON_ERROR)['hardware'] === $project['hardware'], 'device registers buses RAM and disk roundtrip alongside OS state');
checkOs(json_decode(wp_json_encode($record['project']), true, 64, JSON_THROW_ON_ERROR)['presentation']['mode'] === 'intro', 'learning view choice survives real REST storage');
checkOs(json_decode(wp_json_encode($record['project']), true, 64, JSON_THROW_ON_ERROR)['intro'] === $project['intro'], 'intro example and stage roundtrip alongside both independent engines');
checkOs(json_decode(wp_json_encode($record['project']), true, 64, JSON_THROW_ON_ERROR)['introComparison'] === $project['introComparison'], 'parenthesis comparison shared stage and configuration roundtrip');
if (file_put_contents($resultDir . '/php-roundtrip-' . get_bloginfo('version') . '.oslab', wp_json_encode($record['project'], JSON_UNESCAPED_UNICODE)) === false) { throw new RuntimeException('Could not write restored project fixture'); }
$id = $record['id'];
$retried = requestOs('POST', 'projects', ['project' => $project, 'clientId' => '11111111-1111-4111-8111-111111111111']); checkOs($retried->get_data()['id'] === $id, 'real idempotent create');
checkOs(requestOs('GET', 'projects/' . $id)->get_headers()['Cache-Control'] === 'private, no-store', 'private response cache policy');
wp_set_current_user($other);
checkOs(requestOs('GET', 'projects/' . $id)->get_status() === 404, 'other owner cannot read');
checkOs(requestOs('DELETE', 'projects/' . $id, ['revision' => 1])->get_status() === 404, 'other owner cannot delete');
checkOs(requestOs('PUT', 'projects/' . $id, ['project' => $project, 'revision' => 1])->get_status() === 404, 'other owner cannot update');
wp_set_current_user($student);
$project['title'] = '학생 수정';
checkOs(requestOs('PUT', 'projects/' . $id, ['project' => $project, 'revision' => 0])->get_status() === 409, 'stale revision rejected');
$wpdb->query("UPDATE " . \OjOsLab\Storage\Installer::table() . " SET updated_at='2020-01-01 00:00:00'");
$updated = requestOs('PUT', 'projects/' . $id, ['project' => $project, 'revision' => 1]); checkOs($updated->get_data()['revision'] === 2, 'real CAS update');
checkOs(requestOs('POST', 'examples/' . $id, ['published' => true, 'revision' => 2])->get_status() === 403, 'student cannot publish');
get_user_by('id', $student)->add_cap(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(\OjOsLab\Addon\Registration::TEACH)); wp_set_current_user(0); wp_set_current_user($student);
checkOs(requestOs('POST', 'examples/' . $id, ['published' => true, 'revision' => 2])->get_data()['revision'] === 3, 'teacher publishes owned example');
$catalog = requestOs('GET', 'examples')->get_data()['examples']; $public = requestOs('GET', 'examples/' . $id)->get_data(); checkOs(count($catalog) === 1 && !isset($public['project']['checkpoint']), 'public example omits private execution checkpoint');
checkOs($public['project']['engine'] === '1.0.0-rc.1', 'published example retains the compatible execution format');
checkOs(isset($public['project']['hardware']['options']) && !isset($public['project']['hardware']['state']) && !isset($public['project']['hardware']['commands']), 'public device example omits private microtick and input history');
checkOs(($public['project']['intro']['expression'] ?? '') === $osIntroSource && ($public['project']['intro']['cursor'] ?? -1) === 0 && json_decode(wp_json_encode($public['project']['intro']['variables'] ?? null), true) === $osIntroVariables && !isset($public['project']['intro']['values']) && $public['project']['presentation']['mode'] === 'intro' && !isset($public['project']['presentation']['theme']), 'public free-form intro preserves source and starts at stage zero without private execution');
checkOs(($public['project']['introComparison']['cursor'] ?? -1) === 0 && ($public['project']['introComparison']['expressions'] ?? null) === $osCompareSources && ($public['project']['introComparison']['selected'] ?? '') === 'left' && json_decode(wp_json_encode($public['project']['introComparison']['variables'] ?? null), true) === $osIntroVariables && !isset($public['project']['introComparison']['values']), 'public free-form comparison preserves both sources and selected panel at shared stage zero');
if (file_put_contents($resultDir . '/public-example-' . get_bloginfo('version') . '.oslab', wp_json_encode($public['project'], JSON_UNESCAPED_UNICODE)) === false) { throw new RuntimeException('Could not write public example fixture'); }
checkOs(json_decode(wp_json_encode($public['project']['definition']), true, 64, JSON_THROW_ON_ERROR) === $project['definition'], 'published initial program and files preserved');
checkOs(\OjOsLab\Support\Settings::health()['status'] === 'good', 'storage health check');
$handler = new \OjOsLab\Addon\PageHandler(); $response = $handler->handle(new \CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1('addon.oj_os_lab.learn', $student, [], [], 'ko_KR', 'fixture'));
checkOs(str_contains($response->body(), 'data-os-lab') && str_contains($response->body(), 'maxBytes'), 'real addon page configuration');
wp_set_current_user(1);
deactivate_plugins('oj-os-lab/oj-os-lab.php'); checkOs(count((new \OjOsLab\Storage\Projects($wpdb))->list($student)) === 1, 'deactivation preserves saved work');
checkOs(!is_wp_error(activate_plugin('oj-os-lab/oj-os-lab.php')), 'reactivation preserves schema');
define('WP_UNINSTALL_PLUGIN', 'oj-os-lab/oj-os-lab.php');
include WP_PLUGIN_DIR . '/oj-os-lab/uninstall.php';checkOs(count((new \OjOsLab\Storage\Projects($wpdb))->list($student)) === 1, 'default uninstall preserves records');
update_option('oj_os_lab_delete_on_uninstall', true);include WP_PLUGIN_DIR . '/oj-os-lab/uninstall.php';
checkOs(!in_array(\OjOsLab\Storage\Installer::table(), $wpdb->get_col('SHOW TABLES'), true), 'opt-in uninstall deletes dedicated table');
checkOs($before === $wpdb->get_col('SHOW TABLES'), 'platform and WordPress tables preserved');
echo json_encode(['wordpress' => get_bloginfo('version'), 'checks' => $checks, 'restAcceptedRuntimeFixture' => true, 'installedArchive' => (bool) $zip], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
