<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Kernel\Setup\SetupCoordinator;
use CodingPanda\OjPlatform\Kernel\WordPress\{WordPressErrorReporter,WordPressHookRegistrar};

$dir = realpath((string)getenv('OJ_BACKUP_TEST_SITE'));
$op = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || !$dir || !str_starts_with(basename(dirname($dir)),'oj-backup-test-')
    || !preg_match('/^[a-f0-9]{48}$/D',(string)getenv('OJ_BACKUP_TEST_SECRET'))) { exit(2); }
if ($op === 'install') { define('WP_INSTALLING',true); }
require $dir.'/wp-load.php';
if (DB_NAME !== 'oj_backup_test' || !str_starts_with(DB_HOST,'127.0.0.1:')) { exit(2); }
if ($op === 'install') {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    add_filter('pre_wp_mail',static fn()=>false);
    wp_install('Disposable backup test','fixture_admin','example@example.invalid',false,'',bin2hex(random_bytes(24)));
    wp_set_current_user(1);
    foreach (['oj-platform/oj-platform.php','oj-concept-lab/oj-concept-lab.php','learning-materials/learning-materials.php'] as $entry) {
        $result = activate_plugin($entry);
        if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
    }
} elseif ($op === 'prepare') {
    wp_set_current_user(1);
    $env = PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE,OJ_PLATFORM_VERSION,'6.6','8.3');
    $container = (new CompositionRoot($env,new WordPressHookRegistrar(),new WordPressErrorReporter()))->build();
    $container->get(\CodingPanda\OjPlatform\Kernel\Boot\Kernel::class)->boot();
    $setup = $container->get(SetupCoordinator::class);
    $setup->run();
    if (!$setup->inspect()->allowsRuntime()) { throw new RuntimeException('Fixture installation incomplete'); }
    global $wpdb;
    $wpdb->replace('user_profiles',['user_id'=>1,'birth_date'=>'2000-01-01','access_status'=>'active']);
    $wpdb->insert('classes',['id'=>73,'name'=>'보존할 수업','slug'=>'roundtrip-class','description'=>'source','owner_user_id'=>1]);
    update_option('oj_concept_lab_closed',['missing-values']);
    update_option('backup_unrelated','before');
    foreach ([21,22] as $id) {
        $ok = $wpdb->insert($wpdb->prefix.'learning_materials',['id'=>$id,'title'=>'원본','source_url'=>'old-url',
            'storage_filename'=>'sample','original_filename'=>'sample.txt','extension'=>'txt','mime_type'=>'text/plain','file_size'=>1,
            'uploaded_by_user_id'=>1,'created_at'=>'2026-01-01 01:00:00','updated_at'=>'2026-01-01 01:00:00']);
        if (!$ok) { throw new RuntimeException('Material fixture unavailable'); }
    }
    foreach (['oj-concept-lab','OJ-CONCEPT-LAB','oj-os-lab'] as $kind) {
        $id = wp_insert_post(['post_type'=>'oj_lab_design','post_status'=>'private','post_excerpt'=>$kind,'post_title'=>'설계 원본']);
        if (!$id) { throw new RuntimeException('design fixture'); }
        update_option('test_design_'.$kind.'_'.md5($kind),$id);
    }
} elseif (in_array($op,['cookie','learner'],true)) {
    $id = $op === 'cookie' ? 1 : wp_create_user('fixture_learner',bin2hex(random_bytes(24)));
    if ($op === 'learner') { $wpdb->replace('user_profiles',['user_id'=>$id,'birth_date'=>'2000-01-01','access_status'=>'active']); }
    $exp=time()+3600;
    $token=WP_Session_Tokens::get_instance($id)->create($exp);
    wp_set_current_user($id);
    $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($id,$exp,'logged_in',$token);
    echo 'NONCE '.wp_create_nonce('oj_plugin_backup_download').PHP_EOL;
    echo 'COOKIES '.AUTH_COOKIE.'='.wp_generate_auth_cookie($id,$exp,'auth',$token).'; '.LOGGED_IN_COOKIE.'='.$_COOKIE[LOGGED_IN_COOKIE].PHP_EOL;
} elseif ($op==='mutation') {
    global $wpdb;
    $wpdb->delete('classes',['id'=>73]);
    $wpdb->insert('classes',['id'=>74,'name'=>'백업 후 수업','slug'=>'newer-class','description'=>'keep','owner_user_id'=>1]);
    update_option('oj_concept_lab_closed',['new-value']);
    update_option('backup_unrelated','after');
} elseif ($op==='stale') {
    update_option('oj_concept_lab_closed',['stale']);
} elseif ($op==='edit-designs' || $op==='read-designs') {
    $out = [];
    foreach (['oj-concept-lab','OJ-CONCEPT-LAB','oj-os-lab'] as $kind) {
        $id = (int)get_option('test_design_'.$kind.'_'.md5($kind));
        if ($op==='edit-designs') { wp_update_post(['ID'=>$id,'post_title'=>'설계 변경']); }
        $out[] = get_post($id)->post_title;
    }
    echo 'DESIGNS '.json_encode($out,JSON_UNESCAPED_UNICODE).PHP_EOL;
} elseif ($op==='edit-materials' || $op==='read-materials') {
    global $wpdb;
    $table=$wpdb->prefix.'learning_materials';
    if ($op==='edit-materials') {
        $wpdb->update($table,['title'=>'수정','source_url'=>'current-url'],['id'=>21]);
        $wpdb->delete($table,['id'=>22]);
    }
    echo 'MATERIALS '.json_encode($wpdb->get_results("SELECT title,source_url FROM $table ORDER BY id",ARRAY_N),JSON_UNESCAPED_UNICODE).PHP_EOL;
} elseif ($op==='collision') {
    global $wpdb;
    $wpdb->update('classes',['slug'=>'roundtrip-class'],['id'=>74]);
} elseif ($op==='uncollide') {
    global $wpdb;
    $wpdb->update('classes',['slug'=>'newer-class'],['id'=>74]);
} elseif ($op==='inspect') {
    global $wpdb;
    echo 'STATE '.json_encode([$wpdb->get_var('SELECT name FROM classes WHERE id=73'),$wpdb->get_var('SELECT name FROM classes WHERE id=74'),
        get_option('oj_concept_lab_closed'),get_option('backup_unrelated')],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
} else { exit(2); }
