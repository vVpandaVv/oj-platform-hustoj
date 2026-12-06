<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
$work=realpath(getenv('OCL_PLATFORM_TEST_WORK'));
if (!$work || !str_starts_with(basename($work),'ocl-platform-acceptance-')) { throw new RuntimeException('Private runner work directory required'); }
$password=getenv('OCL_PLATFORM_TEST_PASSWORD');
if (!preg_match('/^[a-f0-9]{48}$/D',$password)) { throw new RuntimeException('Generated private test credentials required'); }
$report=['date'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Seoul')))->format('Y-m-d'),'passed'=>false,'scope'=>'Isolated real WordPress, MariaDB, full OJ Platform kernel/setup and real class/group/permission services; no gateway fixture or production access. New project assignments target groups; includes legacy class assignment and retarget checks','checks'=>[],'limitations'=>['CLI invokes real WordPress authentication/REST dispatch; no browser cookie, proxy, login-page or cross-browser acceptance.','Local OJ Platform version may differ from the deployed platform; the exact version is recorded.']];
$stage='database';
register_shutdown_function(static function()use(&$report,&$stage):void {
 $last=error_get_last();if($last && in_array($last['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true)){$report['error']=['stage'=>$stage,'type'=>'fatal','message'=>$last['message']];}
 file_put_contents(getenv('OCL_PLATFORM_TEST_REPORT'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
});
set_exception_handler(static function(Throwable $error)use(&$report,&$stage):void {$report['error']=['stage'=>$stage,'type'=>get_class($error),'message'=>$error->getMessage()];fwrite(STDERR,'Acceptance failed at '.$stage.': '.$error->getMessage().PHP_EOL);exit(1);});
function accept(bool $ok,string $label):void {global $report;if(!$ok){throw new RuntimeException($label);} $report['checks'][]=$label;}
$dbName='ocl_platform_test_'.gmdate('YmdHis').'_'.bin2hex(random_bytes(3));
$db=new mysqli('127.0.0.1','root',$password,'',33388);$db->query('CREATE DATABASE '.$dbName.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$db->close();
define('ABSPATH',rtrim(getenv('OCL_PLATFORM_TEST_WP'),'/\\').'/');
define('DB_NAME',$dbName);define('DB_HOST','127.0.0.1:33388');define('DB_USER','root');define('DB_PASSWORD',$password);define('DB_CHARSET','utf8mb4');define('DB_COLLATE','');
define('WP_CONTENT_DIR',$work.'/content');mkdir(WP_CONTENT_DIR,0700,true);
define('WP_PLUGIN_DIR',dirname(getenv('OCL_PLATFORM_TEST_PLUGIN')));
define('WP_INSTALLING',true);define('WP_DEBUG',false);define('DISABLE_WP_CRON',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('WP_HOME','http://127.0.0.1:33389');define('WP_SITEURL',WP_HOME);
foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $key){define($key,bin2hex(random_bytes(32)));}
$table_prefix='oclpa_';$_SERVER['HTTP_HOST']='127.0.0.1:33389';$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REQUEST_URI']='/';
$stage='wordpress';require ABSPATH.'wp-settings.php';require_once ABSPATH.'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail',static fn()=>false);
$adminPassword=bin2hex(random_bytes(16));wp_install('Disposable Platform Acceptance','acceptance_admin','admin@example.invalid',false,'',$adminPassword);wp_set_current_user(1);
$report['wordpress']=$wp_version;$report['php']=PHP_VERSION;$report['db']=$wpdb->db_version();
$stage='platform-kernel';$platform=getenv('OCL_PLATFORM_TEST_ROOT');require $platform.'/oj-platform.php';require getenv('OCL_PLATFORM_TEST_PLUGIN').'/oj-code-lab.php';
$report['platform']=OJ_PLATFORM_VERSION;$report['plugin']=OJ_CODE_LAB_VERSION;
$report['tested_php_sha256']=[];
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(getenv('OCL_PLATFORM_TEST_PLUGIN'),FilesystemIterator::SKIP_DOTS)) as $f){if($f->isFile()&&$f->getExtension()==='php'&&!str_contains(str_replace('\\','/',$f->getPathname()),'/tests/')&&!str_contains(str_replace('\\','/',$f->getPathname()),'/scripts/')){$report['tested_php_sha256'][str_replace('\\','/',substr($f->getPathname(),strlen(getenv('OCL_PLATFORM_TEST_PLUGIN'))+1))]=hash_file('sha256',$f->getPathname());}}
$environment=\CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment::fromPluginFile(OJ_PLATFORM_FILE,OJ_PLATFORM_VERSION,'6.6','8.1');
$root=new \CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot($environment,new \CodingPanda\OjPlatform\Kernel\WordPress\WordPressHookRegistrar(),new \CodingPanda\OjPlatform\Kernel\WordPress\WordPressErrorReporter());
$container=$root->build();$boot=$container->get(\CodingPanda\OjPlatform\Kernel\Boot\Kernel::class)->boot();
$catalog=$container->get(\CodingPanda\OjPlatform\Kernel\Addon\AcceptedAddonCatalog::class);
accept($catalog->find('oj-code-lab')?->isAccepted()===true,'full platform kernel accepts real Code Lab manifest');
accept(\OjCodeLab\Addon\Runtime_Bridge::contexts() instanceof \CodingPanda\OjPlatform\Kernel\Addon\RealAddonContextGateway,'runtime bridge receives actual Platform context gateway');
$stage='platform-setup';$setup=$container->get(\CodingPanda\OjPlatform\Kernel\Setup\SetupCoordinator::class);$setup->run();
accept($setup->inspect()->allowsRuntime(),'real SetupCoordinator installs all platform tables and permits runtime');
$report['platform_tables']=$setup->inspect()->targetTableCount();
oj_code_lab_activate();
$stage='normal-platform-bootstrap';do_action('plugins_loaded');
accept(has_action('admin_post_oj_class_membership_command')!==false,'normal platform boot registers real classroom management action');
accept(has_action('admin_post_oj_group_add_member')!==false,'normal platform boot registers real group management action');

$stage='real-auth-and-role-setup';
$users=$container->get(\CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway::class);
$roles=$container->get(\CodingPanda\OjPlatform\Modules\Auth\Application\UserRoleService::class);
$assignments=new \CodingPanda\OjPlatform\Modules\Permission\Infrastructure\WordPress\WordPressAddonCapabilityAssignmentGateway();
$identities=[];$passwords=[];
foreach(['learner_a','learner_b','teacher_a','teacher_b','operator'] as $login){$passwords[$login]=bin2hex(random_bytes(16));$identities[$login]=$users->createUser($login,$login.'@example.invalid',$passwords[$login],$login,'subscriber')->userId();}
$profiles=$container->get(\CodingPanda\OjPlatform\Modules\Auth\Contract\UserProfileRepository::class);
foreach($identities as $id){
 $profiles->create(new \CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile($id,null,null,\CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus::Active,false));
 accept($profiles->find($id)?->accessStatus()===\CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus::Active,'disposable account has a real active platform profile before exercising protected assessment APIs');
}
[$learnerA,$learnerB,$teacherA,$teacherB,$operator]=array_values($identities);
$roles->assign(1,$teacherA,['oj_group_manager']);$roles->assign(1,$teacherB,['oj_group_manager']);$roles->assign(1,$operator,['oj_settings_manager','oj_class_manager']);
accept(in_array('oj_group_manager',$users->findById($teacherA)->roles(),true),'real UserRoleService persists educator role assignment');
accept($users->verifyCredentials('teacher_a','wrong-password')===null,'real WordPress authentication rejects wrong credentials');
accept($users->verifyCredentials('teacher_a',$passwords['teacher_a'])?->userId()===$teacherA,'real Platform user gateway authenticates a disposable teacher');
$users->establishSession($teacherA,false);accept(get_current_user_id()===$teacherA,'real Platform gateway establishes WordPress user session');
function as_actor(int $id):void {wp_set_current_user(0);if($id){clean_user_cache($id);}wp_set_current_user($id);}
function api(string $method,string $path,array $params=[]):WP_REST_Response {$r=new WP_REST_Request($method,'/oj-code-lab/v1'.$path);if($method==='GET'){$r->set_query_params($params);}else{$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($params));}return rest_do_request($r);}
function context_path(string $type,int $id,?int $learner=null):string {return '/contexts/'.$type.'/'.rawurlencode($type.':'.$id).'/notebooks'.($learner!==null?'/'.$learner:'');}
$use=\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_use');
$review=\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_review');
$settings=\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_settings');
as_actor(1);accept(api('GET','/contexts')->get_status()===403,'WordPress administrator is not automatically granted addon review');
as_actor($learnerA);accept(api('GET','/notebook')->get_status()===403,'subscriber cannot use addon before explicit role grant');
$assignments->grantToRole('subscriber',$use);$assignments->grantToRole('oj_group_manager',$review);$assignments->grantToRole('oj_settings_manager',$settings);
$container->get(\CodingPanda\OjPlatform\Modules\Permission\Application\PermissionInstaller::class)->synchronizeRoles();
accept(in_array('subscriber',$assignments->rolesGrantedTo($use),true)&&in_array('oj_group_manager',$assignments->rolesGrantedTo($review),true),'real role synchronization preserves explicit addon grants');
$stage='real-class-and-group-storage';
$classes=$container->get(\CodingPanda\OjPlatform\Modules\Classes\Application\ClassService::class);$groups=$container->get(\CodingPanda\OjPlatform\Modules\Groups\Application\GroupService::class);
function class_command(int $id,string $label,array $instructors):\CodingPanda\OjPlatform\Modules\Classes\Application\ClassSaveCommand {return new \CodingPanda\OjPlatform\Modules\Classes\Application\ClassSaveCommand($id,$label,strtolower(str_replace(' ','-',$label)),'','private','private',true,null,null,null,null,$instructors,[],[]);}
$classA=$classes->save(1,class_command(0,'Acceptance A',[$teacherA]));$classB=$classes->save(1,class_command(0,'Acceptance B',[$teacherB]));
$classes->membership(1,$classA,'approve',$learnerA);$classes->membership(1,$classB,'approve',$learnerB);
accept($classes->activeLearnerUserIds($classA)===[$learnerA]&&$classes->activeLearnerUserIds($classB)===[$learnerB],'real class services persist isolated classroom memberships');
function group_command(string $label):\CodingPanda\OjPlatform\Modules\Groups\Application\GroupSaveCommand {return new \CodingPanda\OjPlatform\Modules\Groups\Application\GroupSaveCommand(0,$label,strtolower(str_replace(' ','-',$label)),'','private','manual',true,null,'normal',null);}
$groupA=$groups->save(1,group_command('Acceptance Group A'));$groupB=$groups->save(1,group_command('Acceptance Group B'));
$groups->manager(1,$groupA,$teacherA,true);$groups->manager(1,$groupB,$teacherB,true);$groups->membership(1,$groupA,'add',$learnerA);$groups->membership(1,$groupB,'add',$learnerB);
accept($groups->activeLearnerUserIds($groupA)===[$learnerA]&&$groups->activeLearnerUserIds($groupB)===[$learnerB],'real group services persist isolated group memberships');
$stage='learner-and-educator-rest';
$noteA="  학습 메모\n<script>문자 그대로</script> & 한글  ";
$cellsA=[['id'=>'a','code'=>'print("learner A")','outputs'=>[]],['id'=>'note-a','type'=>'text','code'=>$noteA,'outputs'=>[]]];$cellsB=[['id'=>'b','code'=>'print("learner B")','outputs'=>[]]];
as_actor($learnerA);accept(api('PUT','/notebook',['formatVersion'=>2,'revision'=>0,'cells'=>$cellsA,'user_id'=>$learnerB])->get_status()===200,'learner A saves own notebook through real REST');
as_actor($learnerB);accept(api('GET','/notebook')->get_data()['cells']===[],'forged save target does not write learner B notebook');
accept(api('PUT','/notebook',['formatVersion'=>2,'revision'=>0,'cells'=>$cellsB])->get_status()===200,'learner B saves an independent notebook');
as_actor($learnerA);accept(api('GET','/notebook')->get_data()['cells'][0]['code']===$cellsA[0]['code'],'learner notebook read remains isolated by authenticated user');
accept(api('GET',context_path('class',$classA))->get_status()===403,'learner cannot access teacher roster despite class membership');
as_actor($teacherA);$a=api('GET',context_path('class',$classA));accept($a->get_status()===200&&array_column($a->get_data()['rows'],'userId')===[$learnerA],'assigned teacher receives only own class learner summary');
accept(api('GET',context_path('class',$classA,$learnerA))->get_status()===200,'assigned teacher reads own learner notebook through actual context gateway');
$teacherBook=api('GET',context_path('class',$classA,$learnerA))->get_data();accept($teacherBook['cells'][1]['type']==='text' && $teacherBook['cells'][1]['code']===$noteA && $teacherBook['cells'][1]['outputs']===[],'real assigned teacher reads mixed text type and literal body');
accept(api('GET',context_path('class',$classB))->get_status()===403,'teacher is denied another actual class');
accept(api('GET',context_path('class',$classA,$learnerB))->get_status()===403,'teacher cannot forge learner ID from another class');
accept(api('GET',context_path('group',$groupA,$learnerA))->get_status()===200,'assigned group manager reads current member notebook');
accept(api('GET',context_path('group',$groupB))->get_status()===403,'group manager is denied unrelated group');
$contexts=api('GET','/contexts')->get_data();
accept(count($contexts)===2,'actual teaching context list contains only assigned class and group');
$stage='project-assignments';
// 1.5.0 project assignments on the real Context Gateway, schema 3 tables and REST dispatch.
$projectsCap=\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_projects');
$report['project_capability_default_roles']=array_values(array_filter(array_keys(wp_roles()->roles),static fn($role)=>!empty(get_role($role)->capabilities[$projectsCap])));
accept(!in_array('oj_group_manager',$report['project_capability_default_roles'],true),'activation grants no project capability to teacher roles (D-012)');
accept((string)get_option('oj_code_lab_db_version')==='5'&&\OjCodeLab\Database\Installer::tables_exist(),'real installer creates schema 5 project tables');
$assignments->grantToRole('oj_group_manager',$projectsCap);$container->get(\CodingPanda\OjPlatform\Modules\Permission\Application\PermissionInstaller::class)->synchronizeRoles();
as_actor($learnerA);accept(api('GET','/projects',['view'=>'templates'])->get_status()===403,'learner cannot open project templates');
as_actor($teacherA);$templates=api('GET','/projects',['view'=>'templates']);
accept($templates->get_status()===200&&count(array_filter($templates->get_data()['items'],static fn($t)=>$t['visibility']==='sample'))===3,'teacher sees the three bundled sample templates');
$quiz=array_values(array_filter($templates->get_data()['items'],static fn($t)=>$t['title']==='퀴즈 프로그램'))[0];
accept(api('GET','/projects/'.$quiz['id'])->get_data()['assignableGroups']===$templates->get_data()['groups'],'direct template editor offers exactly the same authorized deployment groups as the list');
// New assignments target platform groups only.
$stage='group-only-assignment';
$projectTable=$wpdb->prefix.'oj_code_lab_projects';
$countAssignments=static function()use($wpdb,$projectTable):int{return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$projectTable} WHERE kind='assignment'");};
$tplData=$templates->get_data();
accept(array_column($tplData['groups'],'id')===['group:'.$groupA]&&array_unique(array_column($tplData['groups'],'type'))===['group'],'assign sheet choices from the real platform contain only the teacher group');
accept(in_array('class:'.$classA,array_column($tplData['contexts'],'id'),true)&&in_array('group:'.$groupA,array_column($tplData['contexts'],'id'),true),'reading contexts still list the managed class and group');
$before=$countAssignments();
$classTry=api('POST','/projects/'.$quiz['id'].'/assign',['contextType'=>'class','contextId'=>'class:'.$classA]);
accept($classTry->get_status()===400&&$classTry->as_error()->get_error_code()==='oj_code_lab_group_required'&&$countAssignments()===$before,'class target is refused with oj_code_lab_group_required and nothing is stored');
as_actor($teacherB);$classTryB=api('POST','/projects/'.$quiz['id'].'/assign',['contextType'=>'class','contextId'=>'class:'.$classB]);
accept($classTryB->get_status()===400&&$classTryB->as_error()->get_error_code()==='oj_code_lab_group_required','class target is refused even for the class own teacher');
accept(api('POST','/projects/'.$quiz['id'].'/assign',['contextType'=>'group','contextId'=>'group:'.$groupA])->get_status()===403&&$countAssignments()===$before,'teacher cannot assign to another teacher group');
as_actor($teacherA);$assigned=api('POST','/projects/'.$quiz['id'].'/assign',['contextType'=>'group','contextId'=>'group:'.$groupA,'settings'=>['maxSubmissions'=>2]]);
accept($assigned->get_status()===200&&$assigned->get_data()['context']===['type'=>'group','id'=>'group:'.$groupA,'label'=>'Acceptance Group A']&&$assigned->get_data()['legacyClassTarget']===false,'assigned teacher publishes a project to the real group');
$pid=$assigned->get_data()['id'];
as_actor($learnerA);$mine=api('GET','/my-projects');
if($mine->get_status()!==200||array_column($mine->get_data()['items']??[],'id')!==[$pid]){
 $candidates=\OjCodeLab\Projects\Project_Repository::published_contexts();
 $report['project_list_diagnostic']=['status'=>$mine->get_status(),'response'=>$mine->get_data(),'publication_available'=>\OjCodeLab\Addon\Runtime_Bridge::publication_available(),'candidate_contexts'=>$candidates,'learner_contexts'=>is_wp_error($candidates)?null:\OjCodeLab\Projects\Project_Access::learner_contexts($learnerA,$candidates)];
 $account=$container->get(\CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider::class)->current();
 $report['project_list_diagnostic']['account']=['actor'=>$account->identity()?->userId(),'profile'=>$account->profile()?->userId(),'active'=>$account->isActive(),'mustChangePassword'=>$account->mustChangePassword()];
 $contexts=[['source'=>'oj-code-lab','evaluation'=>$pid,'assignment'=>$pid,'student'=>$learnerA]];
 try{$runtime=(new ReflectionProperty(\OjCodeLab\Addon\Runtime_Bridge::class,'runtime'))->getValue();$runtime->assessmentWorkflow()->publishedResults($learnerA,$contexts);}
 catch(Throwable $error){$report['project_list_diagnostic']['gateway_error']=['class'=>get_class($error),'message'=>$error->getMessage(),'trace'=>array_map(static fn($frame)=>array_intersect_key($frame,array_flip(['file','line','class','function'])),array_slice($error->getTrace(),0,3))];}
}
accept($mine->get_status()===200&&array_column($mine->get_data()['items'],'id')===[$pid],'group member sees the project through real learning contexts');
as_actor($learnerB);accept(api('GET','/my-projects')->get_data()['items']===[]&&api('GET','/my-projects/'.$pid)->get_status()===403,'learner outside the group neither lists nor opens the project');
as_actor($learnerA);$open=api('GET','/my-projects/'.$pid)->get_data();
accept($open['revision']===0&&$open['formatVersion']===3,'member opens a fresh format 3 project notebook');
$cells=$open['cells'];$lockedAt=array_search(true,array_column($cells,'locked'),true);$tampered=$cells;$tampered[$lockedAt]['code']='print("skip")';
accept(api('PUT','/my-projects/'.$pid,['formatVersion'=>3,'revision'=>0,'cells'=>$tampered])->get_status()===409,'real REST rejects a changed locked cell');
$cells[1]['code'].="\nquiz.append({'question': 'q', 'answer': 'a'})\n";
$saved=api('PUT','/my-projects/'.$pid,['formatVersion'=>3,'revision'=>0,'cells'=>$cells,'checklist'=>['k1'=>true]]);
accept($saved->get_status()===200&&$saved->get_data()['revision']===1,'member saves the project notebook on the shared read/save path');
$answers=['q-hard'=>'반복문','q-solve'=>'힌트를 봤다'];
$submitted=api('POST','/my-projects/'.$pid.'/submissions',['revision'=>1,'reflection'=>$answers]);
accept($submitted->get_status()===200&&$submitted->get_data()['submission']['attemptNo']===1,'member submits inside a real MariaDB transaction');
accept(api('POST','/my-projects/'.$pid.'/submissions',['revision'=>1,'reflection'=>$answers])->get_status()===409,'unchanged code cannot be resubmitted');
as_actor($teacherB);accept(api('GET','/projects/'.$pid.'/learners')->get_status()===403,'other teacher cannot read the project roster');
as_actor($teacherA);$roster=api('GET','/projects/'.$pid.'/learners');
accept($roster->get_status()===200&&$roster->get_data()['rows'][0]['userId']===$learnerA&&$roster->get_data()['rows'][0]['state']==='submitted','assigned teacher sees the submitted state in the real roster');
$detail=api('GET','/projects/'.$pid.'/learners/'.$learnerA)->get_data();
accept(is_array($detail['submissions'][0]['snapshot'])&&$detail['canEvaluate']===true,'assigned teacher reads the submission snapshot');
$levels=[];foreach($assigned->get_data()['rubric']['criteria'] as $criterion){$levels[$criterion['id']]=0;}
$sid=$detail['submissions'][0]['id'];
as_actor($teacherB);accept(api('PUT','/projects/'.$pid.'/submissions/'.$sid.'/grade',['grade'=>['levels'=>$levels],'release'=>true])->get_status()===403,'other teacher cannot grade');
as_actor($teacherA);accept(api('PUT','/projects/'.$pid.'/submissions/'.$sid.'/grade',['grade'=>['levels'=>$levels],'feedback'=>'좋아요','release'=>false])->get_status()===200,'teacher saves a private grade');
as_actor($learnerA);accept(api('GET','/my-projects/'.$pid)->get_data()['submissions'][0]['score']===null,'private grade stays hidden from the learner');
as_actor($teacherA);accept(api('PUT','/projects/'.$pid.'/submissions/'.$sid.'/grade',['grade'=>['levels'=>$levels],'feedback'=>'좋아요','release'=>true])->get_status()===200,'teacher releases the grade');
as_actor($learnerA);$released=api('GET','/my-projects/'.$pid)->get_data()['submissions'][0];
accept((float)$released['score']===100.0&&$released['feedback']==='좋아요','released grade and feedback reach the learner');
// 1.6.0 AI draft source on the real Context Gateway (AI Dashboard itself is not loaded here).
$aiRoot=dirname(getenv('OCL_PLATFORM_TEST_PLUGIN')).'/oj-ai-dashboard/src/ExternalAssessment/';
require_once $aiRoot.'Assessment_Profile.php';require_once $aiRoot.'Common_Assessment_Profile.php';
$aiSources=apply_filters('oj_ai_external_assessment_sources_v1',[]);$aiSource=$aiSources['oj-code-lab-project']??null;
accept(is_object($aiSource)&&'1.0'===$aiSource->version(),'AI draft source is registered on normal boot');
$aiEvidence=\OJAI\Dashboard\ExternalAssessment\Common_Assessment_Profile::snapshot($aiSource->snapshot('submission-'.$sid,$teacherA),'submission-'.$sid);
accept('submission-'.$sid===$aiEvidence['source_id']&&!str_contains(json_encode($aiEvidence,JSON_UNESCAPED_UNICODE),'learner_a'),'assigned teacher snapshot passes the real AI Dashboard validator without learner identity');
$aiDenied=0;foreach([$teacherB,$learnerA] as $aiActor){try{$aiSource->snapshot('submission-'.$sid,$aiActor);}catch(RuntimeException){$aiDenied++;}}
accept(2===$aiDenied,'AI draft source refuses other teachers and learners through the real context gateway');
as_actor($teacherA);$aiStatus=api('GET','/projects/'.$pid.'/submissions/'.$sid.'/ai');
accept(200===$aiStatus->get_status()&&false===$aiStatus->get_data()['installed'],'without AI Dashboard the AI route reports manual grading only');
// 1.7.0 execution check (teacher-browser re-run) and bulk actions on the real Context Gateway and MariaDB.
$stage='project-execution-check';
as_actor($teacherA);$copy=api('POST','/projects',['sourceId'=>$quiz['id']])->get_data();
$vCrit=$copy['rubric']['criteria'][1];$vN=count($vCrit['levels']);$vThresholds=[];for($i=0;$i<$vN;$i++){$vThresholds[]=$i===$vN-1?0:100-intdiv(100*$i,$vN);}
$vSettings=$copy['settings'];$vSettings['verification']=['mode'=>'browser','checks'=>"expect('문제 3개 이상', lambda: len(quiz) >= 3)",'datasets'=>[],'correctness'=>['criterionId'=>$vCrit['id'],'thresholds'=>$vThresholds]];
$vSettings['specialNotes']=['onClose'=>true,'writeDraft'=>true,'review'=>false,'gradeHints'=>true,'sources'=>['code','reflection'],'direction'=>'implementation'];
$updated=api('PUT','/projects/'.$copy['id'],['revision'=>$copy['revision'],'title'=>$copy['title'],'summary'=>'','brief'=>$copy['brief'],'starter'=>$copy['starter'],'solution'=>$copy['solution'],'rubric'=>$copy['rubric'],'settings'=>$vSettings]);
accept($updated->get_status()===200&&'browser'===$updated->get_data()['settings']['verification']['mode'],'teacher turns the execution check on in a copied template');
$vPid=api('POST','/projects/'.$copy['id'].'/assign',['contextType'=>'group','contextId'=>'group:'.$groupA])->get_data()['id'];
accept(api('POST','/projects/'.$copy['id'].'/design-review',['action'=>'status','revision'=>$updated->get_data()['revision']])->get_status()===409,'disabled design review is enforced before contacting an AI service');
accept(api('GET','/projects/'.$vPid)->get_data()['settings']['specialNotes']===$updated->get_data()['settings']['specialNotes'],'deployment inherits template review, score and student note defaults');
as_actor($learnerA);$vOpen=api('GET','/my-projects/'.$vPid)->get_data();
accept(isset($vOpen['project']['settings']['maxSubmissions'])&&!array_key_exists('specialNotes',$vOpen['project']['settings']),'teacher-only policy never enters learner settings');
accept(!str_contains(json_encode($vOpen,JSON_UNESCAPED_UNICODE),'문제 3개 이상'),'learner never receives the hidden check code');
$vCells=$vOpen['cells'];$vCells[1]['code'].="\n# 완성\n";
api('PUT','/my-projects/'.$vPid,['formatVersion'=>3,'revision'=>0,'cells'=>$vCells]);
$vSid=api('POST','/my-projects/'.$vPid.'/submissions',['revision'=>1,'reflection'=>$answers])->get_data()['submission']['id'];
as_actor($teacherB);accept(api('GET','/projects/'.$vPid.'/verification')->get_status()===403&&api('GET','/projects/'.$vPid.'/submissions/'.$vSid.'/snapshot')->get_status()===403,'other teacher can neither open the check queue nor read the snapshot');
as_actor($teacherA);$vQueue=api('GET','/projects/'.$vPid.'/verification')->get_data();
accept(array_column($vQueue['queue'],'id')===[$vSid],'assigned teacher receives the unchecked submission queue');
$vSnap=api('GET','/projects/'.$vPid.'/submissions/'.$vSid.'/snapshot')->get_data();
accept(api('PUT','/projects/'.$vPid.'/submissions/'.$vSid.'/check',['contentHash'=>str_repeat('0',64),'status'=>'done','result'=>[]])->get_status()===409,'a result for different content is refused');
$vSaved=api('PUT','/projects/'.$vPid.'/submissions/'.$vSid.'/check',['contentHash'=>$vSnap['contentHash'],'status'=>'done','result'=>['tests'=>[['name'=>'문제 3개 이상','passed'=>true,'points'=>1],['name'=>'공백','passed'=>false,'points'=>1]],'outputs'=>[],'runtime'=>'acceptance']]);
accept($vSaved->get_status()===200&&50.0===$vSaved->get_data()['summary']['rate']&&null!==$vSaved->get_data()['suggestion'],'check result is stored in MariaDB with a rule-based suggestion');
$stage='deployment-report';
$path='/projects/'.$vPid.'/report';
$draft=api('GET',$path.'/draft')->get_data()['evidence'];
accept(str_contains($draft,'# 완성')&&str_contains($draft,'반복문')&&str_contains($draft,'1/2 통과')&&!str_contains($draft,"expect("),'report extracts submitted code, reflection and verified checks, not hidden code');
accept(str_contains($draft,'평가 미확정 1명')&&str_contains($draft,'확정 점수 평균: 집계 대상 없음'),'pending submissions are not zero grades');
$body=['revision'=>0,'evidence'=>$draft,'observations'=>'교사 전용 관찰','nextSteps'=>'수정 계획'];
accept(api('PUT',$path,$body)->get_status()===200&&api('GET',$path)->get_data()['document']['observations']===$body['observations'],'server reopens the edited teacher report');
accept(api('PUT',$path,$body)->get_status()===409&&api('PUT',$path,['evidence'=>'x'])->get_status()===428,'stale and missing report versions refused');
accept(api('GET','/projects/'.$pid.'/report')->get_data()['document']===null,'another deployment of the same group has its own report');
$gradedReport=api('GET','/projects/'.$pid.'/report/draft')->get_data()['evidence'];
accept(str_contains($gradedReport,'확정 점수 평균: 100')&&str_contains($gradedReport,'확정 1명 · 평균'),'frozen rubric and confirmed marks used for criterion means');
as_actor($learnerA);
accept(api('GET',$path)->get_status()===403&&api('PUT',$path,$body)->get_status()===403&&!str_contains(wp_json_encode(api('GET','/my-projects/'.$vPid)->get_data(),JSON_UNESCAPED_UNICODE),'교사 전용 관찰'),'student cannot access teacher report or receive it with notebook');
as_actor($teacherB);
accept(api('GET',$path)->get_status()===403&&api('GET',$path.'/draft')->get_status()===403&&api('PUT',$path,$body)->get_status()===403,'other group teacher cannot read, fill or write the report');
as_actor($teacherA);
$regrade=['grade'=>['levels'=>array_fill_keys(array_keys($levels),1)],'feedback'=>'아직 비공개','release'=>false];
accept(api('PUT','/projects/'.$pid.'/submissions/'.$sid.'/grade',$regrade)->get_status()===200,'private regrade saved after publication');
as_actor($learnerA);
accept(api('GET','/my-projects/'.$pid)->get_data()['submissions'][0]['feedback']==='좋아요'&&(float)api('GET','/my-projects')->get_data()['items'][array_search($pid,array_column(api('GET','/my-projects')->get_data()['items'],'id'))]['score']===100.0,'previous public feedback and list score retained until republication');
as_actor($teacherA);
$stage='project-execution-check';
accept([]===api('GET','/projects/'.$vPid.'/verification')->get_data()['queue']&&'done'===api('GET','/projects/'.$vPid.'/learners')->get_data()['rows'][0]['checkStatus'],'checked submission leaves the queue and the roster shows its status');
$vApprove=api('POST','/projects/'.$vPid.'/bulk',['action'=>'approve','submissionIds'=>[$vSid]])->get_data();
accept(0===$vApprove['done']&&str_contains($vApprove['results'][0]['reason'],'제안이 없는 항목'),'without AI drafts bulk approval is skipped and names the missing criteria');
as_actor($teacherB);$vDenied=api('POST','/projects/'.$vPid.'/bulk',['action'=>'release','submissionIds'=>[$vSid]]);
accept(403===$vDenied->get_status()||'skipped'===($vDenied->get_data()['results'][0]['outcome']??''),'other teacher bulk action is refused');
// 1.11.0: an assignment stored for a class by 1.10.0 keeps working and can be retargeted to a group.
$stage='special-notes';
require __DIR__.'/special-note-acceptance.php';
$stage='deployment-report';
if (getenv('OCL_REPORT_BROWSER')==='1') { require __DIR__.'/report-browser-bridge.php'; }
$stage='note-resubmission';
$setPolicy($policy,null);
as_actor($learnerA);
$oldNotebook=api('GET','/my-projects/'.$vPid)->get_data();
$changedCells=$oldNotebook['cells']; $changedCells[1]['code'].="\n# 두 번째 제출\n";
$revision=api('PUT','/my-projects/'.$vPid,['formatVersion'=>3,'revision'=>$oldNotebook['revision'],'cells'=>$changedCells])->get_data()['revision'];
$second=api('POST','/my-projects/'.$vPid.'/submissions',['revision'=>$revision,'reflection'=>$answers])->get_data()['submission'];
as_actor($teacherA);$setPolicy($policy,'2001-01-01 10:00:00');
accept($second['attemptNo']===2&&$readNote()['status']==='ungraded'&&$appendix()===[],'new ungraded submission cannot inherit the previous student note');
api('PUT',$rootPath.'/submissions/'.$second['id'].'/grade',$gradeInput);
accept($readNote()['status']==='stale'&&$appendix()===[]&&str_contains(api('GET',$notePath,['prepare'=>'1'])->get_data()['text'],'두 번째 제출'),'new confirmed submission requires fresh teacher review');
$groups->membership(1,$groupA,'add',$learnerB);
accept(api('GET',$rootPath.'/learners/'.$learnerB.'/special-note')->get_data()['status']==='missing','new roster member without submission has no evidence draft');
$groups->membership(1,$groupA,'remove',$learnerB);
$stage='legacy-class-assignment';
// Seed exactly as 1.10.0 Project_Teacher_Controller::assign stored it (same Project_Repository::create
// payload, contextType class and the class label from the teaching context list).
$tplRow=\OjCodeLab\Projects\Project_Repository::find($quiz['id']);
$legacySettings=\OjCodeLab\Projects\Project_Schema::settings(array_merge($tplRow['settings'],[],['reflection'=>$tplRow['settings']['reflection']??null]));
$legacy=\OjCodeLab\Projects\Project_Repository::create(['kind'=>'assignment','sourceId'=>$tplRow['internalId'],'ownerUserId'=>$teacherA,'visibility'=>'private','status'=>'published',
 'contextType'=>'class','contextId'=>'class:'.$classA,'contextLabel'=>'Acceptance A',
 'title'=>$tplRow['title'],'summary'=>$tplRow['summary'],'brief'=>$tplRow['brief'],'starter'=>$tplRow['starter'],'rubric'=>$tplRow['rubric'],'solution'=>$tplRow['solution'],'settings'=>$legacySettings]);
accept(is_array($legacy)&&$legacy['context']['type']==='class','a class-targeted assignment is stored as 1.10.0 stored it');
$lid=$legacy['id'];
$legacyRow=$wpdb->get_row($wpdb->prepare("SELECT context_type,context_id,context_label FROM {$projectTable} WHERE uuid=%s",$lid),ARRAY_A);
accept($legacyRow===['context_type'=>'class','context_id'=>'class:'.$classA,'context_label'=>'Acceptance A'],'legacy row carries the 1.10.0 class columns in MariaDB');
as_actor($learnerA);accept(in_array($lid,array_column(api('GET','/my-projects')->get_data()['items'],'id'),true),'class member still lists the old class assignment');
$lOpen=api('GET','/my-projects/'.$lid);accept($lOpen->get_status()===200&&$lOpen->get_data()['revision']===0,'class member opens the old class assignment');
as_actor($learnerB);accept(api('GET','/my-projects/'.$lid)->get_status()===403,'learner outside the class cannot open the old class assignment');
as_actor($learnerA);$lCells=$lOpen->get_data()['cells'];$lCells[1]['code'].="\nquiz.append({'question': 'legacy', 'answer': 'ok'})\n";
accept(api('PUT','/my-projects/'.$lid,['formatVersion'=>3,'revision'=>0,'cells'=>$lCells])->get_status()===200,'class member saves the old class assignment');
$lSub=api('POST','/my-projects/'.$lid.'/submissions',['revision'=>1,'reflection'=>$answers]);
accept($lSub->get_status()===200&&$lSub->get_data()['submission']['attemptNo']===1,'class member submits the old class assignment');
$lSid=$lSub->get_data()['submission']['id'];
as_actor($teacherA);$lDetail=api('GET','/projects/'.$lid);
accept($lDetail->get_status()===200&&$lDetail->get_data()['legacyClassTarget']===true&&array_column($lDetail->get_data()['assignableGroups'],'id')===['group:'.$groupA],'teacher sees 이전 수업 대상 with only own groups as retarget choices');
$aList=api('GET','/projects',['view'=>'assignments'])->get_data()['items'];$flags=array_column($aList,'legacyClassTarget','id');
accept(($flags[$lid]??null)===true&&($flags[$pid]??null)===false,'assignment list marks only the class assignment as 이전 수업 대상');
$lRoster=api('GET','/projects/'.$lid.'/learners');
accept($lRoster->get_status()===200&&$lRoster->get_data()['rows'][0]['userId']===$learnerA&&$lRoster->get_data()['rows'][0]['state']==='submitted','class teacher reads the old assignment roster through the class context');
$lLevels=[];foreach($legacy['rubric']['criteria'] as $criterion){$lLevels[$criterion['id']]=0;}
accept(api('PUT','/projects/'.$lid.'/submissions/'.$lSid.'/grade',['grade'=>['levels'=>$lLevels],'feedback'=>'이전 수업','release'=>true])->get_status()===200,'class teacher grades and releases on the old class assignment');
as_actor($teacherB);accept(api('GET','/projects/'.$lid.'/learners')->get_status()===403,'other teacher cannot read the old class assignment roster');
$lBase=['title'=>$legacy['title'],'summary'=>'','settings'=>$legacy['settings']];
accept(api('PUT','/projects/'.$lid,$lBase+['revision'=>$legacy['revision'],'contextType'=>'group','contextId'=>'group:'.$groupB])->get_status()===403,'other teacher cannot retarget the old class assignment to own group');
as_actor($teacherA);
$r1=api('PUT','/projects/'.$lid,$lBase+['revision'=>$legacy['revision'],'contextType'=>'class','contextId'=>'class:'.$classB]);
accept($r1->get_status()===400&&$r1->as_error()->get_error_code()==='oj_code_lab_group_required','retargeting to a class is refused with oj_code_lab_group_required');
accept(api('PUT','/projects/'.$lid,$lBase+['revision'=>$legacy['revision'],'contextType'=>'group','contextId'=>'group:'.$groupB])->get_status()===403,'retargeting to a group the teacher does not manage is refused');
accept($wpdb->get_row($wpdb->prepare("SELECT context_type,context_id,context_label FROM {$projectTable} WHERE uuid=%s",$lid),ARRAY_A)===$legacyRow,'refused retargets leave the stored class target unchanged');
$r2=api('PUT','/projects/'.$lid,$lBase+['revision'=>$legacy['revision'],'contextType'=>'group','contextId'=>'group:'.$groupA]);
accept($r2->get_status()===200&&$r2->get_data()['context']===['type'=>'group','id'=>'group:'.$groupA,'label'=>'Acceptance Group A']&&$r2->get_data()['legacyClassTarget']===false&&$r2->get_data()['revision']===$legacy['revision']+1,'class teacher retargets the old assignment to own group (그룹으로 다시 배정)');
as_actor($learnerA);$after=api('GET','/my-projects/'.$lid)->get_data();
accept($after['revision']===1&&count($after['submissions'])===1&&$after['submissions'][0]['id']===$lSid&&(float)$after['submissions'][0]['score']===100.0&&$after['submissions'][0]['feedback']==='이전 수업','retarget keeps the learner notebook, submission and released grade');
as_actor($teacherA);$aRoster=api('GET','/projects/'.$lid.'/learners');
accept($aRoster->get_status()===200&&$aRoster->get_data()['rows'][0]['userId']===$learnerA&&$aRoster->get_data()['rows'][0]['state']!=='not_started','teacher reads the retargeted roster through the group context');
$groupC=$groups->save(1,group_command('Acceptance Group C'));$groups->manager(1,$groupC,$teacherA,true);
$r3=api('PUT','/projects/'.$lid,$lBase+['revision'=>$r2->get_data()['revision'],'contextType'=>'group','contextId'=>'group:'.$groupC]);
accept($r3->get_status()===409&&$r3->as_error()->get_error_code()==='oj_code_lab_retarget_unavailable','an assignment already on a group cannot be moved again');
$pNow=api('GET','/projects/'.$pid)->get_data();
$r4=api('PUT','/projects/'.$pid,['title'=>$pNow['title'],'summary'=>'','settings'=>$pNow['settings'],'revision'=>$pNow['revision'],'contextType'=>'class','contextId'=>'class:'.$classA]);
accept($r4->get_status()===400&&$r4->as_error()->get_error_code()==='oj_code_lab_group_required','a group assignment cannot be moved to a class');
$report['legacy_class_assignment']=['seeded_row'=>$legacyRow,'after_retarget'=>$wpdb->get_row($wpdb->prepare("SELECT context_type,context_id,context_label FROM {$projectTable} WHERE uuid=%s",$lid),ARRAY_A)];
$stage='membership-revocation-and-transfer';
$classes->membership(1,$classA,'remove',$learnerA);as_actor($teacherA);
accept(api('GET',context_path('class',$classA,$learnerA))->get_status()===403,'class membership removal immediately revokes teacher detail access');
accept(api('GET',context_path('class',$classA))->get_data()['rows']===[],'removed learner disappears from actual classroom roster');
$classes->membership(1,$classB,'approve',$learnerA);as_actor($teacherB);
accept(api('GET',context_path('class',$classB,$learnerA))->get_status()===200,'destination class teacher can read transferred learner');
as_actor($teacherA);accept(api('GET',context_path('class',$classB,$learnerA))->get_status()===403,'prior teacher cannot follow learner to unassigned class');
as_actor($learnerA);accept(api('GET','/notebook')->get_data()['cells'][0]['code']===$cellsA[0]['code'],'class transfer preserves learner owned notebook');
accept(api('GET','/notebook')->get_data()['cells'][1]['code']===$noteA,'class transfer preserves the learner text note');
$groups->membership(1,$groupA,'remove',$learnerA);as_actor($teacherA);
accept(api('GET',context_path('group',$groupA,$learnerA))->get_status()===403,'group membership removal immediately revokes manager detail access');
$groups->membership(1,$groupB,'add',$learnerA);as_actor($teacherB);
accept(api('GET',context_path('group',$groupB,$learnerA))->get_status()===200,'destination group manager reads transferred member');
$stage='staff-and-role-revocation';
$classes->save(1,class_command($classB,'Acceptance B',[]));as_actor($teacherB);
accept(api('GET',context_path('class',$classB))->get_status()===403,'removing assigned class instructor revokes context access despite review capability');
$groups->manager(1,$groupB,$teacherB,false);as_actor($teacherB);
accept(api('GET',context_path('group',$groupB))->get_status()===403,'removing group manager revokes context access despite review capability');
$assignments->revokeFromRole('oj_group_manager',$review);as_actor($teacherA);
accept(api('GET',context_path('class',$classA))->get_status()===403,'revoking addon review from role denies a still assigned teacher');
$assignments->grantToRole('oj_group_manager',$review);as_actor($teacherA);
accept(api('GET',context_path('class',$classA))->get_status()===200,'explicit addon role grant restoration restores authorized review');
$roles->assign(1,$teacherA,[]);as_actor($teacherA);
accept(api('GET',context_path('class',$classA))->get_status()===403,'actual UserRoleService removal revokes educator access');
$denied=false;try{$roles->assign($learnerA,$learnerB,['oj_class_manager']);}catch(DomainException){$denied=true;}
accept($denied,'learner cannot assign privileged platform role to another user');
$assignments->revokeFromRole('subscriber',$use);as_actor($learnerA);
accept(api('PUT','/notebook',['formatVersion'=>2,'revision'=>1,'cells'=>[]])->get_status()===403,'revoked learner use permission blocks saving existing notebook');
accept(\OjCodeLab\Database\Notebook_Repository::find_for_user($learnerA)['cells'][0]['code']===$cellsA[0]['code'],'permission denied save preserves stored notebook');
accept(\OjCodeLab\Database\Notebook_Repository::find_for_user($learnerA)['cells'][1]['code']===$noteA,'revoked permission cannot erase the learner text note');
$stage='operator-settings-permissions';
as_actor($operator);accept(api('GET','/settings/kaggle')->get_status()===200,'explicit operator addon settings role can read configuration status');
as_actor($learnerB);accept(api('GET','/settings/kaggle')->get_status()===403,'learner cannot read operator settings');
$roles->assign(1,$operator,[]);as_actor($operator);
accept(api('GET','/settings/kaggle')->get_status()===403,'actual operator role removal revokes settings access');
$report['platform_module_count']=count($boot->moduleIds());
$report['runtime_fixture']=false;$report['source_gateway_class']=get_class(\OjCodeLab\Addon\Runtime_Bridge::contexts());
$report['checks_count']=count($report['checks']);
$report['passed']=true;
echo count($report['checks'])." real platform acceptance checks passed.\n";
