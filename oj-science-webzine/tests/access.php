<?php
declare(strict_types=1);

// Real core authorization + real plugin manifest. Storage and role grants stay
// in memory; neither a WordPress DB nor a PDO SQLite driver is needed.
$core=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform';
require_once $core.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
require_once dirname(__DIR__).'/module.php';

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAiTaskGatewayV1,AddonCapabilityKeyV1,AddonContextGatewayV1,AddonPageRequestV1,AddonRegistrationGatewayV1,AddonRuntimeSnapshotV1,AddonSchoolDefaultV1,AddonSchoolGatewayV1,AddonSchoolRuntimeContextV1,AddonSharedItemV1,AddonTeacherDefaultV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AddonCapabilityContributor,AddonManifestBuilder};
use CodingPanda\OjPlatform\Kernel\Module\ModuleId;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolScopeService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{RoleStore,SchoolRepository};
use CodingPanda\OjPlatform\Modules\Auth\Domain\{School,SchoolRole};
use CodingPanda\OjPlatform\Modules\Permission\Application\PermissionService;
use CodingPanda\OjPlatform\Modules\Permission\Contract\{CapabilityChecker,CapabilityDefinition};
use CodingPanda\OjPlatform\Modules\Permission\Domain\CapabilityScope;
use CodingPanda\ScienceWebzine\{Database,EditorialUi,Issues,Registration,Settings,Suggestions,Workflow};

$accessChecks=0;
function accessCheck(bool $condition,string $message):void{
    ++$GLOBALS['accessChecks'];if(!$condition)throw new RuntimeException($message);
}

final class AccessRoles implements RoleStore
{
    private array $rows=[];
    public function roleKeys():array{return array_keys($this->rows);}
    public function label(string $roleKey):?string{return $this->rows[$roleKey]['label']??null;}
    public function capabilities(string $roleKey):?array{return $this->rows[$roleKey]['caps']??null;}
    public function put(string $roleKey,string $label,array $capabilities):void{$this->rows[$roleKey]=['label'=>$label,'caps'=>$capabilities];}
    public function removeCapabilities(string $roleKey,array $capabilities):void{$this->rows[$roleKey]['caps']=array_values(array_diff($this->rows[$roleKey]['caps']??[],$capabilities));}
    public function delete(string $roleKey):void{unset($this->rows[$roleKey]);}
    public function countHolders(string $roleKey):int{throw new LogicException('Unused role query.');}
    public function holderIds(string $roleKey,int $limit):array{throw new LogicException('Unused role query.');}
}

final class AccessChecker implements CapabilityChecker
{
    public array $calls=[];
    public function __construct(private readonly RoleStore $roles,private readonly array $actors){}
    public function userCan(int $userId,string $capability):bool{
        $this->calls[]=[$userId,$capability];
        foreach($this->actors[$userId]??[] as $role)if(in_array($capability,$this->roles->capabilities($role)??[],true))return true;
        return false;
    }
    // Even a super admin must hold explicit addon grants (D-012).
    public function isSuperAdmin(int $userId):bool{return $userId===2;}
}

final class AccessSchools implements SchoolRepository
{
    public function all():array{return [];}
    public function find(int $schoolId):?School{return null;}
    public function defaultSchool():?School{return null;}
    public function create(string $name,bool $isDefault,int $actorUserId):int{throw new LogicException('No writes.');}
    public function update(int $schoolId,string $name,string $status):void{throw new LogicException('No writes.');}
    public function members(int $schoolId,int $limit,int $offset):array{return [];}
    public function memberCounts():array{return [];}
    public function membershipsOf(int $userId):array{return [];}
    public function setMember(int $schoolId,int $userId,SchoolRole $role,int $actorUserId):void{throw new LogicException('No writes.');}
    public function removeMember(int $schoolId,int $userId):void{throw new LogicException('No writes.');}
}

