<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Boot\Kernel;
use CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Kernel\Setup\SetupCoordinator;
use CodingPanda\OjPlatform\Kernel\WordPress\WordPressErrorReporter;
use CodingPanda\OjPlatform\Kernel\WordPress\WordPressHookRegistrar;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassSaveCommand;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassWorkspace;
use CodingPanda\OjPlatform\Modules\Classes\Application\WorkspaceMaterials;
use CodingPanda\OjPlatform\Modules\Permission\Application\PermissionInstaller;
use CodingPanda\OjPlatform\Modules\Permission\Infrastructure\WordPress\WordPressAddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceSelectionDenied;
use OjNetworkLab\Addon\PracticeTemplates;
use ReadContents\Library\Editor\Storage\ContentRepository;

$phase = $argv[1] ?? '';
$root = realpath((string)getenv('OJW_ROOT'));
$pass = (string)getenv('OJW_PASS');
$port = (int)getenv('OJW_PORT');
if (PHP_SAPI !== 'cli' || !$root || !str_starts_with(basename($root), 'oj-workspace-') ||
    !preg_match('/^[a-f0-9]{48}$/D', $pass) || $port <= 1024 || $port > 65535 ||
    !in_array($phase, ['install','both','no-reader','restored','no-network','core-only','enable-one','verify-one',
        'pending-setup','repair-setup','ready-setup','learning-routes'], true)) { exit(2); }
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);
    exit(1);
});
function verify(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
if ($phase === 'install') {
    $db = new mysqli('127.0.0.1', 'root', $pass, '', $port);
    $db->query('CREATE DATABASE oj_workspace_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->close();
    define('WP_INSTALLING', true);
}
define('ABSPATH', rtrim((string)getenv('OJW_WP'), '/\\').'/');
define('WP_CONTENT_DIR', $root.'/content');
define('WP_PLUGIN_DIR', WP_CONTENT_DIR.'/plugins');
define('OJ_AI_PRIVATE_STORAGE_DIR', $root.'/private');
define('DB_USER', 'root');
define('DB_PASSWORD', $pass);
define('DB_HOST', '127.0.0.1:'.$port);
define('DB_NAME', 'oj_workspace_test');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_HOME', 'http://127.0.0.1:1');
define('WP_SITEURL', WP_HOME);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
define('WP_DEBUG', false);
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $k) {
    define($k, hash_hmac('sha256', $k, $pass));
}
$table_prefix = 'ojwt_';
$_SERVER['HTTP_HOST'] = '127.0.0.1:1';
$_SERVER['DOCUMENT_ROOT'] = rtrim(ABSPATH, '/');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
if (str_ends_with($phase, '-setup')) { define('SAVEQUERIES', true); }
require ABSPATH.'wp-settings.php';
$bootQueries = $wpdb->queries ?? [];
require_once ABSPATH.'wp-admin/includes/plugin.php';
add_filter('wp_die_handler', static fn() => static function ($message): never {
    throw new RuntimeException(is_wp_error($message) ? $message->get_error_message() : wp_strip_all_tags((string)$message));
});
add_filter('pre_wp_mail', static fn() => false);
$reader = 'readcontents-library/contents-editor.php';
$network = 'oj-network-lab/oj-network-lab.php';
function enableFixture(string $key): void {
    $result = activate_plugin($key);
    verify(!is_wp_error($result), is_wp_error($result) ? $result->get_error_message() : $key);
}
/** The registered network provider has one built-in, up to 20 projects, then this actor's designs. */
function benchmarkPracticePicker(int $classId, int $otherAuthor, WorkspaceMaterials $materials): void {
    global $wpdb;
    $host = PracticeTemplates::host();
    $q = ['scope'=>'choices', 'actor_id'=>1, 'teacher'=>true, 'class_id'=>$classId, 'group_ids'=>[]];
    $template = $host->pack(1,'workbench');
    $post = ['post_type'=>'oj_lab_design', 'post_status'=>'private', 'post_author'=>1,
        'post_date'=>'2020-01-01 00:00:00', 'post_excerpt'=>'oj-network-lab', 'post_title'=>$template['title'],
        'post_content'=>base64_encode(json_encode($template['definition'], JSON_THROW_ON_ERROR))];
    $insert = static function (array $data): int {
        $id = wp_insert_post($data, true);
        verify(!is_wp_error($id) && $id > 0, 'seed picker post');
        return $id;
    };
    foreach ([['post_author'=>$otherAuthor], ['post_excerpt'=>'oj-os-lab'], ['post_excerpt'=>'OJ-NETWORK-LAB'],
        ['post_type'=>'post'], ['post_status'=>'draft']] as $decoy) {
        $insert($decoy + $post);
    }
    $older = $newer = [];
    $inserted = 0;
    $fullPageCost = null;
    foreach ([0,100,1000] as $size) {
        $wpdb->query('START TRANSACTION');
        while ($inserted < $size) {
            $number = ++$inserted;
            $seed = ['post_name'=>'picker-'.$number, 'to_ping'=>'', 'pinged'=>'', 'post_content_filtered'=>''] + $post;
            if ($number % 2) $seed['post_date'] = '2021-01-01 00:00:00';
            verify($wpdb->insert($wpdb->posts, $seed) === 1, 'populate disposable benchmark: '.$wpdb->last_error);
            $ref = 'design:'.$wpdb->insert_id;
            if ($number % 2) $newer[] = $ref; else $older[] = $ref;
        }
        $wpdb->query('COMMIT');
        $expected = ['workbench', ...array_reverse($newer), ...array_reverse($older)];
        $samples = [];
        foreach ([0, max(1, $size - 9)] as $offset) {
            $times = [];
            $queries = [];
            $capture = static function (string $sql) use (&$queries): string { $queries[] = $sql; return $sql; };
            add_filter('query', $capture);
            try {
                for ($run = 0; $run < 5; ++$run) {
                    $queries = [];
                    $start = hrtime(true);
                    $rows = $host->workspace($q + ['offset'=>$offset, 'limit'=>20]);
                    $times[] = (hrtime(true) - $start) / 1e6;
                    verify(array_column($rows, 'ref') === array_slice($expected, $offset, 20), "picker order at $size/$offset");
                    $designQueries = array_values(array_filter($queries, static fn($sql) => str_contains($sql, $wpdb->posts)));
                    verify(count($queries) === 2 && count($designQueries) === 1
                        && preg_match('/SELECT\s+ID,\s*post_title\s+FROM/i', $designQueries[0])
                        && str_ends_with($designQueries[0], 'LIMIT '.($offset ? 20 : 19).' OFFSET '.max(0,$offset-1)),
                        "expected one capped project read and one bounded title-only design read at $size/$offset: ".implode('; ', $queries));
                }
            } finally { remove_filter('query', $capture); }
            sort($times);
            $samples[] = sprintf('offset %d: %d rows, %d SQL, %.2f ms', $offset, count($rows), count($queries), $times[2]);
        }
        echo "picker $size designs (median of 5): ".implode(' / ', $samples).PHP_EOL;
        $times = [];
        for ($run = 0; $run < 5; ++$run) {
            $before = $wpdb->num_queries;
            $start = hrtime(true);
            $page = $materials->pickerPage('oj-network-lab', 1);
            $times[] = (hrtime(true) - $start) / 1e6;
            $total = $wpdb->num_queries - $before;
            verify($page['status'] === 'ok' && array_column($page['choices'],'ref') === array_slice($expected,0,20)
                && $page['next_page'] === ($size ? 2 : null), 'class picker respects source pages');
        }
        sort($times);
        if ($size === 100) $fullPageCost = $total;
        if ($size === 1000) verify($total <= $fullPageCost, 'full class picker query count grew with design count');
        printf("class picker %d: %d SQL, %.2f ms median\n", $size, $total, $times[2]);
    }
}
if ($phase === 'install') {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    wp_install('Independent activity providers', 'local_admin', 'admin@example.invalid', false, '', bin2hex(random_bytes(24)));
    wp_set_current_user(1);
    foreach (['oj-platform/oj-platform.php',$reader,$network] as $key) { enableFixture($key); }
    if (getenv('OJW_PREGRANT_TEACH') === '1') {
        (new WordPressAddonCapabilityAssignmentGateway())->grantToRole('administrator', 'oj_addon_oj_network_lab_teach');
    }
    echo "activated core and two optional add-ons\n";
    return;
}
wp_set_current_user(1);
$key = (string)getenv('OJW_ENTRY');
if ($phase === 'enable-one' || $phase === 'verify-one') {
    verify((bool)preg_match('~^[a-z0-9-]+/[a-z0-9-]+\.php$~D', $key), 'invalid fixture plugin');
}
if ($phase === 'enable-one') {
    $active = array_values(get_option('active_plugins'));
    verify($active === ['oj-platform/oj-platform.php'], 'expected core only before activation: '.implode(',', $active));
    enableFixture($key);
    echo $key.PHP_EOL;
    return;
}
$env = PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE, OJ_PLATFORM_VERSION, '6.6', '8.3');
$container = (new CompositionRoot($env, new WordPressHookRegistrar(), new WordPressErrorReporter()))->build();
$container->get(Kernel::class)->boot();
if ($phase === 'learning-routes') {
    require __DIR__.'/workspace-learning-routes.php';
    return;
}
if (str_ends_with($phase, '-setup')) {
    $setup = $container->get(SetupCoordinator::class);
    $ready = $phase === 'ready-setup';
    $mode = $ready ? 'already_installed' : 'resume';
    $siteInfo = apply_filters('debug_information', []);
    verify(str_ends_with($siteInfo['oj-platform-setup']['fields']['mode']['value'] ?? '', "($mode)"), 'live Site Health mode');
    wp_set_current_user(0);
    verify(!isset(apply_filters('debug_information', [])['oj-platform-setup']), 'no guest diagnostics');
    wp_set_current_user(1);
    $snapshot = $setup->inspectRuntime();
    verify($snapshot->mode()->value === $mode && $snapshot->allowsRuntime() === $ready, 'exact runtime mode');
    $metadata = array_filter(array_column($bootQueries, 0), static fn ($sql) =>
        preg_match('/information_schema|^\s*(?:SHOW|DESCRIBE)\b/i', $sql));
    verify(count($metadata) <= 6, 'metadata query budget: '.count($metadata));
    if (!$ready) {
        verify(get_transient('oj_platform_setup_inspection') === false, 'pending inspection must not be cached as ready');
    }
    if ($phase === 'repair-setup') {
        verify($setup->run()->snapshot()->mode()->value === 'already_installed', 'explicit repair completes');
        $setup->inspectRuntime(); // Prime the verified ready cache for the next process.
    }
    if ($ready) { deactivate_plugins('oj-research/oj-research.php'); }
    echo $mode.': boot SQL '.count($bootQueries).', metadata '.count($metadata).PHP_EOL;
    return;
}
if ($phase === 'verify-one') {
    $accepted = $container->get(\CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog::class)->accepted();
    $registrations = array_filter($accepted, static fn ($entry): bool => $entry->manifest()?->learningWorkspace() !== null);
    verify(count($registrations) === 1, $key.' should register one independently usable provider; accepted: '.implode(',',array_keys($accepted)));
    verify(count(get_option('active_plugins')) === 2 && is_plugin_active($key), 'only this plugin and core active');
    if ($key === $network) {
        [$classId,, $design, $learner] = get_option('ojw_fixture');
        $class = $container->get(ClassService::class)->findManaged($classId, 1);
        $workspace = $container->get(ClassWorkspace::class);
        verify(in_array($design, array_column($workspace->materials($class,1,true)->choices('oj-network-lab',0)[0],'ref'), true),
            'reactivated network offers the original design');
        wp_set_current_user($learner);
        $restored = $workspace->materials($class,$learner,false)->resolve('oj-network-lab',$design);
        verify(($restored['ref'] ?? null) === $design, 'enrolled learner can reopen the original design after reactivation');
        wp_set_current_user(1);
    }
    if ($key === 'edu-games/edu-games.php' && getenv('OJW_GRADEBOOK') === '1') {
        require dirname(__DIR__, 4).'/integration-tests/learning-workspace/wp-typing-gradebook.php';
        workspaceTypingGradebook($container);
    }
    deactivate_plugins($key);
    echo $key.' -> '.array_key_first($registrations).' (no sibling plugin loaded)'.PHP_EOL;
    return;
}
if ($phase === 'both') {
    $setup = $container->get(SetupCoordinator::class);
    $setup->run();
    verify($setup->inspect()->allowsRuntime(), 'platform setup');
    $assignments = new WordPressAddonCapabilityAssignmentGateway();
    // Set the negative control explicitly even when a caller prepared a teaching role.
    $assignments->revokeFromRole('administrator', 'oj_addon_oj_network_lab_teach');
    foreach (['oj_addon_readcontents_library_view','oj_addon_oj_network_lab_learn'] as $cap) {
        $assignments->grantToRole('administrator', $cap);
        $assignments->grantToRole('subscriber', $cap);
    }
    $container->get(PermissionInstaller::class)->synchronizeRoles();
    wp_set_current_user(0);
    clean_user_cache(1);
    wp_set_current_user(1);
}
$classes = $container->get(ClassService::class);
$workspace = $container->get(ClassWorkspace::class);
if ($phase === 'both') {
    $repo = new ContentRepository();
    $parent = null;
    foreach (['topic','chapter','section','lesson'] as $type) {
        $parent = $repo->createNode(['title' => 'Fixture '.$type, 'type' => $type,
            'status' => 'published', 'parentId' => $parent])->id;
    }
    $classId = $classes->save(1, new ClassSaveCommand(0, 'Fixture class', 'workspace-fixture', '', 'private',
        'private', true, null, null, null, null, [], [], []));
    $ref = 'rc:lesson:'.$parent;
    $learner = wp_insert_user(['user_login'=>'workspace_learner', 'user_pass'=>wp_generate_password(32), 'role'=>'subscriber']);
    verify(!is_wp_error($learner), 'create a learn-only user');
    $classes->membership(1, $classId, 'invite', $learner);
    wp_set_current_user($learner);
    $classes->membership($learner, $classId, 'accept', $learner);
    wp_set_current_user(1);
    $host = PracticeTemplates::host();
    $q = ['actor_id'=>1, 'teacher'=>true, 'class_id'=>$classId, 'ref'=>'workbench'];
    verify(current_user_can('oj_addon_oj_network_lab_learn') && !$host->allowed(1), 'class owner starts with learn but not teach');
    foreach (['choices','resolve'] as $scope) {
        try {
            $host->workspace($q + ['scope'=>$scope]);
            throw new RuntimeException('learn-only class owner could select via '.$scope);
        } catch (WorkspaceSelectionDenied) {}
    }
    $picker = $workspace->materials($classes->findManaged($classId,1),1,true);
    verify($picker->pickerPage('oj-network-lab',1)['status'] === 'denied'
        && $picker->resolve('oj-network-lab','workbench') === null, 'class picker distinguishes learn-only denial from an empty source');
    $assignments->grantToRole('administrator', 'oj_addon_oj_network_lab_teach');
    wp_set_current_user(0);
    clean_user_cache(1);
    wp_set_current_user(1);
    verify($host->allowed(1), 'actual teach grant permits selection');
    benchmarkPracticePicker($classId, $learner, $workspace->materials($classes->findManaged($classId,1),1,true));
    $design = $host->saveStart(1, ['builtin'=>'workbench'])['ref'];
    update_option('ojw_fixture', [$classId, $ref, $design, $learner], false);
} else {
    [$classId, $ref, $design, $learner] = get_option('ojw_fixture');
}
$class = $classes->findManaged($classId, 1);
$materials = $workspace->materials($class, 1, true);
$readingActive = in_array($phase, ['both','restored','no-network'], true);
$networkActive = in_array($phase, ['both','no-reader','restored'], true);
$sources = [['readcontents-library',$ref,$readingActive], ['oj-network-lab',$design,$networkActive]];
foreach ($sources as [$id,$item,$active]) {
    verify(isset($materials->providers[$id]) === $active, $id.' picker visibility: '.json_encode(array_keys($materials->providers)));
    verify(in_array($item, array_column($materials->choices($id, 0)[0], 'ref'), true) === $active, $id.' choice');
    verify(($materials->resolve($id, $item) !== null) === $active, $id.' resolution');
}
wp_set_current_user($learner);
verify(!current_user_can('oj_addon_oj_network_lab_teach'), 'learner is never granted teach');
$studentMaterials = $workspace->materials($class, $learner, false);
foreach ($sources as [$id,$item,$active]) {
    verify($studentMaterials->choices($id, 0)[0] === [], $id.' no learner picker');
    $row = $studentMaterials->resolve($id, $item);
    verify(($row !== null) === $active, $id.' enrolled learner resolution');
    if ($id === 'oj-network-lab' && $row) {
        parse_str(parse_url($row['url'], PHP_URL_QUERY), $params);
        verify(PracticeTemplates::host()->pageState($params)['builtin'] === 'workbench', 'learner opens the assigned teacher design');
    }
}
wp_set_current_user(1);
if ($phase === 'both') {
    foreach ($sources as [$id,$item]) {
        $workspace->save($classId, 1, $classes->findManaged($classId, 1)->workspaceRevision(), [
            'provider' => $id, 'refs' => [$item], 'target' => 'loose']);
    }
}
if ($phase === 'no-reader' || $phase === 'no-network') {
    $workspace->save($classId, 1, $class->workspaceRevision(), ['sections' => [['title' => 'Updated while offline']]]);
}
$saved = $classes->findManaged($classId, 1)->workspaceSections();
verify(count($saved) === 1 && $saved[0]['items'] === [
    ['provider' => 'readcontents-library','ref' => $ref], ['provider' => 'oj-network-lab','ref' => $design]
], 'two original references and their order remain intact');
if ($phase === 'both') { deactivate_plugins($reader); }
if ($phase === 'no-reader') { enableFixture($reader); }
if ($phase === 'restored') { deactivate_plugins($network); }
if ($phase === 'no-network') { deactivate_plugins($reader); }
echo 'chooser, access and saved order verified'.PHP_EOL;
