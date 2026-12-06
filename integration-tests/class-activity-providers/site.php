<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog;
use CodingPanda\OjPlatform\Kernel\Boot\Kernel;
use CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Kernel\Setup\SetupCoordinator;
use CodingPanda\OjPlatform\Kernel\WordPress\{WordPressHookRegistrar, WordPressErrorReporter};
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\Modules\Groups\Application\{GroupSaveCommand,GroupService};
use CodingPanda\OjPlatform\Modules\Classes\Application\{ClassSaveCommand,ClassService,ClassWorkspace};

$dir=realpath((string)getenv('AUDIT_DIR'));
if (PHP_SAPI!=='cli'||!$dir||!str_starts_with(basename($dir),'oj-ux-c-providers-')) exit(2);
$_SERVER['HTTP_HOST']='127.0.0.1:'.getenv('AUDIT_HTTP');
$_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/';
if ($argv[1]!=='activate') {
    // One kernel for this CLI process; HTTP requests use the original WP bootstrap.
    $GLOBALS['wp_filter']['plugins_loaded'][0][]=['accepted_args'=>0,'function'=>static function():void {
        foreach($GLOBALS['wp_filter']['plugins_loaded']->callbacks[1]??[] as $row){
            $f=$row['function'];
            if($f instanceof Closure && str_ends_with(str_replace('\\','/',(new ReflectionFunction($f))->getFileName()),'/oj-platform/src/Kernel/Bootstrap.php')){
                remove_action('plugins_loaded',$f,1);
            }
        }
    }];
}
require $dir.'/wordpress/wp-load.php';
if (realpath((string)$wpdb->get_var('SELECT @@datadir'))!==realpath($dir.'/db')||DB_NAME!=='ux_c_fixture') exit(2);
set_exception_handler(static function(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());exit(1);});
require_once ABSPATH.'wp-admin/includes/plugin.php';
add_filter('wp_die_handler',static fn()=>static function($m):never {throw new RuntimeException(wp_strip_all_tags(is_wp_error($m)?$m->get_error_message():(string)$m));});
add_filter('pre_wp_mail','__return_true');
wp_set_current_user(1);
if ($argv[1]==='activate') {
    $fail=[];
    foreach(json_decode(getenv('F_ENTRIES'),true) as $file){
        try{$v=activate_plugin($file);if(is_wp_error($v))throw new RuntimeException($v->get_error_message());}
        catch(Throwable $e){$fail[$file]=$e->getMessage();}
    }
    file_put_contents(getenv('F_EVIDENCE').'/activation.json',wp_json_encode(['active'=>get_option('active_plugins'),'failures'=>$fail],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n");
    return;
}
$c=(new CompositionRoot(PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE,OJ_PLATFORM_VERSION,'6.6','8.3'),new WordPressHookRegistrar(),new WordPressErrorReporter()))->build();
$c->get(Kernel::class)->boot();
$setup=$c->get(SetupCoordinator::class);
if(!$setup->inspect()->allowsRuntime())$setup->run();
if(!$setup->inspect()->allowsRuntime())throw new RuntimeException('Setup not ready');
$caps=[]; $providers=[];
foreach($c->get(AcceptedAddonCatalog::class)->accepted() as $slug=>$entry){
    $m=$entry->manifest(); if(!$m?->learningWorkspace())continue;
    $providers[]=$slug;
    foreach($m->capabilities() as $cap) $caps[]=$cap->key();
}
$all=$c->get(AcceptedAddonCatalog::class)->all();
if(count($providers)<14)throw new RuntimeException('Provider count: '.implode(',',$providers).' Catalog: '.json_encode(array_map(fn($e)=>[$e->status(),$e->code()],$all)));
require __DIR__.'/arena.php';
if(in_array($argv[1],['arena-before','arena-after'],true)){
    arenaProbe($argv[1],$c->get(GroupService::class));
    return;
}
$roles=[];$cookies=[];
foreach(['teacher','member','group_peer','class_only','linked_only','outsider'] as $role){
    $id=wp_insert_user(['user_login'=>'fp_'.$role,'user_pass'=>wp_generate_password(32),'role'=>'subscriber']);
    if(is_wp_error($id))throw new RuntimeException('Fixture user');
    $roles[$role]=$id; $u=new WP_User($id);
    foreach($caps as $key){
        if($role==='teacher'||preg_match('/_(?:learn|play|join|use|submit|participate|view_self|view)$/D',$key)){
            if($role!=='teacher' && $key==='focus_tracker_view')continue;
            $u->add_cap(AddonCapabilityKeyV1::wordpress($key));
        }
    }
    if($role==='teacher')foreach(['oj_access_console','oj_create_classes','oj_manage_own_groups'] as $cap)$u->add_cap($cap);
    $wpdb->replace('user_profiles',['user_id'=>$id,'birth_date'=>'2000-01-01','access_status'=>'active']);
    $exp=time()+3600;$cookies[$role]=[LOGGED_IN_COOKIE=>wp_generate_auth_cookie($id,$exp,'logged_in',WP_Session_Tokens::get_instance($id)->create($exp))];
}
$groups=$c->get(GroupService::class);
$gid=$groups->save(1,new GroupSaveCommand(0,'F group','f-group','','private','manual',true,null,'normal',null));
$teacher=$roles['teacher']; $groups->manager(1,$gid,$teacher,true);$groups->membership(1,$gid,'add',$roles['member']);
$groups->membership(1,$gid,'add',$roles['group_peer']);
$groups->membership(1,$gid,'add',$roles['linked_only']);
$classes=$c->get(ClassService::class);$workspace=$c->get(ClassWorkspace::class);
wp_set_current_user($teacher);
$cmd=new ClassSaveCommand(0,'F provider classroom','f-provider-class','','public','private',true,null,null,null,null,[],[$gid],[]);
$cid=$classes->save($teacher,$cmd);
foreach(['member','group_peer','class_only'] as $r){
    wp_set_current_user($teacher);$classes->membership($teacher,$cid,'invite',$roles[$r]);
    wp_set_current_user($roles[$r]);$classes->membership($roles[$r],$cid,'accept',$roles[$r]);
}
wp_set_current_user($teacher);
$seeds=[];require __DIR__.'/sources.php';
$class=$classes->findManaged($cid,$teacher);
$pick=$workspace->materials($class,$teacher,true);
$rows=[];$blocks=[];
foreach($providers as $slug){
    $page=$pick->pickerPage($slug,1);
    $items=$page['choices']; $chosen=null;
    foreach($items as $it)if(str_starts_with($it['title'],'F ')){ $chosen=$it;break; }
    if(isset($preferred[$slug])){
        for($n=1;$n<=6;$n++){
            $window=$n===1?$page:$pick->pickerPage($slug,$n);
            foreach($window['choices'] as $it)if($it['ref']===$preferred[$slug]){$chosen=$it;break 2;}
            if(empty($window['next_page']))break;
        }
    }
    if($slug==='edu-games' && !$chosen){
        for($n=2;$n<=4 && !empty($page['next_page']) && !$chosen;$n++){
            $page=$pick->pickerPage($slug,$n);
            foreach($page['choices'] as $it)if($it['title']==='F typing'){ $chosen=$it;break; }
        }
    }
    $chosen??=$items[0]??null;
    $rows[$slug]=['status'=>$page['status'],'choices'=>count($items),'ref'=>$chosen['ref']??null,'actors'=>[]];
    if(!$chosen)continue;
    $resolved=$pick->resolve($slug,$chosen['ref']);
    if(!$resolved)continue;
    $blocks[]=['type'=>'activity','title'=>'F '.$slug,'items'=>[['provider'=>$slug,'ref'=>$chosen['ref']]]];
    foreach($roles as $role=>$actor){
        wp_set_current_user($actor);
        try{$item=$workspace->materials($class,$actor,$role==='teacher')->resolve($slug,$chosen['ref']);}
        catch(DomainException){$item=null;}
        $rows[$slug]['actors'][$role]=$item?['title'=>$item['title'],'url'=>preg_replace('/([?&]lab_ticket=)[^&#]+/','$1REDACTED',$item['url'])]:null;
    }
    wp_set_current_user($teacher);
}
$cmd=new ClassSaveCommand($cid,'F provider classroom','f-provider-class','','public','private',true,null,null,null,null,[],[$gid],[]);
$classes->save($teacher,$workspace->prepareBlocks($cmd,$teacher,$class->workspaceRevision(),wp_json_encode($blocks)));
$cmd=new ClassSaveCommand(0,'F group classroom','f-group-class','','group_only','private',true,null,null,null,null,[],[$gid],[]);
$gc=$classes->save($teacher,$cmd);
$gclass=$classes->findManaged($gc,$teacher);
$cmd=new ClassSaveCommand($gc,'F group classroom','f-group-class','','group_only','private',true,null,null,null,null,[],[$gid],[]);
$classes->save($teacher,$workspace->prepareBlocks($cmd,$teacher,$gclass->workspaceRevision(),wp_json_encode($blocks)));
$results=['class'=>$cid,'groupOnlyClass'=>$gc,'group'=>$gid,'sources'=>$seeds,'providers'=>$rows];
file_put_contents(getenv('F_EVIDENCE').'/resolution.json',json_encode($results,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");
echo json_encode(['cookies'=>$cookies,'class'=>$cid,'groupOnlyClass'=>$gc]);