final class AccessSchoolFacts implements AddonSchoolGatewayV1
{
    public function __construct(private readonly SchoolScopeService $scope,private readonly array $deniedActors=[]){}
    public function schoolKeysOf(int $userId):array{return $this->scope->schoolKeysOf($userId);}
    public function homeSchoolKey(int $userId):int{return $this->scope->homeSchoolKey($userId);}
    public function isSchoolAdmin(int $userId,int $schoolKey):bool{return $this->scope->administers($userId,$schoolKey);}
    public function isSiteOperator(int $userId):bool{return $this->scope->isSiteOperator($userId);}
    public function schoolName(int $schoolKey):string{return 'Synthetic default school';}
    public function belongsTo(int $userId,int $schoolKey):bool{return !in_array($userId,$this->deniedActors,true)&&$this->scope->belongsTo($userId,$schoolKey);}
    public function recordSiteChange(int $actorUserId,string $key,string $label,mixed $before,mixed $after,bool $sensitive=false):void{throw new LogicException('No writes.');}
    public function recordSchoolChange(int $actorUserId,int $schoolKey,string $key,string $label,mixed $before,mixed $after):void{throw new LogicException('No writes.');}
    public function schoolDefault(string $key,int $schoolKey,mixed $builtIn):AddonSchoolDefaultV1{throw new LogicException('Unused.');}
    public function teacherDefault(string $key,int $userId,int $schoolKey,mixed $builtIn):AddonTeacherDefaultV1{throw new LogicException('Unused.');}
    public function saveSchoolDefault(int $actorUserId,string $key,string $label,int $schoolKey,mixed $value):int{throw new LogicException('No writes.');}
    public function saveTeacherDefault(int $actorUserId,string $key,int $schoolKey,mixed $value):void{throw new LogicException('No writes.');}
    public function returnToSchoolDefault(int $actorUserId,string $key,int $schoolKey):void{throw new LogicException('No writes.');}
    public function restoreTeacherDefault(int $actorUserId,string $key,int $schoolKey):void{throw new LogicException('No writes.');}
    public function defaultForkStatus(int $actorUserId,string $key,int $schoolKey):array{throw new LogicException('Unused.');}
    public function teacherDefaultBannerHtml(int $userId,string $key,int $schoolKey,mixed $builtIn,string $returnPath):string{throw new LogicException('Unused.');}
    public function registerShared(int $creatorUserId,string $itemType,int $itemId,?string $scope=null,?int $schoolKey=null):AddonSharedItemV1{throw new LogicException('No writes.');}
    public function sharedItem(string $itemType,int $itemId):?AddonSharedItemV1{throw new LogicException('Unused.');}
    public function canViewShared(int $userId,string $itemType,int $itemId):?bool{throw new LogicException('Unused.');}
    public function canEditShared(int $userId,string $itemType,int $itemId):?bool{throw new LogicException('Unused.');}
    public function visibleSharedIds(int $userId,string $itemType,int $limit=200,int $offset=0):array{throw new LogicException('Unused.');}
    public function sharingPanelHtml(int $viewerUserId,string $itemType,int $itemId,string $returnPath):string{throw new LogicException('Unused.');}
    public function forgetShared(string $itemType,int $itemId):void{throw new LogicException('No writes.');}
    public function transferShared(int $actorUserId,string $itemType,int $itemId,int $newCreatorUserId):void{throw new LogicException('No writes.');}
}

final class AccessRuntime implements AddonSchoolRuntimeContextV1
{
    public function __construct(private readonly AddonSchoolGatewayV1 $facts){}
    public function schools():AddonSchoolGatewayV1{return $this->facts;}
    public function snapshot():AddonRuntimeSnapshotV1{throw new LogicException('Unused.');}
    public function contexts():AddonContextGatewayV1{throw new LogicException('Unused.');}
    public function aiTasks():AddonAiTaskGatewayV1{throw new LogicException('No AI calls.');}
}

