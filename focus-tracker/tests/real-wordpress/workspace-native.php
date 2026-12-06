<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\Modules\Permission\Infrastructure\WordPress\WordPressAddonCapabilityAssignmentGateway;
use FocusTracker\Database\Activity_Repository;
use FocusTracker\Database\Event_Repository;
use FocusTracker\Database\Installer;
use FocusTracker\Database\Participation_Repository;
use FocusTracker\Support\Capabilities;

function demand(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
function read_json(string $path): array {
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}
function packet(string $method, string $path, array $body): WP_REST_Response {
    $request = new WP_REST_Request($method, '/focus-tracker/v1' . $path);
    $request->set_header('Content-Type', 'application/json');
    $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $request->set_body(wp_json_encode($body));
    return rest_do_request($request);
}
$config = read_json(getenv('FOCUS_TRACKER_REAL_WP_CONFIG'));
[$script, $phase, $output] = $argv;
demand(PHP_SAPI === 'cli' && in_array($phase, ['seed','before','after','used','restored'], true)
    && $config['home'] === 'http://127.0.0.1:33918' && $config['dbHost'] === '127.0.0.1:33917'
    && preg_match('/^focus_acceptance_[a-z0-9_]+$/D', $config['dbName']) === 1, 'Not the disposable site');
$_SERVER['HTTP_HOST'] = '127.0.0.1:33918';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
require $config['wpPath'] . '/wp-load.php';
demand(wp_get_environment_type() === 'local' && DB_NAME === $config['dbName'] && DB_HOST === $config['dbHost']
    && home_url() === $config['home'], 'WordPress identity mismatch');
global $wpdb, $wp_version;
$server = $wpdb->get_row('SELECT VERSION() version, @@version_comment vendor', ARRAY_A);
demand(str_starts_with($server['version'], '8.0.') && str_contains($server['vendor'], 'MySQL Community'), 'Expected Oracle MySQL 8');
$fixture = read_json($config['outputDir'] . '/participation-fixture.json');
$admin = $fixture['teacher']['userId'];
$old = in_array($phase, ['seed','before','restored'], true);
demand(FOCUS_TRACKER_VERSION === ($old ? '1.3.2' : '1.4.0') && Installer::ready(), 'Unexpected plugin/schema version or health');
if ($phase === 'seed') {
    if (\FocusTracker\Addon\Runtime_Bridge::contexts() === null) {
        $env = \CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE, OJ_PLATFORM_VERSION, '6.6', '8.3');
        $root = new \CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot($env,
            new \CodingPanda\OjPlatform\Kernel\WordPress\WordPressHookRegistrar(),
            new \CodingPanda\OjPlatform\Kernel\WordPress\WordPressErrorReporter());
        $root->build()->get(\CodingPanda\OjPlatform\Kernel\Boot\Kernel::class)->boot();
    }
    $assign = new WordPressAddonCapabilityAssignmentGateway();
    foreach ([Capabilities::VIEW, Capabilities::MANAGE, Capabilities::SETTINGS] as $key) {
        $assign->grantToRole('administrator', AddonCapabilityKeyV1::wordpress($key));
    }
    wp_set_current_user($admin);
    $id = Activity_Repository::create(['name'=>'Legacy observation', 'owner_user_id'=>$admin, 'context_type'=>'group',
        'context_id'=>$fixture['group']['contextId'], 'problem_ids'=>[123], 'target_pages'=>[],
        'starts_at'=>gmdate('Y-m-d H:i:s', time()-3600), 'ends_at'=>gmdate('Y-m-d H:i:s',time()+3600),
        'weight_focus'=>50,'weight_selfreg'=>30,'weight_activity'=>20]);
    demand((int)$id > 0, 'Legacy schedule fixture failed');
    $now = time()*1000 - 80000;
    $session = Participation_Repository::find_or_create(['activity_id'=>$id,'session_uid'=>'native-synthetic-tab',
        'user_id'=>$fixture['students'][0]['userId'], 'problem_id'=>123, 'started_at_ms'=>$now,
        'page_category'=>'problem', 'page_key'=>'problem:123', 'page_context_version'=>1]);
    demand($session !== null && Participation_Repository::link_activity($session['id'],$id), 'Legacy session/link fixture failed');
    $events = [];
    foreach (['session_start','heartbeat','activity','run','heartbeat'] as $seq=>$type) {
        $events[] = ['type'=>$type,'seq'=>$seq+1,'occurred_at'=>$now+$seq*10000,'meta'=>['visible'=>true,'focused'=>true]];
    }
    demand(Event_Repository::insert_batch($session['id'],$events) === 5 && Participation_Repository::touch_heartbeat($session['id'],$now+40000), 'Legacy observations missing');
    $journal = '/activities/'.$id.'/teacher-journal';
    $open = packet('POST',$journal,['student'=>0,'action'=>'open']);
    demand($open->get_status() === 200,'Legacy journal open: '.$open->get_status().' '.wp_json_encode($open->get_data()));
    $saved = packet('POST',$journal,['student'=>0,'action'=>'save','revision'=>$open->get_data()['revision'],
        'scope'=>$open->get_data()['scope'],'text'=>'NATIVE-PRIVATE-LEGACY']);
    demand($saved->get_status() === 200 && $saved->get_data()['text'] === 'NATIVE-PRIVATE-LEGACY','Legacy journal seed failed');
    exit;
}
$tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix.'focus_tracker_').'%'));
sort($tables);
$summary = [];
foreach ($tables as $table) {
    demand((bool)preg_match('/^ftreal_focus_tracker_[a-z_]+$/D',$table), 'Unexpected table name');
    $cols = $wpdb->get_col('SHOW COLUMNS FROM '.$table);
    $legacy = array_diff($cols,['design_version']);
    $rows = $wpdb->get_results('SELECT '.implode(',',array_map(fn($col)=>' '.chr(96).$col.chr(96),$legacy)).' FROM '.$table, ARRAY_N);
    demand($wpdb->last_error === '', 'Snapshot query failed');
    $encoded = array_map('serialize',$rows);
    sort($encoded,SORT_STRING);
    $summary[substr($table, strlen($wpdb->prefix.'focus_tracker_'))] = ['columns'=>array_values($legacy),
        'rows'=>count($rows), 'baseRowsSha256'=>hash('sha256',serialize($encoded))];
}
$act = Installer::activities_table();
$column = $wpdb->get_row("SHOW COLUMNS FROM $act LIKE 'design_version'", ARRAY_A);
demand($old ? !$column : ($column['Null'] === 'YES' && $column['Default'] === null), 'Migration column mismatch');
$designs = $wpdb->get_results($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name LIKE %s",
    $wpdb->esc_like('focus_tracker_design_').'%'), ARRAY_A);
