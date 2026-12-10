<?php
declare(strict_types=1);
// Real WordPress bootstrap; the launcher supplies a fresh, disposable MariaDB.
if(PHP_SAPI!=='cli')exit(1);
use CodingPanda\ScienceWebzine\{Database,EditorialPulse,EditorialUi,FeedCatalog,Installer,Issue,Issues,Schema,Settings,Suggestions,WordPressStorage,Workflow};
use CodingPanda\ScienceWebzine\Core\Plugin;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonAiTaskGatewayV1,AddonCapabilityKeyV1,AddonContextGatewayV1,AddonPageRequestV1,AddonRegistrationGatewayV1,AddonRuntimeSnapshotV1,AddonSchoolGatewayV1,AddonSchoolRuntimeContextV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AddonManifestBuilder,WebzineHost};
use CodingPanda\OjPlatform\Shared\Ai\{AiTaskAssignmentSnapshot,AiTaskRequest,AiTaskResponse,DestinationGuardedAiTaskRouter};

if(($argv[1]??'')==='--compat'){
    require $argv[2];define('OJ_PLATFORM_VERSION',$argv[3]);define('OJ_PLATFORM_ADDON_API_VERSION',$argv[4]);
    if($argv[5]!=='0')define('OJ_PLATFORM_WEBZINE_UPLOAD_BRIDGE',(int)$argv[5]);
    $supported=Installer::supported();
    if(!$supported){try{Installer::install();throw new LogicException('Incompatible installation accepted.');}
        catch(DomainException $e){if($e->getMessage()!=='bridge_required')throw $e;}}
    echo $supported?'1':'0';exit;
}
if(($argv[1]??'')==='--extensions'){
    require $argv[2];define('OJ_PLATFORM_VERSION','2.22.1');define('OJ_PLATFORM_ADDON_API_VERSION','1.17.0');define('OJ_PLATFORM_WEBZINE_UPLOAD_BRIDGE',2);
    $expected=explode(',',$argv[3]??'mbstring,SimpleXML');
    if(Installer::missingExtensions()!==$expected)throw new RuntimeException('Missing extension report incorrect.');
    try{Installer::install();throw new LogicException('Missing extensions accepted.');}
    catch(DomainException $e){if($e->getMessage()!=='missing_php_extensions')throw $e;$message=Plugin::installMessage($e);}
    foreach(['mbstring','SimpleXML'] as $extension)if(str_contains($message,$extension)!==in_array($extension,$expected,true))throw new RuntimeException('Extension message includes wrong requirements.');
    if(str_contains($message,'sqlite'))throw new RuntimeException('SQLite remains an installation requirement.');
    echo 'PASS: exact missing extension report ('.implode(', ',$expected).') before database installation; SQLite is not required.'.PHP_EOL;exit;
}
set_exception_handler(static function(Throwable $e):void{fwrite(STDERR,get_class($e).': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);exit(1);});
function requireOk(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function expectWp(string $code,callable $op):void{try{$op();}catch(DomainException $e){requireOk($e->getMessage()===$code,'Expected '.$code.', got '.$e->getMessage());return;}throw new RuntimeException('Expected '.$code);}
$config=json_decode(file_get_contents(getenv('OJ_WEBZINE_TEST_CONFIG')),true,8,JSON_THROW_ON_ERROR);
requireOk($config['host']==='127.0.0.1'&&(int)$config['port']>1024,'Only isolated loopback databases allowed.');
requireOk(!extension_loaded('pdo_sqlite')&&!extension_loaded('sqlite3'),'Fixture must run without SQLite extensions.');
$dbName='ojwz_test_'.bin2hex(random_bytes(8));$c=new mysqli('127.0.0.1','root',$config['password'],'',(int)$config['port']);$c->query('CREATE DATABASE '.$dbName.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$c->close();
define('ABSPATH',rtrim(getenv('OJ_WEBZINE_WORDPRESS_ROOT'),'/\\').'/');define('WP_CONTENT_DIR',getenv('OJ_WEBZINE_TEST_CONTENT'));define('WP_PLUGIN_DIR',WP_CONTENT_DIR.'/plugins');
define('DB_NAME',$dbName);define('DB_HOST','127.0.0.1:'.$config['port']);define('DB_USER','root');define('DB_PASSWORD',$config['password']);define('DB_CHARSET','utf8mb4');define('DB_COLLATE','');
define('WP_INSTALLING',true);define('WP_DEBUG',false);define('DISABLE_WP_CRON',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('WP_HOME','http://127.0.0.1:1');define('WP_SITEURL',WP_HOME);
foreach(['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY'] as $name)define($name,bin2hex(random_bytes(32)));
$table_prefix='native_wz_';$_SERVER['HTTP_HOST']='127.0.0.1:1';$_SERVER['REQUEST_METHOD']='GET';$_SERVER['REQUEST_URI']='/';
require ABSPATH.'wp-settings.php';require_once ABSPATH.'wp-admin/includes/upgrade.php';add_filter('pre_wp_mail',static fn()=>false);
wp_install('Synthetic webzine integration','fixture_admin','fixture@example.invalid',false,'',bin2hex(random_bytes(16)));$wpdb->suppress_errors(true);
$plugin=WP_PLUGIN_DIR.'/oj-science-webzine';$core=getenv('OJ_WEBZINE_TEST_CORE');require_once $core.'/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($core);require $plugin.'/oj-science-webzine.php';
requireOk(has_action('admin_post_oj_webzine_save_setup')!==false&&!has_action('admin_post_oj_webzine_save_editors'),'Settings hook boundary incorrect.');
add_filter('wp_die_handler',static fn()=>static function($message):never{throw new RuntimeException((string)$message);});
try{Plugin::activate();throw new LogicException('Missing core accepted.');}catch(RuntimeException $e){requireOk(str_contains($e->getMessage(),'OJ Platform'),'Missing core explanation incorrect.');}
foreach([['2.21.0','1.17.0','2',false],['2.22.0','1.17.0','2',false],['2.22.1','1.17.0','2',true],['2.22.1','1.17.0','1',false],['2.22.1','1.17.0','0',false],['3.0.0','1.17.0','2',false],['2.22.1','1.16.9','2',false],['2.22.1','2.0.0','2',false]] as [$version,$api,$bridge,$expected]){
    $process=proc_open([PHP_BINARY,'-n',__FILE__,'--compat',$plugin.'/module.php',$version,$api,$bridge],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);requireOk(is_resource($process),'Cannot launch compatibility probe.');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);requireOk(proc_close($process)===0&&$out===($expected?'1':'0'),'Core compatibility failed '.$version.'/'.$api.'/'.$bridge.' '.$err);
}
echo "PASS: missing core, core 2.22.1 and bridge 2 compatibility boundaries.\n";
define('OJ_PLATFORM_VERSION','2.22.1');define('OJ_PLATFORM_ADDON_API_VERSION','1.17.0');define('OJ_PLATFORM_WEBZINE_UPLOAD_BRIDGE',2);putenv('OJ_WEBZINE_STORAGE');Plugin::activate();
$database=Installer::database();requireOk($database->isWordPress()&&$database->handle()===$wpdb&&$database->prefix()===$table_prefix,'Native wpdb binding/prefix failed.');requireOk(get_option(Installer::BACKEND_OPTION)==='wordpress'&&get_option(Installer::SCHEMA_OPTION)===Schema::VERSION,'Backend/schema markers missing.');
foreach(Schema::TABLES as $table){requireOk($database->tableExists($table),'Missing table '.$table);$engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$database->table($table)));requireOk(strtolower((string)$engine)==='innodb','Nontransactional table '.$table);}
requireOk(count(Schema::TABLES)===11,'Expected eleven tables.');expectWp('invalid_table',fn()=>$database->table('wp_users'));
$database->beginTransaction();$q=$database->prepare('INSERT INTO webzine_job_inputs(issue,payload,created) VALUES (?,?,?)');$boundProbe="{\"note\":\"한글 ' ? %\"}";$q->execute(['2040-01',$boundProbe,1]);
$boundRead=$database->prepare('SELECT payload FROM webzine_job_inputs WHERE issue=?');$boundRead->execute(['2040-01']);requireOk($boundRead->fetchColumn()===$boundProbe,'Transaction prepared binding changed percent/quote/Unicode bytes.');
$database->rollBack();$q=$database->prepare('SELECT COUNT(*) FROM webzine_job_inputs');$q->execute();requireOk((int)$q->fetchColumn()===0,'InnoDB rollback failed.');
echo "PASS: native wpdb, custom prefix, eleven InnoDB tables and rollback without SQLite.\n";
$GLOBALS['webzine_test_database']=$database;require __DIR__.'/smoke.php';require __DIR__.'/rss-catalog.php';(static function():void{require __DIR__.'/ui.php';})();unset($GLOBALS['webzine_test_database']);
$database->beginTransaction();(new Suggestions($database))->submit(99,1,'2026-11','양자 컴퓨터','AI·데이터',true,Issue::due('2026-11')-900);$database->rollBack();requireOk((new Suggestions($database))->topics(99,'2026-11')===[],'Domain rollback left data.');
$one=new mysqli('127.0.0.1','root',$config['password'],$dbName,(int)$config['port']);$two=new mysqli('127.0.0.1','root',$config['password'],$dbName,(int)$config['port']);$cas='UPDATE '.$database->table('ojwz_issue_state')." SET token=token+1 WHERE scope_id=7 AND issue_key='2026-11' AND token=".(int)$wpdb->get_var('SELECT token FROM '.$database->table('ojwz_issue_state')." WHERE scope_id=7 AND issue_key='2026-11'");$one->query($cas,MYSQLI_ASYNC);$two->query($cas,MYSQLI_ASYNC);$pending=[$one,$two];$affected=[];
while($pending){$read=$error=$reject=$pending;mysqli_poll($read,$error,$reject,1);foreach($read as $c){$c->reap_async_query();$affected[]=$c->affected_rows;$pending=array_values(array_filter($pending,static fn($other)=>$other!==$c));}}sort($affected);requireOk($affected===[0,1],'Concurrent CAS admitted two writers.');$one->close();$two->close();
$second=new wpdb('root',$config['password'],$dbName,DB_HOST);$second->suppress_errors(true);$lock='ojwz_'.substr(hash('sha256',$database->prefix().'|'.DB_NAME),0,56);
try{WordPressStorage::locked(static function()use($second,$lock):void{requireOk((string)$second->get_var($second->prepare('SELECT GET_LOCK(%s,0)',$lock))==='0','Second connection acquired active lock.');throw new RuntimeException('release probe');});}catch(RuntimeException $e){requireOk($e->getMessage()==='release probe','Lock error lost.');}
requireOk((string)$second->get_var($second->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1','Lock not released after failure.');expectWp('editorial_job_busy',fn()=>WordPressStorage::locked(static fn()=>null));$second->get_var($second->prepare('SELECT RELEASE_LOCK(%s)',$lock));$second->close();
$receipt=hash('sha256','native-receipt');requireOk(WordPressStorage::receipt($receipt)===null,'New receipt exists.');WordPressStorage::startReceipt($receipt);requireOk(WordPressStorage::receipt($receipt)===['status'=>'started'],'Started receipt not durable.');expectWp('editorial_outcome_uncertain',fn()=>WordPressStorage::startReceipt($receipt));$finished=['revision'=>2,'hash'=>hash('sha256','result')];WordPressStorage::finishReceipt($receipt,$finished);requireOk(WordPressStorage::receipt($receipt)===$finished,'Finished receipt not durable.');expectWp('editorial_outcome_uncertain',fn()=>WordPressStorage::finishReceipt($receipt,$finished));
$jobFile=getenv('OJ_WEBZINE_TEST_WORK').'/job.json';$jobRaw=json_encode(['sources'=>[],'articles'=>[],'binding'=>"quote ' ? % webzine_job_inputs 한글"],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);file_put_contents($jobFile,$jobRaw);$imported=WordPressStorage::importJob('2040-02',$jobFile);requireOk(WordPressStorage::job('2040-02')===['payload'=>json_decode($jobRaw,true),'digest'=>$imported['digest']],'Imported binding changed bytes/digest.');
echo "PASS: concurrent CAS, two-connection advisory locks, durable receipts and prepared job import.\n";
require __DIR__.'/school-fixture.php';$runtime=new class implements AddonSchoolRuntimeContextV1{public function schools():AddonSchoolGatewayV1{return new \CodingPanda\ScienceWebzine\Tests\SchoolFixture();}public function snapshot():AddonRuntimeSnapshotV1{throw new LogicException('unused');}public function contexts():AddonContextGatewayV1{throw new LogicException('unused');}public function aiTasks():AddonAiTaskGatewayV1{throw new LogicException('unused');}};
$source=apply_filters('oj_platform_webzine_upload_source',null);requireOk(isset($source['runtime']['database'])&&!isset($source['storage']),'Source still requires SQLite storage.');
$router=new class implements DestinationGuardedAiTaskRouter{public function snapshot(string $type,bool $requiresSubmissionSource=false):AiTaskAssignmentSnapshot{throw new LogicException('Activation called AI.');}public function canRoute(string $type,bool $requiresSubmissionSource=false):bool{return false;}public function routingDestination(AiTaskAssignmentSnapshot $a):array{return [];}public function execute(AiTaskAssignmentSnapshot $a,AiTaskRequest $r):AiTaskResponse{throw new LogicException('Activation called AI.');}public function executeGuarded(AiTaskAssignmentSnapshot $a,AiTaskRequest $r,callable $authorize):AiTaskResponse{throw new LogicException('Activation called AI.');}};
$gateway=new class implements AddonRegistrationGatewayV1{public ?AddonManifestBuilder $builder=null;public function apiVersion():string{return '1.17.0';}public function register(string $id,callable $build):void{requireOk($id==='oj-science-webzine','Wrong addon id.');$this->builder=new AddonManifestBuilder();$build($this->builder);}};
$host=new WebzineHost($core,$router,static fn(string $key,array $args):string=>home_url('/dashboard'),static fn():int=>1,static fn(int $id,string $key):bool=>user_can($id,$key),$source);$host->register($gateway);$manifest=$gateway->builder?->close();requireOk($manifest!==null&&count($manifest->publicPages())===6,'Uploaded routes missing.');($gateway->builder->onReadyCallback())($runtime);
$console=array_column(array_map(static fn($p)=>['key'=>$p->key(),'cap'=>$p->capability()],$manifest->consolePages()),'cap','key');requireOk(($console['addon.oj_science_webzine.settings']??null)===Settings::CAP&&($console['addon.oj_science_webzine.desk']??null)===EditorialUi::DRAFT,'Console guards missing.');$pages=array_column(array_map(static fn($p)=>['key'=>$p->key(),'cap'=>$p->capability()],$manifest->publicPages()),'cap','key');requireOk($pages['addon.oj_science_webzine.edit-draft']===EditorialUi::DRAFT,'Read capability opened draft editor.');
wp_set_current_user(1);requireOk(!Settings::allowed(1),'Admin without explicit addon cap accepted.');$admin=wp_get_current_user();$admin->add_cap(AddonCapabilityKeyV1::wordpress(Settings::CAP));requireOk(Settings::allowed(1)&&!Settings::allowed(2),'Site operator/capability boundary failed.');
expectWp('denied',fn()=>Settings::form(2));
$setupHtml=Settings::form(1);
requireOk(str_contains($setupHtml,'data-ojwz-open="ojwz-server-preparation"')&&str_contains($setupHtml,'data-ojp-copy-target="server-command-ojwz-apply"')&&str_contains($setupHtml,'--check')&&str_contains($setupHtml,'--apply'),'Authorized settings lost the server preparation instructions.');
requireOk(str_contains(Plugin::installMessage(new DomainException('missing_php_extensions')),'resources/server/install.sh'),'Inactive plugin cannot reach the actual installer command.');
$valid=['OJ_WEBZINE_SCHOOL'=>'7','OJ_WEBZINE_AI_PROFILE'=>'synthetic-editor','OJ_WEBZINE_AI_PROVIDER'=>'ollama','OJ_WEBZINE_REWRITE'=>'1','OJ_WEBZINE_SCHEDULE'=>'1'];foreach([['OJ_WEBZINE_SCHOOL'=>'bad'],['OJ_WEBZINE_AI_PROFILE'=>'../../profile'],['OJ_WEBZINE_AI_PROVIDER'=>'unknown']] as $bad)expectWp('invalid_settings',fn()=>Settings::values(array_replace($valid,$bad),1));
$_SERVER['REQUEST_METHOD']='POST';$_POST=$valid+['_wpnonce'=>'expired'];$_REQUEST=$_POST;$before=get_option(Installer::OPTION,[]);try{Settings::save();throw new LogicException('Invalid nonce accepted.');}catch(RuntimeException){requireOk(get_option(Installer::OPTION,[])===$before,'Rejected nonce changed settings.');}
add_filter('wp_redirect',static function($url){$GLOBALS['webzine_test_redirect']=$url;return false;});$_POST['_wpnonce']=wp_create_nonce('oj_webzine_save_setup');$_REQUEST=$_POST;Settings::save();requireOk(get_option(Installer::OPTION)['OJ_WEBZINE_AI_PROFILE']==='synthetic-editor'&&count($GLOBALS['site_changes']??[])===5&&wp_next_scheduled(Plugin::CRON)>time()&&str_ends_with($GLOBALS['webzine_test_redirect'],'?saved=1'),'Settings audit/schedule/redirect incomplete.');Settings::recordFeeds(1,7,['msit'],['nist']);requireOk(($GLOBALS['school_changes'][0][1]??null)===7,'RSS audit scope lost.');
$consolePages=[];foreach($manifest->consolePages() as $page)$consolePages[$page->key()]=$page;
$desk=$consolePages['addon.oj_science_webzine.desk'];
$request=new AddonPageRequestV1($desk->key(),1,[],[],'ko_KR','native.access.1');
requireOk($desk->handler()->handle($request)->status()===403,'Settings permission opened the editor without an explicit draft grant.');
$admin->add_cap(AddonCapabilityKeyV1::wordpress(EditorialUi::DRAFT));
$editorResponse=$desk->handler()->handle($request);
requireOk($editorResponse->status()===200&&str_contains($editorResponse->body(),'ojwz-work'),'Mapped WordPress grant did not open the registered editor without AI assignments.');
$settingsPage=$consolePages['addon.oj_science_webzine.settings'];
$settingsResponse=$settingsPage->handler()->handle(new AddonPageRequestV1($settingsPage->key(),1,[],[],'ko_KR','native.access.2'));
requireOk($settingsResponse->status()===200&&str_contains($settingsResponse->body(),'RSS 수집 출처 설정'),'Mapped settings grant did not open RSS settings.');
$admin->remove_cap(AddonCapabilityKeyV1::wordpress(EditorialUi::DRAFT));
requireOk($desk->handler()->handle($request)->status()===403,'Revoked WordPress draft grant remained effective.');
echo "PASS: registered editor and RSS settings use mapped WordPress grants; no AI routing or calls, and revoked editor access is denied.\n";
putenv('OJ_WEBZINE_SCHOOL=8');requireOk(($source['setting'])('OJ_WEBZINE_SCHOOL')==='8','Environment precedence failed.');define('OJ_WEBZINE_SCHOOL','9');requireOk(($source['setting'])('OJ_WEBZINE_SCHOOL')==='9','wp-config precedence failed.');Plugin::activate();requireOk((new Issues($database))->published(7,'2026-11')['revision']===2&&WordPressStorage::receipt($receipt)===$finished,'Reactivation removed data.');do_action('deactivate_'.plugin_basename($plugin.'/oj-science-webzine.php'));requireOk(wp_next_scheduled(Plugin::CRON)===false&&(new Issues($database))->published(7,'2026-11')!==null,'Deactivation removed data or left cron.');
if(($preview=getenv('OJ_WEBZINE_TEST_PREVIEW'))&&is_dir($preview))file_put_contents($preview.'/setup-fragment.html',Settings::form(1,true));
echo "PASS: WordPress activation, routes, capabilities, nonce, settings/audit, scheduling, config priority and retained data.\n";
$connectionId=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
$database->beginTransaction();
$write=$database->prepare('INSERT INTO webzine_job_inputs(issue,payload,created) VALUES (?,?,?)');
$write->execute(['2044-01','{"before_disconnect":true}',1]);
$killer=new mysqli('127.0.0.1','root',$config['password'],$dbName,(int)$config['port']);
$killer->query('KILL CONNECTION '.$connectionId);$killer->close();
try{
    $write->execute(['2044-02','{"after_disconnect":true}',2]);
    throw new LogicException('Disconnected transaction reconnected and wrote data.');
}catch(DomainException $error){
    requireOk(in_array($error->getMessage(),['database_failed','database_connection_lost'],true),'Unexpected disconnected transaction error.');
}
try{$database->rollBack();}catch(DomainException $error){requireOk(in_array($error->getMessage(),['database_failed','database_connection_lost'],true),'Unexpected disconnect rollback error: '.$error->getMessage());}
requireOk(!$database->inTransaction(),'Disconnected rollback retained transaction state.');
requireOk($wpdb->check_connection(false),'Cannot restore the owned test WordPress connection.');
$none=$database->prepare('SELECT COUNT(*) FROM webzine_job_inputs WHERE issue IN (?,?)');$none->execute(['2044-01','2044-02']);
requireOk((int)$none->fetchColumn()===0,'Disconnected transaction escaped rollback through automatic reconnect.');
echo "PASS: killed transaction fails closed, rolls back all writes and never reconnects midway.\n";
try{
    WordPressStorage::locked(static function()use($database,$config,$dbName):void{
        $id=$database->prepare('SELECT CONNECTION_ID()');$id->execute();$current=(int)$id->fetchColumn();
        $killer=new mysqli('127.0.0.1','root',$config['password'],$dbName,(int)$config['port']);$killer->query('KILL CONNECTION '.$current);$killer->close();
        $write=$database->prepare('INSERT INTO webzine_job_inputs(issue,payload,created) VALUES (?,?,?)');$write->execute(['2044-03','{"after_lock_loss":true}',3]);
        throw new LogicException('Lost advisory lock silently reconnected and continued writing.');
    });
    throw new LogicException('Killed advisory-lock connection accepted.');
}catch(DomainException $error){requireOk(in_array($error->getMessage(),['database_failed','database_connection_lost'],true),'Unexpected advisory-lock disconnect error.');}
requireOk($wpdb->check_connection(false),'Cannot restore the owned lock-test connection.');
$none=$database->prepare('SELECT COUNT(*) FROM webzine_job_inputs WHERE issue=?');$none->execute(['2044-03']);requireOk((int)$none->fetchColumn()===0,'Advisory-lock loss allowed an unguarded write.');
requireOk(WordPressStorage::locked(static fn():bool=>true),'Advisory lock was not usable after disconnected operation cleanup.');
echo "PASS: killed advisory-lock connection cannot reconnect or write outside its lock.\n";
require __DIR__.'/migration.php';