final class AccessGateway implements AddonRegistrationGatewayV1
{
    public ?AddonManifestBuilder $builder=null;
    public function apiVersion():string{return '1.17.0';}
    public function register(string $id,callable $build):void{accessCheck($id==='oj-science-webzine','Actual plugin identity required.');$this->builder=new AddonManifestBuilder();$build($this->builder);}
}

final class AccessMemoryDatabase
{
    public string $last_error='';public array $last_result=[];public int $rows_affected=0;public int $reads=0;
    public function prepare(string $template,mixed ...$values):string{
        return preg_replace_callback('/%[ds]/',static function(array $match)use(&$values):string{$value=array_shift($values);return $match[0]==='%d'?(string)(int)$value:"'".str_replace("'","''",(string)$value)."'";},$template);
    }
    public function query(string $sql):int{
        if(!str_starts_with($sql,'SELECT token,state_json FROM `access_ojwz_issue_state`')
            &&!str_starts_with($sql,'SELECT revision_json FROM `access_ojwz_issue_revision`'))throw new LogicException('Only synthetic empty-state reads are allowed: '.$sql);
        ++$this->reads;$this->last_result=[];$this->last_error='';return 0;
    }
}

$definitions=new DefinitionRegistry('capabilities',CapabilityDefinition::class);
foreach(['oj_access_console','oj_manage_schools'] as $key)$definitions->register(new CapabilityDefinition($key,new ModuleId('auth'),'auth',CapabilityScope::Global,$key,'Synthetic core capability'));
$roles=new AccessRoles();$native=['oj_access_console','oj_manage_schools'];
$map=AddonCapabilityKeyV1::wordpress(...);
$roles->put('administrator','Administrator',array_merge($native,array_map($map,['oj_science_webzine_read',EditorialUi::SUGGEST,EditorialUi::DRAFT,EditorialUi::REVIEW,Settings::CAP])));
$roles->put('administrator_without_addon','Administrator without addon',$native);
$roles->put('draft_teacher','Draft teacher',['oj_access_console',$map(EditorialUi::DRAFT)]);
$roles->put('reviewer','Reviewer',['oj_access_console',$map(EditorialUi::REVIEW)]);
$roles->put('learner','Learner',[$map('oj_science_webzine_read'),$map(EditorialUi::SUGGEST)]);
$checker=new AccessChecker($roles,[1=>['administrator'],2=>['administrator_without_addon'],3=>['draft_teacher'],4=>['reviewer'],5=>['learner']]);
$permissions=new PermissionService($definitions,$checker);
$schoolScope=new SchoolScopeService(new AccessSchools(),$permissions,$checker);
$facts=new AccessSchoolFacts($schoolScope);
$storage=new AccessMemoryDatabase();$db=new Database($storage,'access_');$issues=new Issues($db);$flow=new Workflow($db,$issues,new Suggestions($db));
$school='0';
$ui=new EditorialUi($flow,$permissions->can(...),static fn(string $route,array $params):string=>'/synthetic/'.$route,static fn(callable $run):mixed=>$run(),null,static function(string $key)use(&$school):mixed{return $key==='OJ_WEBZINE_SCHOOL'?$school:null;});
$registration=new Registration($issues,null,$ui);$gateway=new AccessGateway();$registration->register($gateway);$manifest=$gateway->builder->close();
(new AddonCapabilityContributor($definitions))->contribute($manifest);
($gateway->builder->onReadyCallback())(new AccessRuntime($facts));

