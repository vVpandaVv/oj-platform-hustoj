<?php
declare(strict_types=1);

/** Real addon registration, account service, permission registry and publication source.
 * Only WordPress functions and the two database connections use isolated SQLite fixtures.
 * No accepted source callback, account check or capability decision is replaced.
 */
use CodingPanda\OjPlatform\AddonApi\V1\{AddonCapabilityKeyV1,AddonRegistrationGatewayV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AcceptedAddonCatalog,AddonAssessmentWorkflowGateway,AddonCapabilityContributor,AddonCatalogEntry,AddonManifestBuilder,AssessmentWorkflowSources};
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Application\CurrentAccountService;
use CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress\{WordPressUserApiGateway,WordPressUserProfileRepository};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{SourceRegistry,WorkflowService};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress\WordPressWorkflowRepository;
use CodingPanda\OjPlatform\Modules\Permission\Application\PermissionService;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityDefinition;
use CodingPanda\OjPlatform\Modules\Permission\Infrastructure\WordPress\WordPressCapabilityChecker;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use OJ\EssayInterview\Core\Plugin;

$root=dirname(__DIR__,2);
require_once $root.'/src/Kernel/Autoloader.php';
CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$repo=is_dir(dirname($root).'/oj-essay-interview')?dirname($root):dirname($root,2);
spl_autoload_register(static function(string $class)use($repo):void{
    $prefix='OJ\\EssayInterview\\';
    if(str_starts_with($class,$prefix)){
        $file=$repo.'/oj-essay-interview/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if(is_file($file))require_once $file;
    }
});
preg_match('/^ \* Version:\s*(\S+)/m',(string)file_get_contents($repo.'/oj-essay-interview/oj-essay-interview.php'),$essayHeader);
define('OJ_ESSAY_INTERVIEW_VERSION',$essayHeader[1]??throw new RuntimeException('Missing actual addon version'));
define('OJ_ESSAY_INTERVIEW_FILE',$repo.'/oj-essay-interview/oj-essay-interview.php');
define('ARRAY_A','ARRAY_A');
$checks=0;
$assert=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);++$checks;};
$deny=static function(callable $run,string $message,?string $reason=null)use($assert):void{
    try{$run();}catch(DomainException $error){$assert($error->getMessage()===$message,'Expected policy: '.$message);
        if($reason!==null)$assert($error instanceof \CodingPanda\OjPlatform\Kernel\Addon\AssessmentWorkflowAccessException&&$error->reason()===$reason&&$error->getCode()===($reason==='catalog_not_ready'?503:403),'Fixed policy reason and HTTP status: '.$reason);
        return;}
    throw new RuntimeException('Missing rejection: '.$message);
};

$GLOBALS['publication_account_user']=(object)['ID'=>42,'user_login'=>'learner','user_email'=>'learner@example.test','display_name'=>'학생','roles'=>['subscriber'],'allcaps'=>['read'=>true,AddonCapabilityKeyV1::wordpress(Plugin::LEARN)=>true]];
function is_user_logged_in():bool{return $GLOBALS['publication_account_user']!==null;}
function wp_get_current_user():object{return $GLOBALS['publication_account_user']??(object)['ID'=>0];}
function get_current_user_id():int{return (int)wp_get_current_user()->ID;}
function user_can(mixed $user,string $capability):bool{return (is_object($user)?$user->ID:$user)===get_current_user_id()&&!empty(wp_get_current_user()->allcaps[$capability]);}
function current_user_can(string $capability):bool{return user_can(get_current_user_id(),$capability);}
function is_super_admin(int $user):bool{return false;}