$report = ['phase'=>$phase,'wordpress'=>$wp_version,'mysql'=>$server,'php'=>PHP_VERSION,'core'=>OJ_PLATFORM_VERSION,
    'focus'=>FOCUS_TRACKER_VERSION,'schema'=>get_option('focus_tracker_db_version'),'designColumn'=>$column,
    'designOptionAutoload'=>$designs,'tables'=>$summary];
$files = ['focus-tracker/focus-tracker.php','focus-tracker/src/Database/Installer.php',
    'focus-tracker/src/Database/Observation_Design.php','focus-tracker/src/Rest/Controllers/Activities_Controller.php',
    'focus-tracker/resources/js/observation-workspace.js','oj-platform/oj-platform.php',
    'oj-platform/resources/ui/css/oj-ui-system.css','oj-platform/resources/ui/js/oj-ui.js'];
foreach ($files as $file) {
    if (is_file(WP_PLUGIN_DIR.'/'.$file)) { $report['installedSha256'][$file] = hash_file('sha256',WP_PLUGIN_DIR.'/'.$file); }
}
if (!$old) {
    $report['activityVersions'] = $wpdb->get_col("SELECT design_version FROM $act ORDER BY id");
    demand($report['activityVersions'] === ($phase === 'after' ? [null] : [null,'1']), 'Expected exactly one legacy and at most one new deployment');
}
if ($phase === 'after' || $phase === 'restored') {
    demand(read_json($output.'/before.json')['tables'] === $summary, 'Legacy data or columns changed');
}
if ($phase === 'used') { demand(count($designs) === 1 && !in_array($designs[0]['autoload'],['on','yes','auto-on'],true), 'Unexpected design option'); }
else { demand(!$designs, 'Upgrade should not create a teacher working copy'); }
file_put_contents($output.'/'.$phase.'.json',json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
echo $phase.': '.$wp_version.' / '.$server['version'].' / '.FOCUS_TRACKER_VERSION.'; '.count($tables)." Focus tables\n";