accessCheck($definitions->find(EditorialUi::DRAFT)===null,'Declared keys must not acquire native aliases.');
accessCheck($definitions->find($map(EditorialUi::DRAFT))!==null,'Actual manifest must register mapped WordPress capability.');
accessCheck($permissions->can(1,$map(EditorialUi::DRAFT)),'The granted native capability must pass the real permission service.');
accessCheck(!$permissions->can(1,EditorialUi::DRAFT),'The pre-fix declared-key authorization must fail in the real service.');
accessCheck($schoolScope->homeSchoolKey(1)===0&&$schoolScope->belongsTo(1,0),'School 0 is the valid default school, including an actor without a membership row.');
foreach([EditorialUi::DRAFT,EditorialUi::REVIEW,EditorialUi::SUGGEST,Settings::CAP] as $cap)accessCheck($ui->allowed(1,0,$cap),'Granted admin denied for school 0: '.$cap);
foreach([EditorialUi::DRAFT,EditorialUi::REVIEW,EditorialUi::SUGGEST,Settings::CAP] as $cap)accessCheck(!$ui->allowed(2,0,$cap),'Unassigned administrator/super-admin bypassed addon grant: '.$cap);
accessCheck($ui->allowed(3,0,EditorialUi::DRAFT)&&!$ui->allowed(3,0,EditorialUi::REVIEW),'Draft permission must not grant publication approval.');
accessCheck($ui->allowed(4,0,EditorialUi::DRAFT)&&$ui->allowed(4,0,EditorialUi::REVIEW),'Review capability must retain its draft-editor fallback.');
accessCheck(!$ui->allowed(4,0,Settings::CAP),'Publication reviewer must not gain site settings.');
accessCheck($ui->allowed(5,0,EditorialUi::SUGGEST)&&!$ui->allowed(5,0,EditorialUi::DRAFT)&&!$ui->allowed(5,0,EditorialUi::REVIEW),'Learner suggestion must remain separated from editing/approval.');
accessCheck(!$ui->allowed(0,0,EditorialUi::DRAFT),'Anonymous actor accepted.');
accessCheck(!$ui->allowed(1,7,EditorialUi::DRAFT),'Granted administrator crossed the configured school.');
foreach([null,'','7'] as $unavailable){$school=$unavailable;accessCheck(!$ui->allowed(1,0,EditorialUi::DRAFT),'Unset/mismatched school must remain denied.');}
$school=0;accessCheck($ui->allowed(1,0,EditorialUi::DRAFT),'Integer default-school setting must normalize to 0.');$school='0';
accessCheck($storage->reads===0,'Pure authorization must not query data or call AI.');

$pages=[];foreach($manifest->consolePages() as $page)$pages[$page->key()]=$page;
$request=static fn(int $actor):AddonPageRequestV1=>new AddonPageRequestV1('addon.oj_science_webzine.desk',$actor,[],[],'ko_KR','webzine.access');
$desk=$pages['addon.oj_science_webzine.desk']->handler();
$response=$desk->handle($request(1));
accessCheck($response->status()===200&&str_contains((string)$response->body(),'검토할 원고가 아직 없어요.'),'Granted administrator/default-school desk must render 200 with empty AI profile.');
$reads=$storage->reads;$response=$desk->handle($request(2));
accessCheck($response->status()===403&&$response->body()==='이 화면은 사용할 수 없어요.','Unassigned administrator must keep the exact plugin denial response.');
accessCheck($storage->reads===$reads,'Denied administrator reached issue storage.');
$school='7';$response=$desk->handle($request(1));
accessCheck($response->status()===403&&$storage->reads===$reads,'School mismatch must deny before reading issue storage.');$school='0';
($gateway->builder->onReadyCallback())(new AccessRuntime(new AccessSchoolFacts($schoolScope,[1])));
$response=$desk->handle($request(1));
accessCheck($response->status()===403&&$storage->reads===$reads,'Role grants must not bypass school membership.');
($gateway->builder->onReadyCallback())(new AccessRuntime($facts));
$roles->removeCapabilities('administrator',[$map(EditorialUi::DRAFT),$map(EditorialUi::REVIEW)]);
accessCheck(!$ui->allowed(1,0,EditorialUi::DRAFT),'Revoked addon role grants remained effective.');
echo 'PASS: '.$accessChecks." access assertions using real core permission/manifest mapping; default school 0, explicit grants, reviewer/draft separation, denied membership and exact desk 200/403; no DB server or AI calls.\n";