final class PublicationAccountWpdb
{
    public string $prefix='wp_',$last_error='';
    public function __construct(public readonly PDO $pdo){}
    public function prepare(string $sql,mixed ...$values):string{
        $index=0;return preg_replace_callback('/%[ds]/',function(array $match)use(&$index,$values):string{
            $value=$values[$index++];return $match[0]==='%d'?(string)(int)$value:$this->pdo->quote((string)$value);
        },$sql);
    }
    public function get_row(string $sql,mixed $format=null):?array{return $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC)?:null;}
    public function get_results(string $sql,mixed $format=null):array{return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);}
}
final class PublicationAccountDatabase implements ApplicationDatabase
{
    public function __construct(private readonly PublicationAccountWpdb $db){}
    public function row(string $sql,array $values=[]):?array{return $this->db->get_row($this->db->prepare($sql,...$values));}
    public function rows(string $sql,array $values=[]):array{return $this->db->get_results($this->db->prepare($sql,...$values));}
    public function value(string $sql,array $values=[]):mixed{throw new LogicException('Unexpected read');}
    public function insert(string $table,array $data,array $formats=[]):int{throw new LogicException('Read only');}
    public function update(string $table,array $data,array $where,array $formats=[],array $whereFormats=[]):int{throw new LogicException('Read only');}
    public function delete(string $table,array $where,array $whereFormats=[]):int{throw new LogicException('Read only');}
    public function beginTransaction():void{throw new LogicException('Read only');}
    public function commit():void{throw new LogicException('Read only');}
    public function rollBack():void{throw new LogicException('Read only');}
}
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE user_profiles(user_id INTEGER,affiliation TEXT,bio TEXT,birth_date TEXT,access_status TEXT,must_change_password INTEGER);
INSERT INTO user_profiles VALUES(42,NULL,NULL,NULL,'active',0);
CREATE TABLE wp_oj_essay_assignments(id INTEGER,status TEXT,archived INTEGER);
INSERT INTO wp_oj_essay_assignments VALUES(1,'deployed',0);
CREATE TABLE wp_oj_essay_targets(id INTEGER,assignment_id INTEGER,context_type TEXT,context_id TEXT);
INSERT INTO wp_oj_essay_targets VALUES(2,1,'individual','42');
CREATE TABLE wp_oj_essay_sessions(assignment_id INTEGER,target_id INTEGER,student_id INTEGER);
INSERT INTO wp_oj_essay_sessions VALUES(1,2,42);
CREATE TABLE assessment_workflow_records(context_key TEXT,state_json TEXT);");
$GLOBALS['wpdb']=$wpdb=new PublicationAccountWpdb($pdo);
$registration=new class implements AddonRegistrationGatewayV1 {
    public ?AddonManifestBuilder $builder=null;public string $addon='';
    public function apiVersion():string{return '1.17.0';}
    public function register(string $addonId,callable $build):void{$this->addon=$addonId;$this->builder=new AddonManifestBuilder();$build($this->builder);}
};
Plugin::register($registration);$manifest=$registration->builder->close();
$assert($registration->addon==='oj-essay-interview'&&$manifest->assessmentWorkflowSource()!==null,'Real addon source is registered');
$catalog=new AcceptedAddonCatalog();$catalog->commitAndFreeze([new AddonCatalogEntry($registration->addon,$manifest,'accepted','')]);
$capabilities=new DefinitionRegistry('capabilities',CapabilityDefinition::class);
(new AddonCapabilityContributor($capabilities))->contribute($manifest);
$permissions=new PermissionService($capabilities,new WordPressCapabilityChecker());
$accounts=new CurrentAccountService(new WordPressUserApiGateway(),WordPressUserProfileRepository::fromGlobals());
$flags=new class implements FeatureFlags{public array $disabled=[];public function isEnabled(string $featureKey):bool{return !in_array($featureKey,$this->disabled,true);}};
// Same source resolver/repository/service wiring as AssessmentWorkflowComposition.
$sources=new AssessmentWorkflowSources($catalog,$accounts,$permissions,$flags);
$registry=new SourceRegistry($sources->load(...));
$workflow=new WorkflowService(new WordPressWorkflowRepository(new PublicationAccountDatabase($wpdb)),$registry,static fn()=>throw new LogicException('No AI'));
$gateway=new AddonAssessmentWorkflowGateway('oj-essay-interview',$workflow);
$context=['source'=>'oj-essay-interview','evaluation'=>'essay.target:2','assignment'=>'essay.design:1','student'=>42];
$read=static fn()=> $gateway->publishedResults(42,[$context]);
$row=$read()[0];
$assert($row['context']===$context&&!$row['published']&&!$row['publicationManaged'],'Granted ordinary subscriber can read native batch publication state');
$assert($accounts->current()->identity()?->roles()===['subscriber']&&$accounts->current()->isActive(),'Actual WordPress current account provider reads learner profile');
$assert($permissions->can(42,AddonCapabilityKeyV1::wordpress(Plugin::LEARN))&&!$permissions->can(42,AddonCapabilityKeyV1::wordpress(Plugin::TEACH)),'Learner grant does not imply teacher permission');
$deny(static fn()=> $sources->load('oj-essay-interview',42,$context,'grade.save'),'평가 작업 권한이 없습니다.','permission_denied');
$publication=['at'=>'2026-12-07T09:00:00Z','fields'=>['score'],'score'=>['total'=>7,'maximum'=>10]];
$pdo->prepare('INSERT INTO assessment_workflow_records VALUES(?,?)')->execute([WorkflowService::key($context),json_encode(['context'=>$context,'publicationManaged'=>true,'publication'=>$publication],JSON_THROW_ON_ERROR)]);
$assert($read()[0]['publication']===$publication&&$read()[0]['publicationManaged'],'Real source authorization reads only the explicit publication snapshot');
$user=$GLOBALS['publication_account_user'];$user->roles=['custom_learner'];
$assert(count($read())===1,'Explicit learner grant works without a hardcoded role name');$user->roles=['subscriber'];

