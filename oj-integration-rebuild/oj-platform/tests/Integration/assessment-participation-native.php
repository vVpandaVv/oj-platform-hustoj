<?php
declare(strict_types=1);
if(!extension_loaded('pdo_sqlite')){$p=proc_open([PHP_BINARY,'-d','extension=pdo_sqlite',__FILE__],[STDIN,STDOUT,STDERR],$pipes);exit(proc_close($p));}
// Reuse original ACL repository fixtures; the native services and all writes below are production code.
require dirname(__DIR__).'/Unit/learning-access.php';
require_once dirname(__DIR__).'/Fixtures/ParticipationSqlDatabase.php';
use CodingPanda\OjPlatform\Tests\Fixtures\ParticipationSqlDatabase;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\{SqlParticipationRepository,NativeParticipationRepository};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment;
use CodingPanda\OjPlatform\Modules\Classes\Application\{ClassService,ClassStaffPolicy};
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassProblem;
use CodingPanda\OjPlatform\Modules\Contests\Application\{ContestService,ContestStaffPolicy,ContestRankingCalculator,ContestStatisticsCalculator};
use CodingPanda\OjPlatform\Modules\Contests\Domain\Contest;
use CodingPanda\OjPlatform\Modules\Problems\Contract\{ContextLearningProblemProvider,LearningProblem,ProblemAccessContext};
use CodingPanda\OjPlatform\Kernel\Addon\CoreAssessmentParticipation;

