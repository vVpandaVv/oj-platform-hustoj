<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\Kernel\Boot\Kernel;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus,UserProfileRepository};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Kernel\Setup\SetupCoordinator;
use CodingPanda\OjPlatform\Kernel\WordPress\{WordPressHookRegistrar,WordPressErrorReporter};
$dir=realpath((string)getenv('AUDIT_DIR'));
if(PHP_SAPI!=='cli'||!$dir||!str_starts_with(basename($dir),'oj-ux-c-workbars-'))exit(2);
$_SERVER['HTTP_HOST']='127.0.0.1:'.getenv('AUDIT_HTTP');$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
require $dir.'/wordpress/wp-load.php';
if(DB_NAME!=='ux_c_fixture'||realpath($wpdb->get_var('SELECT @@datadir'))!==realpath($dir.'/db'))exit(2);
wp_set_current_user(1);
if($argv[1]==='activate'){
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    foreach(['oj-logic-lab','oj-os-lab','oj-network-lab'] as $slug){$r=activate_plugin("$slug/$slug.php");if(is_wp_error($r))throw new RuntimeException($r->get_error_message());}
    return;
}
$c=(new CompositionRoot(PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE,OJ_PLATFORM_VERSION,'6.6','8.3'),new WordPressHookRegistrar(),new WordPressErrorReporter()))->build();
$c->get(Kernel::class)->boot();
$setup=$c->get(SetupCoordinator::class);$setup->run();
if(!$setup->inspect()->allowsRuntime())throw new RuntimeException('Core setup failed');
$profiles=$c->get(UserProfileRepository::class);
$actors=[];
foreach(['teacher','student','restricted'] as $role){
    $id=wp_insert_user(['user_login'=>'bars_'.$role,'user_pass'=>wp_generate_password(32),'role'=>'subscriber']);
    if(is_wp_error($id))throw new RuntimeException('Fixture actor');
    $user=new WP_User($id);
    if($role==='teacher')$user->add_cap('oj_access_console');
    foreach(['oj_logic_lab_learn','oj_network_lab_learn','oj_os_lab_learn','oj_network_lab_teach','oj_os_lab_teach'] as $cap){
        if($role==='teacher'||($role==='student'&&str_ends_with($cap,'_learn')))$user->add_cap(AddonCapabilityKeyV1::wordpress($cap));
    }
    $profile=new UserProfile($id,null,null,AccessStatus::Active,false);
    if($profiles->find($id))$profiles->save($profile);else $profiles->create($profile);
    $exp=time()+1800;$actors[$role]=[LOGGED_IN_COOKIE=>rawurlencode(wp_generate_auth_cookie($id,$exp,'logged_in',WP_Session_Tokens::get_instance($id)->create($exp)))];
}
echo json_encode($actors,JSON_THROW_ON_ERROR);
