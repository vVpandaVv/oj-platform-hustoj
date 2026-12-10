<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccount,CurrentAccountProvider,UserIdentity,SchoolScope,AccessStatus};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Permission\Contract\{Authorization,PermissionContext};
use CodingPanda\OjPlatform\Modules\Migration\Application\BackupScopePolicy;

$root=dirname(__DIR__,2);require_once $root.'/src/Kernel/Autoloader.php';CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$accounts=new class implements CurrentAccountProvider{
    public bool $active=true,$password=false;public int $id=7;
    public function current():CurrentAccount{return new CurrentAccount(new UserIdentity($this->id,'fixture','fixture@example.test','교사'),new UserProfile($this->id,null,null,$this->active?AccessStatus::Active:AccessStatus::Suspended,$this->password));}
};
$schools=new class implements SchoolScope{
    public bool $site=false;public array $admin=[];
    public function isSiteOperator(int $userId):bool{return $this->site;}
    public function schoolKeysOf(int $userId):array{return [3];}
    public function adminSchoolKeysOf(int $userId):array{return $this->admin;}
    public function belongsTo(int $userId,int $schoolKey):bool{return $schoolKey===3;}
    public function administers(int $userId,int $schoolKey):bool{return $this->site||in_array($schoolKey,$this->admin,true);}
    public function userManagementSchoolKeysOf(int $userId):?array{return $this->site?null:$this->admin;}
    public function shareSchool(int $userId,int $otherUserId):bool{return true;}
    public function homeSchoolKey(int $userId):int{return 3;}
    public function keyOf(?int $storedSchoolId):int{return $storedSchoolId??0;}
    public function storedIdOf(int $schoolKey):?int{return $schoolKey?:null;}
    public function placeNewAccount(int $userId,int $schoolKey,bool $asTeacher,int $actorUserId):void{throw new LogicException('read only');}
};
$permissions=new class implements Authorization{
    public bool $console=true,$migration=false;
    public function can(int $userId,string $capability,?PermissionContext $context=null):bool{return $capability==='oj_access_console'?$this->console:($capability==='oj_manage_migration'&&$this->migration);}
    public function canAny(int $userId,array $capabilities):bool{foreach($capabilities as $cap)if($this->can($userId,$cap))return true;return false;}
    public function isSuperAdmin(int $userId):bool{return false;}
};
$policy=new BackupScopePolicy($accounts,$schools,$permissions);$checks=0;
$check=static function(bool $ok,string $why)use(&$checks){if(!$ok)throw new RuntimeException($why);++$checks;};
$deny=static function(callable $call,string $why)use($check){try{$call();}catch(DomainException){$check(true,$why);return;}throw new RuntimeException($why);};
$check(count($policy->choices(7))===1,'Teacher gets own scope only');
$check($policy->authorize(7,'own')['global']===false,'Own never inherits global access');
$deny(fn()=>$policy->authorize(7,'school',3),'School membership is not school administration');
$deny(fn()=>$policy->authorize(7,'global'),'Teacher cannot request all schools');
$schools->admin=[0,3];
$check($policy->authorize(7,'school',0)['schoolKeys']===[0],'Default school is explicit zero, not every school');
$check($policy->authorize(7,'school',3)['schoolKeys']===[3],'Only selected authorized school');
$deny(fn()=>$policy->authorize(7,'school',4),'Other school denied');
$deny(fn()=>$policy->authorize(7,'school',null),'Missing school denied');
$deny(fn()=>$policy->authorize(7,'own',3),'Cannot smuggle school into own scope');
$permissions->migration=true;
$deny(fn()=>$policy->authorize(7,'global'),'Migration grant alone is insufficient');
$permissions->migration=false;$schools->site=true;
$deny(fn()=>$policy->authorize(7,'global'),'School administration alone is insufficient');
$permissions->migration=true;
$check($policy->authorize(7,'global')['global']===true,'Explicit site operator plus backup administration reaches global scope');
$check($policy->authorize(7,'own')['schoolKeys']===[],'Operator own backup does not become school/global');
$accounts->password=true;$deny(fn()=>$policy->authorize(7,'global'),'Password-change protection retained');$accounts->password=false;
$accounts->active=false;$deny(fn()=>$policy->authorize(7,'own'),'Inactive account denied');$accounts->active=true;
$deny(fn()=>$policy->authorize(8,'own'),'Actor spoof denied');
$permissions->console=false;$deny(fn()=>$policy->choices(7),'No console grant means no teacher backup');
echo json_encode(['passed'=>true,'checks'=>$checks,'boundary'=>'Actual BackupScopePolicy, native CurrentAccount/UserProfile; synthetic current actor/permissions/school memberships. No operational records.'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
