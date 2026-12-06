<?php
declare(strict_types=1);

// CLI-only setup for the disposable localhost instance created by wordpress-live.cjs.
if (PHP_SAPI !== 'cli' || !preg_match('/\A127\.0\.0\.1:\d+\z/', $host = getenv('OJ_SHARE_WP_HOST') ?: '')
    || !is_dir($fixtureSitePath = getenv('OJ_SHARE_WP_DIR') ?: '') || !is_file(dirname($fixtureSitePath).'/.oj-share-fixture')) {
    exit(2);
}
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$url = 'http://'.$host;
$op = $argv[1] ?? '';
if ($op === 'install') { define('WP_INSTALLING', true); }
require $fixtureSitePath.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if ($op === 'install') {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    add_filter('pre_wp_mail', '__return_true');
    $result = wp_install('Assessment sharing fixture', 'testadmin', 'admin@example.test', false, '', getenv('OJ_SHARE_ACCOUNT_SECRET'));
    if (is_wp_error($result) || !(int)$result['user_id']) { throw new RuntimeException('WordPress installation failed'); }
    update_option('siteurl', $url);
    update_option('home', $url);
    wp_set_current_user((int)$result['user_id']);
    $packages = ['oj-platform/oj-platform.php', 'teaching-tools/teaching-tools.php'];
    if (getenv('OJ_SHARE_ESSAY_ZIP')) { $packages[] = 'oj-essay-interview/oj-essay-interview.php'; }
    foreach ($packages as $file) {
        $error = activate_plugin($file);
        if (is_wp_error($error)) { throw new RuntimeException($file.' activation: '.$error->get_error_message()); }
    }
    foreach (['teacherone','teachertwo'] as $name) {
        $id = wp_insert_user(['user_login'=>$name,'user_pass'=>getenv('OJ_SHARE_ACCOUNT_SECRET'),'user_email'=>$name.'@example.test','role'=>'subscriber']);
        if (is_wp_error($id)) { throw new RuntimeException($id->get_error_message()); }
        if (getenv('OJ_SHARE_ESSAY_ZIP')) {
            (new WP_User($id))->add_cap(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_essay_interview_teach'));
        }
        (new WP_User($id))->add_cap(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('teaching_tools_host'));
    }
    echo "WordPress installed and packages activated\n";
} elseif ($op === 'catalog') {
    $environment = \CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment::fromPluginFile(
        OJ_PLATFORM_FILE, OJ_PLATFORM_VERSION, OJ_PLATFORM_MIN_WP_VERSION, OJ_PLATFORM_MIN_PHP_VERSION);
    $root = new \CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot($environment,
        new \CodingPanda\OjPlatform\Kernel\WordPress\WordPressHookRegistrar(), new \CodingPanda\OjPlatform\Kernel\WordPress\WordPressErrorReporter());
    $services = $root->build();
    $services->get(\CodingPanda\OjPlatform\Kernel\Addon\AddonLifecycle::class)->collectAndFreeze();
    foreach ($services->get(\CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog::class)->all() as $entry) {
        if ($entry->addonId() === 'oj-essay-interview') {
            echo json_encode(['status'=>$entry->status(),'code'=>$entry->code(),'runtime'=>\OJ\EssayInterview\Core\Plugin::runtime() !== null]);
            exit;
        }
    }
    throw new RuntimeException('The installed oral assessment did not register its native manifest.');
} elseif ($op === 'group') {
    $teacher = get_user_by('login','teachertwo');
    $student = wp_insert_user(['user_login'=>'oralstudent','user_pass'=>getenv('OJ_SHARE_ACCOUNT_SECRET'),'user_email'=>'student@example.test','role'=>'subscriber']);
    if (!$teacher || is_wp_error($student)) { throw new RuntimeException('Disposable classroom accounts missing'); }
    (new WP_User($student))->add_cap(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_essay_interview_learn'));
    if (!$wpdb->insert('learning_groups',['name'=>'평가 공유 검증반','slug'=>'assessment-test','description'=>'교사2 담당','owner_user_id'=>$teacher->ID])) {
        throw new RuntimeException('Could not prepare the temporary learning group.');
    }
    $groupId = (int)$wpdb->insert_id;
    if (!$wpdb->insert('group_memberships',['group_id'=>$groupId,'user_id'=>$student,'status'=>'active','approved_at'=>gmdate('Y-m-d H:i:s'),
        'approved_by_user_id'=>$teacher->ID])) { throw new RuntimeException('Could not prepare the temporary membership.'); }
    echo 'group:'.$groupId;
} elseif ($op === 'auth') {
    $name = $argv[2] ?? '';
    if (!in_array($name,['testadmin','teacherone','teachertwo','oralstudent'],true)) { exit(2); }
    $user = wp_authenticate($name, getenv('OJ_SHARE_ACCOUNT_SECRET'));
    if (is_wp_error($user)) { throw new RuntimeException('Temporary account login failed'); }
    $expire = time()+3600;
    $token = WP_Session_Tokens::get_instance($user->ID)->create($expire);
    $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($user->ID, $expire, 'logged_in', $token);
    $_COOKIE[AUTH_COOKIE] = wp_generate_auth_cookie($user->ID, $expire, 'auth', $token);
    wp_set_current_user($user->ID);
    $head = apply_filters('oj_platform_assessment_share_head', '');
    preg_match('/data-nonce="([^"]+)"/',$head,$m);
    echo json_encode(['cookie'=>LOGGED_IN_COOKIE.'='.rawurlencode($_COOKIE[LOGGED_IN_COOKIE]).'; '.AUTH_COOKIE.'='.rawurlencode($_COOKIE[AUTH_COOKIE]),
        'restNonce'=>wp_create_nonce('wp_rest'), 'setupNonce'=>wp_create_nonce('oj_platform_setup'), 'shareNonce'=>$m[1] ?? '',
        'platform'=>OJ_PLATFORM_VERSION, 'teaching'=>TEACHING_TOOLS_VERSION], JSON_THROW_ON_ERROR);
}