$pdo->exec('UPDATE user_profiles SET must_change_password=1');
$deny($read,'비밀번호를 변경한 뒤 평가를 이용해 주세요.','account_password_change_required');
$pdo->exec('UPDATE user_profiles SET must_change_password=0');
$assert(count($read())===1,'Account service rereads password requirement without bootstrap cache');
foreach(['pending','suspended'] as $state){$pdo->exec("UPDATE user_profiles SET access_status='$state'");$deny($read,'계정 이용 상태를 확인해 주세요. 담당 교사나 관리자에게 문의해 주세요.','account_inactive');}
$pdo->exec("UPDATE user_profiles SET access_status='active'");
$user->allcaps[AddonCapabilityKeyV1::wordpress(Plugin::LEARN)]=false;
$deny($read,'평가 작업 권한이 없습니다.','permission_denied');$user->allcaps[AddonCapabilityKeyV1::wordpress(Plugin::LEARN)]=true;
foreach(['assessment_workflow'=>['공통 평가 결과 기능이 비활성화되어 있습니다. 관리자에게 문의해 주세요.','workflow_disabled'],'addon_contribution'=>['추가 기능 연결이 비활성화되어 있습니다. 관리자에게 문의해 주세요.','addon_bridge_disabled']] as $feature=>[$message,$reason]){$flags->disabled=[$feature];$deny($read,$message,$reason);}$flags->disabled=[];
$deny(static fn()=> $gateway->publishedResults(43,[array_replace($context,['student'=>43])]),'본인 계정으로 다시 로그인해 주세요.','account_identity_mismatch');
$pdo->exec('UPDATE wp_oj_essay_assignments SET archived=1');$deny($read,'현재 그룹·응시 대상이 아닌 결과가 포함되어 있습니다.');
$pdo->exec('UPDATE wp_oj_essay_assignments SET archived=0');
$assert(count($read())===1,'Restored native scope recovers without granting permissions or rewriting results');
$pdo->exec('DELETE FROM user_profiles');$deny($read,'계정 기본 정보를 완료한 뒤 평가를 이용해 주세요.','account_profile_required');
$pdo->exec("INSERT INTO user_profiles VALUES(42,NULL,NULL,NULL,'active',0)");
$assert(count($read())===1,'Restored account profile recovers without changing role grants');
$unready=new AssessmentWorkflowSources(new AcceptedAddonCatalog(),$accounts,$permissions,$flags);
$deny(static fn()=> $unready->load('oj-essay-interview',42,$context,'publication.read.batch'),'평가 기능 연결을 준비 중입니다. 잠시 후 다시 시도해 주세요.','catalog_not_ready');
$missingCatalog=new AcceptedAddonCatalog();$missingCatalog->commitAndFreeze([]);
$missing=new AssessmentWorkflowSources($missingCatalog,$accounts,$permissions,$flags);
$deny(static fn()=> $missing->load('oj-essay-interview',42,$context,'publication.read.batch'),'사용할 수 없는 평가 자료입니다.','source_unavailable');
$GLOBALS['publication_account_user']=null;$deny($read,'로그인한 뒤 평가를 이용해 주세요.','account_login_required');$GLOBALS['publication_account_user']=$user;
echo 'Essay publication account integration: '.$checks." checks passed.\n";
