<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog;
use CodingPanda\OjPlatform\Kernel\Boot\Kernel;
use CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Kernel\Setup\SetupCoordinator;
use CodingPanda\OjPlatform\Kernel\WordPress\{WordPressHookRegistrar,WordPressErrorReporter};
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
$d=realpath((string)getenv('AUDIT_DIR'));
if(PHP_SAPI!=='cli'||!$d||!str_starts_with(basename($d),'oj-ux-c-providers-'))exit(2);
$_SERVER['HTTP_HOST']='127.0.0.1:'.getenv('AUDIT_HTTP');
$_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
// CLI inspection owns its single kernel; the HTTP server uses the normal bootstrap.
$GLOBALS['wp_filter']['plugins_loaded'][0][]=['accepted_args'=>0,'function'=>static function():void {
    foreach($GLOBALS['wp_filter']['plugins_loaded']->callbacks[1]??[] as $row){
        $f=$row['function'];
        if($f instanceof Closure && str_ends_with(str_replace('\\','/',(new ReflectionFunction($f))->getFileName()),'/src/Kernel/Bootstrap.php'))
            remove_action('plugins_loaded',$f,1);
    }
}];
require $d.'/wordpress/wp-load.php';
if(DB_NAME!=='ux_c_fixture'||realpath($wpdb->get_var('SELECT @@datadir'))!==realpath($d.'/db'))exit(2);
wp_set_current_user(1);
$c=(new CompositionRoot(PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE,OJ_PLATFORM_VERSION,'6.6','8.3'),new WordPressHookRegistrar(),new WordPressErrorReporter()))->build();
$c->get(Kernel::class)->boot();
$setup=$c->get(SetupCoordinator::class);
if(!$setup->inspect()->allowsRuntime())$setup->run();
if(!$setup->inspect()->allowsRuntime())throw new RuntimeException('Isolated setup did not complete');
$admin=new WP_User(1);
$student=get_user_by('login','fp_member');
if(!$student){$student=new WP_User(wp_insert_user(['user_login'=>'control_member','user_pass'=>wp_generate_password(32),'role'=>'subscriber']));}
foreach([$admin,$student] as $u)$wpdb->replace('user_profiles',['user_id'=>$u->ID,'birth_date'=>'2000-01-01','access_status'=>'active']);
$paths=[];$unbound=[];
foreach($c->get(AcceptedAddonCatalog::class)->accepted() as $slug=>$entry){
    $manifest=$entry->manifest(); if(!$manifest)continue;
    foreach($manifest->capabilities() as $cap)$admin->add_cap(AddonCapabilityKeyV1::wordpress($cap->key()));
    foreach(['publicPages'=>'student','consolePages'=>'teacher'] as $method=>$role)foreach($manifest->$method() as $p){
        if(str_contains($p->path(),'{')){$unbound[$slug][]=$p->path();continue;}
        $paths[]=[$slug,$role,$p->path()];
    }
}
$core=getenv('CONTROL_MODE')==='judge0'?'oj-platform-judge0':'oj-platform';
foreach(['/oj-console/groups/1/gradebook','/oj-console/classes/1/edit','/oj-console/classes/1/progress','/oj-console/problems/new','/oj-console/settings/migration','/oj-console/groups','/oj-console/classes'] as $p)$paths[]=[$core,'teacher',$p];
foreach(['/dashboard','/problems','/classes/1','/groups','/submissions'] as $p)$paths[]=[$core,'student',$p];
$load=static fn(string $file):array=>require $file;
$sets=[$core=>$load(dirname(OJ_PLATFORM_FILE).'/config/routes.php')];
if(is_file(WP_PLUGIN_DIR.'/oj-research/config/platform.php')){
    $sets['oj-research']=$load(WP_PLUGIN_DIR.'/oj-research/config/platform.php')['routes'];
}
foreach($sets as $slug=>$routes)foreach($routes as $r){
    if($r['response_type']!=='html')continue;
    if(str_contains($r['path'],'{')){$unbound[$slug][]=$r['path'];continue;}
    $path=[$slug,$r['area']==='console'?'teacher':'student',$r['path']];
    if(!in_array($path,$paths,true))$paths[]=$path;
}
$cookies=[];$exp=time()+3600;
foreach(['teacher'=>1,'student'=>$student->ID] as $role=>$id)$cookies[$role]=[LOGGED_IN_COOKIE=>wp_generate_auth_cookie($id,$exp,'logged_in',WP_Session_Tokens::get_instance($id)->create($exp))];
echo wp_json_encode(compact('paths','unbound','cookies'),JSON_THROW_ON_ERROR);
