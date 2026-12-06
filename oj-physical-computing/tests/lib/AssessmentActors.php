<?php
declare(strict_types=1);
use OjPhysicalComputing\Application\{Access,Runner,LiveCompiler};
final class PcActor implements Access
{
 public bool $member=true;public function __construct(public int $id,public bool $teacher=false){}
 public function actorId(): int{return $this->id;}public function isAdmin(): bool{return false;}
 public function requireTeacher(): void{if(!$this->teacher)throw new DomainException('teacher');}public function requireLearner(): void{}
 public function teachingClasses(string $cursor,int $limit):array{return ['items'=>[['id'=>7,'title'=>'수업']],'nextCursor'=>null];}public function learnerClassIds():?array{return $this->member?[7]:[];}
 public function requireClassManagement(array $ids):void{if(!$this->teacher||!$this->member||array_diff($ids,[7]))throw new DomainException('class management');}public function requireClassParticipation(array $ids):void{if(!$this->member||array_diff($ids,[7]))throw new DomainException('membership');}
 public bool $groupMember=true;
 public function teachingGroups(string $cursor,int $limit):array{return ['items'=>[['id'=>5,'title'=>'1학년 1반']],'nextCursor'=>null];}public function learnerGroupIds():?array{return $this->groupMember?[5]:[];}
 public function requireGroupManagement(array $ids):void{if(!$this->teacher||!$this->groupMember||array_diff($ids,[5]))throw new DomainException('group management');}public function requireGroupParticipation(array $ids):void{if(!$this->groupMember||array_diff($ids,[5]))throw new DomainException('group membership');}
}
final class PcRunner implements Runner,LiveCompiler
{
 public mixed $after=null;public int $runs=0;public function status():array{return ['ready'=>true];}public function compile(array $p):array{return ['status'=>'compiled','js'=>'actual runner boundary'];}
 public function run(array $p,array $e):array{$this->runs++;$r=fixtureResult($p,$e);if(is_callable($this->after))($this->after)();return $r;}
}

// This service fixture has a compatible core that explicitly says unmanaged.
// Real absent-core handling is tested independently; it never falls back in production.
if(\OjPhysicalComputing\Core\Plugin::runtime()===null){
 $fixtureRuntime=new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1 {
  use \PcCompatiblePublicationRuntime;
  public function snapshot():\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1{throw new LogicException('unused');}
  public function contexts():\CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1{throw new LogicException('unused');}
  public function aiTasks():\CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1{throw new LogicException('unused');}
 };
 (new ReflectionProperty(\OjPhysicalComputing\Core\Plugin::class,'runtime'))->setValue(null,$fixtureRuntime);
}
