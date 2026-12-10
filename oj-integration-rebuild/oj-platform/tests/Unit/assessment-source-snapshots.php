<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus,CurrentAccount,CurrentAccountProvider,UserIdentity};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupContextAccess;
use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;
use CodingPanda\OjPlatform\Modules\Groups\Infrastructure\Assessment\WorkspaceAssessmentSourceReader;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
$root=dirname(__DIR__,2); require_once $root.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$checks=0;
$assert=static function(bool $ok,string $message)use(&$checks):void{++$checks;if(!$ok){throw new RuntimeException($message);}};
$groups=new class implements GroupContextAccess {
    public array $students=[20,21];
    public function findById(int $id):?LearningGroup{return LearningGroup::fromRow(['id'=>$id,'name'=>'담당 그룹','enabled'=>1,'deleted_at'=>null]);}
    public function canManage(int $user,LearningGroup $group):bool{return $user===10&&$group->id()===1;}
    public function managedBy(int $user):array{return [$this->findById(1)];} public function learningBy(int $user):array{return [];}
    public function activeLearnerUserIds(int $group):array{return $this->students;}
    public function isActiveMember(int $group,int $user):bool{return in_array($user,$this->students,true);}
    public function relationOf(int $user,LearningGroup $group):string{return $this->canManage($user,$group)?'owner':'none';}
};
$accounts=new class implements CurrentAccountProvider {
    public int $id=10;
    public function current():CurrentAccount{return new CurrentAccount(new UserIdentity($this->id,'user','','담당 교사'),new UserProfile($this->id,null,null,AccessStatus::Active,false));}
};
$flags=new class implements FeatureFlags {public function isEnabled(string $key):bool{return true;}};
$catalog=new class implements WorkspaceCatalog {
    public array $rows=[]; public bool $broken=false,$filtered=false;
    public function providers(bool $teacher,bool $assessmentsOnly=false):array{return ['lab'=>'실습 평가'];}
    public function query(string $provider,array $q,?int &$sourceCount=null):array{
        if($this->broken){throw new RuntimeException('private database credentials');}
        $batch=array_slice($this->rows,$q['offset'],$q['limit']);$sourceCount=count($batch);
        return array_values(array_filter($batch,static fn(array $r):bool=>empty($r['inaccessible'])));
    }
};
$base=['ref'=>'assignment:one','title'=>'실습 평가','group_id'=>1,'student_id'=>20,'state'=>'confirmed','score'=>0,'max_score'=>10,
    'rubric'=>[['label'=>'설명','score'=>0,'max_score'=>10]],'url'=>'/oj-console/addons/lab/one',
    'assessment_version'=>'r2','submission_version'=>'s3','occurred_at'=>'2026-12-03 10:00:00'];
$catalog->rows=[$base,array_replace($base,['ref'=>'draft','state'=>'draft','score'=>9,'approved_feedback'=>'공개 금지']),
    array_replace($base,['ref'=>'peer','student_id'=>22]),array_replace($base,['ref'=>'other-group','group_id'=>2])];