final class ParticipationNativeClock implements \CodingPanda\OjPlatform\Shared\Clock\Clock
{public function __construct(public int $epoch){}public function now():DateTimeImmutable{return (new DateTimeImmutable('@'.$this->epoch))->setTimezone(new DateTimeZone('UTC'));}}
final class ParticipationNativeProblems implements ContextLearningProblemProvider
{
    public function __construct(private ClassService $classes,private ContestService $contests){}
    public function findForUserInContext(int $actor,int $id,?ProblemAccessContext $c=null):?LearningProblem
    {
        $allowed=$c?->classId()!==null?$this->classes->canViewProblem($actor,$c->classId(),$id):($c?->contestId()!==null?$this->contests->canViewProblem($actor,$c->contestId(),$id,null):true);
        return $allowed?new LearningProblem($id,'문제 '.$id,'원문','','','',null,[],0,0,true,hash('sha256','problem:'.$id)):null;
    }
    public function findForUser(int $u,int $p):?LearningProblem{return $this->findForUserInContext($u,$p);}
    public function findManyForUser(int $u,array $ids):array{return [];}
    public function catalogForUser(int $u,int $limit=500):array{return [];}
    public function recentForUser(int $u,int $limit=5):array{return [];}
    public function publicCatalog(int $limit=500):array{return [];}
    public function catalogRevision():string{return 'native-fixture';}
}
$checks=0;$assert=static function(bool $ok,string $label)use(&$checks):void{if(!$ok){throw new RuntimeException('FAIL '.$label);}++$checks;echo 'OK '.$label."\n";};
$reject=static function(callable $fn,string $label)use($assert):void{try{$fn();}catch(DomainException){$assert(true,$label);return;}throw new RuntimeException('Expected rejection '.$label);};
$db=new ParticipationSqlDatabase();$pdo=$db->pdo;
$pdo->exec('CREATE TABLE classes(id INTEGER PRIMARY KEY,assessment_revision INTEGER DEFAULT 0,assessment_config TEXT,deleted_at TEXT); INSERT INTO classes(id) VALUES(1); CREATE TABLE class_assessment_results(id INTEGER PRIMARY KEY,class_id INTEGER,user_id INTEGER,assessment_revision INTEGER,eligible_from TEXT,confirmed TEXT,published TEXT,revision INTEGER,feedback TEXT,teacher_grade TEXT,UNIQUE(class_id,user_id)); CREATE TABLE class_assessment_history(id INTEGER PRIMARY KEY,class_id INTEGER,assessment_revision INTEGER,user_id INTEGER,actor_id INTEGER,event TEXT,reason TEXT,payload TEXT,created_at TEXT)');
$clock=new ParticipationNativeClock(time());$classRepo=new LearningAccessClasses();$classRepo->participants[1]=[30];$classRepo->participantApprovedAt[1][30]=gmdate('Y-m-d H:i:s',$clock->epoch-100);
$users=new LearningAccessUsers();$submissions=new LearningAccessSubmissions();$authorization=new LearningAccessAuthorization();
$classes=new ClassService($classRepo,new ClassStaffPolicy($classRepo,$authorization),$users,new LearningAccessProblems(),$submissions,new LearningAccessGroups(false),$clock);
$assessment=new ClassProblemAssessment($db,$classes,$classRepo,$submissions,$users,$clock);
$judge=new LearningAccessContestJudge();$platform=new LearningAccessContestPlatform();$platform->settings[100]=learningAccessContestSettings(100);$judge->items[100]=new Contest(100,'실제 평가','',gmdate('Y-m-d H:i:s',$clock->epoch+100),gmdate('Y-m-d H:i:s',$clock->epoch+3600),false,false);
$contests=new ContestService($judge,$platform,new ContestStaffPolicy($platform,$authorization),$users,new LearningAccessProblems(),$submissions,new ContestRankingCalculator(),new ContestStatisticsCalculator(),$clock,new LearningAccessGroups(false));
$sources=new SourceRegistry();$leases=new SqlParticipationRepository($db);$service=new ParticipationService($leases,$sources,static fn()=>$clock->epoch);$runs=new NativeParticipationRepository($db);
$enabled=true;$adapter=new CoreAssessmentParticipation($db,$runs,$service,$sources,$classes,$assessment,$contests,new ParticipationNativeProblems($classes,$contests),$clock,$users,static function()use(&$enabled):bool{return $enabled;});
$service->attachParentResourceAuthorizer(static function():never{throw new RuntimeException('A problem must not mint a workspace ticket.');});
$unusedQueries=(new ReflectionClass(\CodingPanda\OjPlatform\Modules\Submissions\Application\SubmissionQueryService::class))->newInstanceWithoutConstructor();
$sources->registerResources('oj-platform',new \CodingPanda\OjPlatform\Kernel\Addon\CoreParticipationResources(new ParticipationNativeProblems($classes,$contests),$unusedQueries,$users));
$definition=['mode'=>'whole','criteria'=>[['name'=>'해결','problems'=>[1000],'levels'=>[['min'=>0,'max'=>0,'score'=>0],['min'=>1,'max'=>1,'score'=>10]]]],'practice'=>[]];
$draft=['source'=>'core-classes','assignment'=>1,'deployment'=>'draft'];
$assert(str_contains($assessment->participationPanel(10,1,true),'data-ojp-participation-settings'),'teacher settings in original class assessment');
$reject(fn()=>$assessment->save(10,1,0,$definition,'','',true),'unbounded new deployment fails before commit');
$assert((int)$db->value('SELECT assessment_revision FROM classes WHERE id=1')===0&&$db->value('SELECT COUNT(*) FROM class_assessment_results')===0,'pin failure rolls native deployment and assignment back');
$assessment->save(10,1,0,$definition,'',gmdate('Y-m-d H:i:s',$clock->epoch+3600),true);
$scope=$draft;$scope['deployment']=1;$assert($runs->deployment($scope)['status']==='pinned'&&$service->policy(10,$scope)['pinnedRevision']===1,'class publish atomically pins recommended policy');
$reject(fn()=>$classes->validateSubmission(30,1,1000),'direct class submit before explicit native start denied');
$enabled=false;$classes->validateSubmission(30,1,1000);$assert(!$service->prepare(30,$scope,'native:feature-off')['managed']&&$runs->currentRun($scope,30)===null,'module OFF before native start never auto-adopts pinned yet unstarted learner');$enabled=true;
$reject(fn()=>$adapter->command(40,['scope'=>$scope,'operation'=>'start','requestId'=>'native:spoof']),'unassigned student cannot start');
$active=$adapter->command(30,['scope'=>$scope,'operation'=>'start','requestId'=>'native:class-start']);$context=$active['participation']['context'];$assert($active['managed']&&$runs->findRun($context)['reservationId']===$active['reservationId'],'explicit class start binds persisted native generation');
$assert($service->guard(30,['kind'=>'route','key'=>'problems.show','method'=>'GET','parameters'=>['problem_id'=>1000],'query'=>['class_id'=>1]])['classification']==='allowed_resource','actual class required problem resolver does not treat native class context as workspace ticket request');
$assert($service->guard(30,['kind'=>'action','key'=>'oj_submit_submission','method'=>'POST','body'=>['problem_id'=>1000,'class_id'=>1]])['allowed'],'actual class required submit operation keeps exact native class context');
$assert(!$service->guard(30,['kind'=>'route','key'=>'problems.show','method'=>'GET','parameters'=>['problem_id'=>1000],'query'=>['class_id'=>2]])['allowed'],'same problem under another class context is denied');
$enabled=false;$assert($service->resume(30,$context)['managed'],'module OFF preserves already controlled native recovery');$reject(fn()=>$service->savePolicy(10,$draft,Policy::defaults(),1,'native:disabled-save'),'module OFF refuses new teacher policy changes');$enabled=true;
$classes->validateSubmission(30,1,1000);$assert($runs->findRun($context)['status']==='active','one solution admission never ends whole assessment');
$again=$adapter->command(30,['scope'=>$scope,'operation'=>'start','requestId'=>'native:class-retry']);$assert($again['participation']['id']===$active['participation']['id'],'native start retry preserves original generation');
$monitor=$service->monitor(10,$scope);$assert(count($monitor['items'])===1&&$monitor['items'][0]['student']===30,'original teacher roster drives monitor');
$reject(fn()=>$service->monitor(30,$scope),'student cannot inspect teacher monitoring');
$leaseBefore=$runs->findRun($context);$service->command(10,['operation'=>'release','participationId'=>$active['reservationId'],'requestId'=>'release:class','reason'=>'교사 확인']);$classes->validateSubmission(30,1,1000);
$assert($runs->findRun($context)===$leaseBefore,'teacher control release never closes native run');
$finished=$adapter->command(30,['scope'=>$scope,'operation'=>'finish','requestId'=>'native:class-finish']);$assert(!$finished['managed']&&$runs->findRun($context)['status']==='finished','explicit finish ends only common participation and seals native generation');
$reject(fn()=>$classes->validateSubmission(30,1,1000),'finished class assessment rejects new solution');
$adapter->command(30,['scope'=>$scope,'operation'=>'finish','requestId'=>'native:class-finish-retry']);$assert($runs->findRun($context)['revision']===2,'finish receipt retries are idempotent');
$classRepo->problemItems[1][]=new ClassProblem(1001,1,true,null,null);$classes->validateSubmission(30,1,1001);$assert(true,'ordinary class practice problem outside deployed assessment unchanged');
$contestDraft=['source'=>'core-contests','assignment'=>100,'deployment'=>'draft'];$reject(fn()=>$adapter->command(30,['scope'=>$contestDraft,'operation'=>'apply','requestId'=>'native:apply-spoof']),'student cannot apply contest rules');
$applied=$adapter->command(10,['scope'=>$contestDraft,'operation'=>'apply','requestId'=>'native:apply']);$contestScope=$applied['scope'];$assert($runs->deployment($contestScope)['legacyStudents']===[],'prestart explicit opt-in pins actual problem version without teacher startNow');
$reject(fn()=>$adapter->command(30,['scope'=>$contestScope,'operation'=>'start','requestId'=>'native:early']), 'contest prestart blocks student native timer');
$clock->epoch+=101;$reject(fn()=>$contests->validateSubmission(30,100,1000,0,'127.0.0.1'),'contest direct submit before explicit start denied');
$started=$adapter->command(30,['scope'=>$contestScope,'operation'=>'start','requestId'=>'native:contest-start']);$contests->validateSubmission(30,100,1000,0,'127.0.0.1');$assert($started['managed'],'contest original IP/membership admission preserved after start');
$reject(fn()=>$contests->validateSubmission(30,100,1001,0,'127.0.0.1'),'unassigned contest problem remains denied');
$adapter->command(30,['scope'=>$contestScope,'operation'=>'finish','requestId'=>'native:contest-finish']);$reject(fn()=>$contests->validateSubmission(30,100,1000,0,'127.0.0.1'),'finished contest run seals new submission');
$assert($judge->items[100]->startsAt()===gmdate('Y-m-d H:i:s',$clock->epoch-1)&&$db->value('SELECT COUNT(*) FROM class_assessment_results')==1,'common lifecycle does not change native schedule or grading rows');
$classRepo->problemItems[1]=array_slice($classRepo->problemItems[1],0,1);$enabled=false;$assessment->save(10,1,1,$definition,'','',true,'기능 OFF 원본 배포');$legacyScope=$scope;$legacyScope['deployment']=2;
$assert($runs->deployment($legacyScope)===null,'module OFF new native publication stays legacy without fake common pin');$classes->validateSubmission(30,1,1000);$enabled=true;$classes->validateSubmission(30,1,1000);$assert(true,'enabling module later never adopts previously published legacy revision');
$assessment->save(10,1,2,$definition,'',gmdate('Y-m-d H:i:s',$clock->epoch+3600),true,'새 규칙 배포');$expiryScope=$scope;$expiryScope['deployment']=3;
$new=$adapter->command(30,['scope'=>$expiryScope,'operation'=>'start','requestId'=>'native:expiry-start']);$nativeBefore=$runs->currentRun($expiryScope,30);$clock->epoch+=3601;
$result=$service->monitor(10,$expiryScope);$assert(!$service->state(30)['managed']&&$result['items'][0]['focus']['connection']==='unknown'&&$runs->currentRun($expiryScope,30)===$nativeBefore,'expired unfinalized native keeps original run but has no current-away or stale connection alarm');
$reject(fn()=>$service->resume(30,array_replace($new['participation']['context'],['attempt'=>'invented'])),'invented class native generation cannot recover a real participation');
echo 'PASS '.$checks." core native participation checks\n";
