<?php
declare(strict_types=1);
if(!extension_loaded('pdo_sqlite')){$p=proc_open([PHP_BINARY,'-d','extension=pdo_sqlite',__FILE__],[STDIN,STDOUT,STDERR],$pipes);exit(proc_close($p));}
// Original ACL/quiz grading fixtures; native quiz and participation SQL/domain code are production.
require dirname(__DIR__).'/Unit/quizzes.php';
require_once dirname(__DIR__).'/Fixtures/ParticipationSqlDatabase.php';
require_once dirname(__DIR__).'/Fixtures/QuizParticipationDatabase.php';

use CodingPanda\OjPlatform\Tests\Fixtures\{ParticipationSqlDatabase,QuizParticipationDatabase};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\{SqlParticipationRepository,NativeParticipationRepository};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\{WordPressQuizRepository,ProblemPlatformDatabase};
use CodingPanda\OjPlatform\Kernel\Addon\CoreQuizParticipation;
use CodingPanda\OjPlatform\Kernel\Composition\ProblemsBundle;

$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok){throw new RuntimeException($label);}++$checks;};
$reject=static function(callable $operation,string $label)use($check):void{try{$operation();}catch(DomainException){$check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);};
$db=new ParticipationSqlDatabase();$pdo=$db->pdo;$wp=new QuizParticipationDatabase($pdo);$nativeQuiz=new WordPressQuizRepository(new ProblemPlatformDatabase($wp));
$quiz=new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizService($nativeQuiz,$catalog,$quizAccess,new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader());
$id=new \CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId(1000);$old=$quiz->publish(1,$id,quizDefinition('기존 퀴즈',10));
$oldAttempt=$quiz->start(2,$id,str_repeat('1',64));$quiz->submit(2,$id,$oldAttempt->id(),[]);
$oldSnapshot=$db->rows('SELECT * FROM quiz_attempt_summaries');
$clock=time();$sources=new SourceRegistry();$store=new SqlParticipationRepository($db);$common=new ParticipationService($store,$sources,static function()use(&$clock):int{return $clock;});
$bundle=new ProblemsBundle(new \CodingPanda\OjPlatform\Modules\Problems\Module(new \CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry('quiz-native-schemas',\CodingPanda\OjPlatform\Modules\PlatformDb\Contract\SchemaTableDefinition::class),[]),[
    \CodingPanda\OjPlatform\Modules\Problems\Application\QuizService::class=>$quiz,
    \CodingPanda\OjPlatform\Modules\Problems\Contract\QuizRepository::class=>$nativeQuiz,
    \CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService::class=>$catalog,
]);
$featureOn=true;
$adapter=new CoreQuizParticipation($common,$sources,$db,$bundle,['api'=>'/common','nonce'=>'fixture','quizScript'=>'/quiz.js'],null,static function()use(&$featureOn):bool{return $featureOn;});$runs=new NativeParticipationRepository($db);
// Browser fixtures reuse the actual native SQL/domain setup without executing the scenario below.
if(defined('OJ_QUIZ_PARTICIPATION_SETUP_ONLY')&&OJ_QUIZ_PARTICIPATION_SETUP_ONLY){return;}
$reject(fn()=>$quiz->publish(1,$id,quizDefinition('기한 없는 새 게시',10)),'Controlled timeless publication is rejected.');
$check($nativeQuiz->published($id)->id()===$old->id()&&$db->value('SELECT COUNT(*) FROM assessment_participation_native_deployments')===0,'Invalid policy leaves the old native publication and no required marker.');
$policy=Policy::defaults();$policy['monitoring']=false;$policy['restrictionExpiresAt']=Policy::stamp($clock+30);
$common->savePolicy(1,CoreQuizParticipation::scope(1000),$policy,0,'quiz-native-policy');
$pdo->exec("CREATE TRIGGER fail_quiz_pin BEFORE INSERT ON assessment_participation_policies WHEN NEW.pinned=1 BEGIN SELECT RAISE(ABORT,'pin unavailable'); END");
$reject(fn()=>$quiz->publish(1,$id,quizDefinition('실제 pin 장애',10)),'A real SQL pin failure rejects publication.');
$check($nativeQuiz->published($id)->id()===$old->id()&&$db->value('SELECT COUNT(*) FROM assessment_participation_native_deployments')===0,'Native revision and common pending marker roll back together.');
$pdo->exec('DROP TRIGGER fail_quiz_pin');
$published=$quiz->publish(1,$id,quizDefinition('공통 참여 퀴즈',10));$scope=CoreQuizParticipation::scope(1000,$published->id());
$check($runs->deployment($scope)['pin']===1&&$common->policy(1,$scope)['pinnedRevision']===1,'Actual native publication and immutable policy pin succeed together.');
$check($oldSnapshot===$db->rows('SELECT * FROM quiz_attempt_summaries'),'Publishing changes no original attempt, answers or scores.');
$config=$quiz->participationConfiguration(2,$id,'student');$check($config['scope']===$scope&&!$config['policy']['monitoring'],'The actual student detail reads the pinned OFF policy.');
$check(!$common->state(2)['managed'],'Reading the real intro does not start common or native participation.');
$attempt=$quiz->start(2,$id,str_repeat('2',64));$state=$common->state(2);$native=$scope+['student'=>2,'attempt'=>$attempt->id()];
$check($state['managed']&&$state['participation']['context']===$native&&$runs->findRun($native)['reservationId']===$state['reservationId'],'Native start atomically records the reservation and binds the real attempt ID.');
$check($common->events(2,$state['reservationId'],[])['collected']===false,'Monitoring OFF does not collect observations or block the quiz.');
$check($quiz->start(2,$id,str_repeat('3',64))->id()===$attempt->id(),'A native start retry resumes the same attempt.');
$check($common->guard(2,['kind'=>'action','key'=>'oj_quiz_submit_attempt','method'=>'POST','body'=>['problem_id'=>1000,'attempt_id'=>$attempt->id()]])['allowed'],'The original authenticated submit action is admitted.');
$check(!$common->guard(2,['kind'=>'route','key'=>'quizzes.statistics','method'=>'GET','parameters'=>['problem_id'=>1000]])['allowed'],'Unlisted answer/statistics entry is rejected.');
$check(count($common->monitor(1,$scope,['nativeCursor'=>''])['items'])===1,'The native started roster and initial empty UI cursor drive the teacher monitor.');
$reject(fn()=>$common->monitor(2,$scope),'Students cannot read teacher monitoring.');
$before=$db->row('SELECT * FROM quiz_attempt_summaries WHERE id=%d',[$attempt->id()]);
$common->command(1,['operation'=>'release','participationId'=>$state['reservationId'],'requestId'=>'quiz-teacher-release','reason'=>'교사 확인']);
$check($before===$db->row('SELECT * FROM quiz_attempt_summaries WHERE id=%d',[$attempt->id()]),'Teacher release changes no native answer, start time or score.');
$graded=$quiz->submit(2,$id,$attempt->id(),[]);$check($graded->status()==='graded'&&$runs->findRun($native)['status']==='finished','Original grading and finalization finish the exact common native run.');
$check($quiz->submit(2,$id,$attempt->id(),[])->id()===$graded->id(),'The real final submit remains idempotent.');
$reservation=$adapter->prepare(2,$published,str_repeat('4',64),null);$late=$nativeQuiz->startAttempt($published,2,str_repeat('4',64));$beforeLate=$db->row('SELECT * FROM quiz_attempt_summaries WHERE id=%d',[$late->id()]);$clock+=31;
$adapter->begun(2,$late,$reservation,null);$recovered=$common->resume(2,$scope+['student'=>2,'attempt'=>$late->id()]);
$check(!$recovered['managed']&&$recovered['participation']['status']==='expired'&&$recovered['participation']['context']['attempt']===$late->id(),'Expired preparation recovers only its durably recorded native attempt without reapplying restrictions.');
$check($beforeLate===$db->row('SELECT * FROM quiz_attempt_summaries WHERE id=%d',[$late->id()]),'Recovery never resets native start time or creates another attempt.');
$updated=$policy;$updated['restrictionExpiresAt']=Policy::stamp($clock+600);$common->savePolicy(1,CoreQuizParticipation::scope(1000),$updated,1,'quiz-new-version-policy');
$target=$quiz->publish(1,$id,quizDefinition('교사 재적용 새 버전',10,protectPublished:false));
$reapply=new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizReapplyService($nativeQuiz,$nativeQuiz,$quizAccess,new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader(),new \CodingPanda\OjPlatform\Modules\Jobs\Application\JobManager($jobDefinitions,new \CodingPanda\OjPlatform\Modules\Jobs\Application\IdempotencyKeyFactory(),$jobVault,$jobQueue));
$replacement=$reapply->execute(1,['problem_id'=>1000,'source_revision_id'=>$published->id(),'target_revision_id'=>$target->id(),'original_attempt_id'=>$late->id(),'original_attempt_key'=>$late->attemptKey(),'source_content_hash'=>$published->contentHash(),'target_content_hash'=>$target->contentHash(),'mode'=>'in_progress']);
$replacementId=$replacement['created_attempt_id'];$replacementRow=$db->row('SELECT * FROM quiz_attempt_summaries WHERE id=%d',[$replacementId]);
$check(!$common->state(2)['managed']&&$quiz->participationConfiguration(2,$id,'student')['needsPrepare'],'Teacher replacement is a real native generation requiring explicit continue, without automatically starting control.');
$reject(fn()=>$quiz->attempt(2,$id),'Reading an unprepared replacement never starts common participation.');
$continued=$quiz->start(2,$id,str_repeat('5',64));
$check($continued->id()===$replacementId&&$replacementRow===$db->row('SELECT * FROM quiz_attempt_summaries WHERE id=%d',[$replacementId])&&$common->state(2)['managed'],'Explicit continue binds that exact replacement without a new native attempt or start-time change.');
$featureOn=false;$quiz->attempt(2,$id);$check($common->state(2)['managed'],'Disabling new participation setup preserves the existing native-bound policy until its own end/expiry.');
$legacyOff=$quiz->start(4,$id,str_repeat('6',64));$check(!$common->state(4)['managed'],'A new native attempt while the module is off uses the original unmanaged path.');
$featureOn=true;
$check($quiz->participationConfiguration(4,$id,'student')===null&&$quiz->start(4,$id,str_repeat('7',64))->id()===$legacyOff->id()&&!$common->state(4)['managed'],'Re-enabling cannot silently adopt an actual attempt started in the original mode.');
$featureOn=false;$unmanaged=$quiz->publish(1,$id,quizDefinition('기능 사용 안 함 게시',10));$featureOn=true;
$check($runs->deployment(CoreQuizParticipation::scope(1000,$unmanaged->id()))===null,'Publication while the feature is off creates no participation marker or pin.');
echo 'PASS '.$checks." actual Quiz participation checks\n";