$reader=new WorkspaceAssessmentSourceReader($catalog,$groups,$accounts,$flags);
$data=$reader->group(10,1,[]);
$assert($data['complete']&&count($data['records'])===1,'only final current-roster results enter reports');
$assert($data['records'][0]['total']===0&&$data['records'][0]['maximum']===10,'real zero is numeric zero');
$assert($data['records'][0]['version']===['assessment'=>'r2','submission'=>'s3'],'source and rubric versions preserved');
$assert(!str_contains(json_encode($data,JSON_UNESCAPED_UNICODE),'공개 금지')&&count($data['statuses'])===2,'status metadata contains no draft text or peer records');
$assert($data['providers']===['lab'=>'실습 평가'],'available providers are explicit even without final records');
$catalog->broken=true;$data=$reader->group(10,1,[]);
$assert(!$data['complete']&&$data['issues']&&!str_contains(json_encode($data),'credentials'),'provider failure blocks approval and redacts internal error');$catalog->broken=false;
$missing=$base;unset($missing['occurred_at']);$catalog->rows=[$missing];
$assert(!$reader->group(10,1,['from'=>'2026-12-01'])['complete'],'unknown event date cannot silently satisfy a period filter');
$assert(!$reader->group(10,1,['providers'=>['missing']])['complete'],'selected missing provider cannot silently disappear');
$accounts->id=20;try{$reader->group(10,1,[]);throw new RuntimeException('actor mismatch accepted');}catch(DomainException){++$checks;}$accounts->id=10;
$catalog->rows=array_merge(array_fill(0,200,['inaccessible'=>true]),[$base]);
$assert($reader->group(10,1,[])['complete']&&count($reader->group(10,1,[])['records'])===1,'raw cursor advances through multiple entirely filtered source pages');
$catalog->rows=[$base];$overlay=array_replace($base,['provider_id'=>'lab','approved_feedback'=>'승인 피드백','workflow_mode'=>'native','workflow_revision'=>5]);
$workflow=static function(array $q,?int &$consumed=null)use(&$overlay):array{$consumed=$q['offset']===0?1:0;return $consumed?[$overlay]:[];};
$reader=new WorkspaceAssessmentSourceReader($catalog,$groups,$accounts,$flags,null,$workflow);
$data=$reader->group(10,1,[]);
$assert($data['complete']&&count($data['records'])===1&&$data['records'][0]['feedback']==='승인 피드백','native score and workflow documents merge without double counting');
$assert(count($data['statuses'])===1&&$data['records'][0]['total']===0,'merged status is unique and native zero retained');
$overlay['score']=1;
$assert(!$reader->group(10,1,[])['complete'],'conflicting native and workflow score versions cannot generate an approved report');
$accounts->id=20;$catalog->rows=[$base];
$visibleRecord=['provider'=>'lab','ref'=>'assignment:one','studentId'=>20];
$reader->assertStudentVisible(20,1,[$visibleRecord]);++$checks;
$deny=static function(callable $read,string $message)use($assert):void{try{$read();}catch(DomainException $error){$assert(!str_contains($error->getMessage(),'credentials'),$message);return;}$assert(false,$message);};
$beforeRows=$catalog->rows;$catalog->rows=[];
$deny(fn()=>$reader->assertStudentVisible(20,1,[$visibleRecord]),'archived native resolve hides report metadata independently of stored publication');
$catalog->rows=$beforeRows;$reader->assertStudentVisible(20,1,[$visibleRecord]);++$checks;
$assert($catalog->rows===$beforeRows,'restoring source visibility does not write original results');
$deny(fn()=>$reader->assertStudentVisible(20,1,[array_replace($visibleRecord,['studentId'=>21])]),'another learner cannot be included in the source visibility check');
$catalog->broken=true;$deny(fn()=>$reader->assertStudentVisible(20,1,[$visibleRecord]),'unavailable visibility source fails closed without exposing internals');$catalog->broken=false;
$members=$groups->students;$groups->students=[];$deny(fn()=>$reader->assertStudentVisible(20,1,[$visibleRecord]),'removed group membership hides older published report');$groups->students=$members;
$catalog->rows=[array_replace($base,['group_id'=>2])];$deny(fn()=>$reader->assertStudentVisible(20,1,[$visibleRecord]),'resolve from another group cannot authorize a stored report');$catalog->rows=$beforeRows;
$nativeOpen=true;$native=static function(int $actor,int $group,array $record)use(&$nativeOpen):bool{return $nativeOpen&&$actor===20&&$group===1&&$record['ref']==='class-assessment:5';};
$nativeReader=new WorkspaceAssessmentSourceReader($catalog,$groups,$accounts,$flags,null,null,null,$native);
$nativeRecord=['provider'=>'core-classes','ref'=>'class-assessment:5','studentId'=>20];
$nativeReader->assertStudentVisible(20,1,[$nativeRecord]);++$checks;$nativeOpen=false;
$deny(fn()=>$nativeReader->assertStudentVisible(20,1,[$nativeRecord]),'native archived class hides integrated report');$nativeOpen=true;
$nativeReader->assertStudentVisible(20,1,[$nativeRecord]);++$checks;
echo 'Assessment source snapshots: '.$checks." checks passed.\n";
