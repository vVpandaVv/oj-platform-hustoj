<?php
declare(strict_types=1);
use FocusTracker\Database\Activity_Repository as Activity;
use FocusTracker\Database\Installer;

$tmp = realpath((string)getenv('FT_SCOPE_ROOT')); $secret = (string)getenv('FT_SCOPE_SECRET'); $port = (int)getenv('FT_SCOPE_PORT');
$phase = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || !$tmp || dirname($tmp) !== realpath(sys_get_temp_dir()) || !str_starts_with(basename($tmp),'ftk-scope-test-')
    || !preg_match('/^[a-f0-9]{48}$/D',$secret) || $port<=1024 || $port>65535 || !in_array($phase,['install','baseline','upgrade'],true)) exit(2);
define('ABSPATH',rtrim(getenv('FT_SCOPE_WP'),'/\\').'/');
define('WP_CONTENT_DIR',$tmp.'/content'); define('WP_PLUGIN_DIR',WP_CONTENT_DIR.'/plugins');
define('DB_NAME','ftk_scope_test'); define('DB_USER','root'); define('DB_PASSWORD',$secret); define('DB_HOST','127.0.0.1:'.$port);
define('DB_CHARSET','utf8mb4'); define('DB_COLLATE','');
define('WP_HOME','http://127.0.0.1:1'); define('WP_SITEURL',WP_HOME); define('WP_HTTP_BLOCK_EXTERNAL',true); define('DISABLE_WP_CRON',true);
$table_prefix='ftks_';
if ($phase==='install') {
    $db=new mysqli('127.0.0.1','root',$secret,'',$port);
    $db->query('CREATE DATABASE ftk_scope_test CHARACTER SET utf8mb4'); $db->close(); define('WP_INSTALLING',true);
}
$_SERVER['HTTP_HOST']='127.0.0.1:1'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
require ABSPATH.'wp-settings.php';
if ($phase==='install') {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    add_filter('pre_wp_mail','__return_true');
    wp_install('Scope fixture','fixture','fixture@example.invalid',false,'',bin2hex(random_bytes(24)));
    update_option('active_plugins',['focus-tracker/focus-tracker.php']); exit;
}
function demand(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
demand(Installer::ready() && get_option('focus_tracker_db_version')===FOCUS_TRACKER_VERSION,'Installer not ready');
$table=Installer::activities_table();
if ($phase==='baseline') {
    demand(FOCUS_TRACKER_VERSION==='1.5.2' && !$wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'design_ref'"),'Not 1.5.2 schema');
    $id=Activity::create(['name'=>'Preserved scope','owner_user_id'=>1,'context_type'=>'group','context_id'=>'group:1',
        'starts_at'=>'2031-05-01 09:00:00','ends_at'=>'2031-05-01 10:00:00','weight_focus'=>50,'weight_selfreg'=>30,'weight_activity'=>20,
        'design_version'=>1,'problem_ids'=>[123]]);
    demand($id!==null,'Legacy fixture not saved');
    update_option('ftks_baseline_activity',Activity::find($id)); echo "1.5.2 schedule persisted.\n"; exit;
}
$old=get_option('ftks_baseline_activity'); $row=Activity::find($old['id']);
$column=$wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'design_ref'",ARRAY_A);
demand($column['Null']==='YES' && array_key_exists('design_ref',$row) && $row['design_ref']===null,'Expected nullable legacy design_ref');
unset($row['design_ref']); demand($old===$row,'Legacy schedule changed');
$one=Activity::deploy(['design_ref'=>'primary']+$row); $two=Activity::deploy(['design_ref'=>str_repeat('a',24)]+$row);
demand($one && $two && $one['id']!==$two['id'] && count(Activity::list_for_owner(1,null,null,null,'primary'))===1,'New scopes collide');
printf("WP %s / %s: 1.5.2 -> %s; legacy row preserved with NULL, two same-name working copies distinct.\n",$wp_version,$wpdb->get_var('SELECT VERSION()'),FOCUS_TRACKER_VERSION);
