<?php
declare(strict_types=1);
// Actual native SQLite Store + actual platform service/gateway. No WordPress or external AI.
require __DIR__ . '/participation.php';
spl_autoload_register(static function (string $class): void {
    foreach (['CodingPanda\\OjPlatform\\Modules\\'=>'modules/', 'CodingPanda\\OjPlatform\\Kernel\\'=>'src/Kernel/', 'CodingPanda\\OjPlatform\\AddonApi\\V1\\'=>'src/AddonApi/V1/'] as $prefix=>$path) {
        if(str_starts_with($class,$prefix)){$file=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/'.$path.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($file))require_once $file;}
    }
});

use OJ\EssayInterview\{Participation,Store};
use OJ\EssayInterview\Core\Plugin;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;

$checks=0;$clock=time();
$sources=new SourceRegistry();$sources->register('oj-essay-interview',[Participation::class,'source']);
$commonStore=new MemoryParticipationRepository();
$common=new ParticipationService($commonStore,$sources,static function()use(&$clock):int{return $clock;});
$realGateway=new AddonParticipationGateway('oj-essay-interview',$common);
$realRuntime=new class($realGateway) implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public function __construct(private object $gateway){}
    public function participation():object{return $this->gateway;}
    public function contexts():?object{return $GLOBALS['essayContextGateway']??null;}
    public function assessmentWorkflow():object{return $GLOBALS['essayPublicationGateway'];}
};
(new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$realRuntime);
$GLOBALS['actor']=1;$GLOBALS['admin']=true;
$native=deployed(1,'실제 플랫폼 참여 통합',$rubric,2,[6],['durationMinutes'=>40]);
$row=Store::row($native,6);$target=(int)$row['target_id'];
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'pending'],['id'=>$target]);
$draftScope=Participation::scope($native);$scope=Participation::scope($native,$target);
$policy=Policy::defaults();$policy['monitoring']=false;$policy['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',$clock+20);
$saved=$realGateway->savePolicy(1,$draftScope,$policy,0,'essay-native-policy-0001');
$pin=$realGateway->freezePolicy(1,$scope,$saved['revision'],'essay-native-freeze-0001');
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>(string)$pin['pinnedRevision']],['id'=>$target]);
check_participation($pin['pinnedRevision']===1,'Real source policy is pinned to the native deployment.');
$GLOBALS['actor']=6;$GLOBALS['admin']=false;
$intro=Store::session($native,6);
check_participation($intro['participation']['managed']&&$intro['participation']['policy']['monitoring']===false,'The actual intro reads the pinned OFF policy.');
$started=Store::advance($native,6,0,null,1);
check_participation(!is_wp_error($started)&&$started['status']==='active'&&$started['participation']['participation']['status']==='active','Actual native start is reserved then bound through the real platform service.');
$participation=$started['participation']['participation'];
$disabled=$realGateway->events(6,$participation['id'],[]);
check_participation($disabled['collected']===false&&$commonStore->events($participation['id'])===[],'Monitoring OFF sends no stored observations while the native attempt remains active.');
$allowed=$realGateway->guard(6,['kind'=>'rest','key'=>'/oj-essay-interview/v1/assignments/'.$native.'/advance','path'=>'/oj-essay-interview/v1/assignments/'.$native.'/advance','method'=>'POST']);
check_participation($allowed['allowed']&&$allowed['classification']==='assessment_required','The real central guard permits the native answer operation.');
$forbidden=$realGateway->guard(6,['kind'=>'route','key'=>'problems.index','path'=>'/problems','method'=>'GET']);
check_participation(!$forbidden['allowed']&&$forbidden['status']===423&&$forbidden['returnUrl']==='/oj-addons/oj-essay-interview/learn?assignment_id='.$native,'The central guard blocks an unlisted platform route and returns the exact native recovery URL.');
$engine=$realGateway->guard(6,['kind'=>'rest','key'=>'essay.chat.help','purpose'=>'ai_support','path'=>'/oj-essay-interview/v1/assignments/'.$native.'/help','method'=>'POST']);
check_participation($engine['allowed'],'The native question/clarification engine remains available when general AI assistance is disabled.');
$aiPayload=['taskKey'=>\OJ\EssayInterview\InterviewAI::TASK_KEY,'mode'=>'socratic_question','request'=>['kind'=>'rest','path'=>'/oj-essay-interview/v1/assignments/'.$native.'/advance','method'=>'POST']];
$aiContext=$scope+['student'=>6,'attempt'=>(string)$row['attempt']];
check_participation(Participation::source(6,$aiContext,'ai.authorize',$aiPayload)['aiTaskAllowed'],'The original assessment question task is authorized by its exact native request and internal mode.');
$aiPayload['mode']='draft_rubric';
check_participation(!Participation::source(6,$aiContext,'ai.authorize',$aiPayload)['aiTaskAllowed'],'An authoring mode cannot inherit the essential assessment exception.');
$aiPayload['mode']='socratic_question';$aiPayload['taskKey']='addon.other.tutor';
check_participation(!Participation::source(6,$aiContext,'ai.authorize',$aiPayload)['aiTaskAllowed'],'Another AI task cannot inherit the native engine exception.');
$aiPayload['taskKey']=\OJ\EssayInterview\InterviewAI::TASK_KEY;$aiPayload['request']['path']='/oj-essay-interview/v1/assignments/'.($native+1).'/advance';
check_participation(!Participation::source(6,$aiContext,'ai.authorize',$aiPayload)['aiTaskAllowed'],'The essential engine exception is scoped to the current native assessment.');
$before=Store::row($native,6);$clock+=21;
check_participation($realGateway->state(6)['managed']===false,'The fixed common policy deadline releases restrictions.');
$after=Store::row($native,6);
check_participation($before===$after&&$after['status']==='active','Common expiry changes no native answer, timer, turn, grade or submission.');
$resumed=Store::session($native,6);
check_participation(!is_wp_error($resumed)&&$resumed['status']==='active'&&$resumed['participation']['participation']['status']==='expired','The native assessment continues after common expiry.');
$request=$realGateway->guard(6,['kind'=>'route','key'=>'problems.index','path'=>'/problems','method'=>'GET']);
check_participation($request['allowed']&&!$request['managed'],'Expired access control no longer blocks platform pages.');
$wpdb->update('wp_oj_essay_sessions',['status'=>'graded','finished_at'=>gmdate('Y-m-d H:i:s')],['id'=>(int)$row['id']]);
Store::session($native,6);Store::session($native,6);
check_participation(Store::row($native,6)['status']==='graded','Repeated native result reads are idempotent after policy expiry.');
$GLOBALS['actor']=1;$GLOBALS['admin']=true;
$recover=deployed(1,'시작 연결 복구',$rubric,2,[7],['durationMinutes'=>40]);
$recoverRow=Store::row($recover,7);$recoverTarget=(int)$recoverRow['target_id'];
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'pending'],['id'=>$recoverTarget]);
$required=Policy::defaults();$required['fullscreen']='required';
$realGateway->savePolicy(1,Participation::scope($recover),$required,0,'essay-recovery-policy-0001');
$realGateway->freezePolicy(1,Participation::scope($recover,$recoverTarget),1,'essay-recovery-freeze-0001');
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'1'],['id'=>$recoverTarget]);
$GLOBALS['actor']=7;$GLOBALS['admin']=false;
$unsupported=Store::advance($recover,7,0,null,1);
check_participation(is_wp_error($unsupported)&&$unsupported->get_error_data()['status']===409,'Unsupported fullscreen fails the real preflight before native timing.');
$unstarted=Store::row($recover,7);
check_participation($unstarted['status']==='assigned'&&$unstarted['started_at']===null&&$unstarted['deadline_at']===null,'Failed preflight changes no native start or deadline.');
$_SERVER['HTTP_X_OJP_FULLSCREEN_SUPPORTED']='true';$_SERVER['HTTP_X_OJP_FULLSCREEN_READY']='true';
$fault=new class($realGateway) {
    public bool $failed=false;
    public function __construct(private object $gateway){}
    public function __call(string $name,array $arguments):mixed {if($name==='begin'&&!$this->failed){$this->failed=true;throw new DomainException('Fixture begin failure',503);}return $this->gateway->$name(...$arguments);}
};
$faultRuntime=new class($fault) implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public function __construct(private object $gateway){}
    public function participation():object{return $this->gateway;}
    public function contexts():?object{return $GLOBALS['essayContextGateway']??null;}
    public function assessmentWorkflow():object{return $GLOBALS['essayPublicationGateway'];}
};
(new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$faultRuntime);
$scheduleCount=count($GLOBALS['scheduled']??[]);
$failed=Store::advance($recover,7,0,null,1);
$committed=Store::row($recover,7);
check_participation(is_wp_error($failed)&&$failed->get_error_data()['status']===503&&$committed['status']==='pending','A binding outage leaves the real committed run recoverable immediately.');
check_participation($committed['started_at']!==null&&$committed['deadline_at']!==null&&$committed['lease_token']===null,'Only this request worker lease is released; original native start/deadline remain.');
check_participation(count($GLOBALS['scheduled']??[])>$scheduleCount,'The original native deadline worker is scheduled even when common bind fails.');
$reserved=$realGateway->state(7)['participation'];
check_participation($reserved['status']==='prepared','The common reservation continues guarding the committed native start.');
$recovered=Store::session($recover,7);
check_participation(!is_wp_error($recovered)&&$recovered['participation']['participation']['id']===$reserved['id']&&$recovered['participation']['participation']['status']==='active','Read recovery binds the same reservation and exact native generation.');
$retried=Store::advance($recover,7,0,null,1);
check_participation(!is_wp_error($retried)&&$retried['status']==='active','The original pending question can be retried immediately after recovery.');
$retriedRow=Store::row($recover,7);
check_participation($retriedRow['started_at']===$committed['started_at']&&$retriedRow['deadline_at']===$committed['deadline_at']&&(int)$retriedRow['attempt']===1,'A retry never resets the timer or creates another native attempt.');
$GLOBALS['actor']=1;$GLOBALS['admin']=true;
$released=$realGateway->command(1,['operation'=>'release','participationId'=>$reserved['id'],'requestId'=>'essay-recovery-release-0001','reason'=>'기술 문제 복구']);
check_participation($released['participation']['status']==='released','The original teacher can release the exact student participation.');
$GLOBALS['actor']=7;$GLOBALS['admin']=false;
$continued=Store::session($recover,7);
check_participation($continued['participation']['configured']&&$continued['participation']['participation']['status']==='released'&&$continued['status']==='active','Released control never falls back to mandatory legacy observation or ends the native exam.');
unset($_SERVER['HTTP_X_OJP_FULLSCREEN_SUPPORTED'],$_SERVER['HTTP_X_OJP_FULLSCREEN_READY']);
(new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$realRuntime);
$GLOBALS['actor']=1;$GLOBALS['admin']=true;$GLOBALS['workflowLearner']=true;
$self=deployed(1,'교사 본인 참여와 복구',$rubric,2,[1],['durationMinutes'=>40]);
$selfRow=Store::row($self,1);$selfTarget=(int)$selfRow['target_id'];
\OJ\EssayInterview\Roster::$classes['group:g3'][]=1;
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'pending','context_type'=>'group','context_id'=>'g3'],['id'=>$selfTarget]);
$selfPolicy=Policy::defaults();$selfPolicy['restrictionExpiresAt']=Policy::stamp($clock+600);
$realGateway->savePolicy(1,Participation::scope($self),$selfPolicy,0,'essay-teacher-self-policy');
$realGateway->freezePolicy(1,Participation::scope($self,$selfTarget),1,'essay-teacher-self-pin');
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'1'],['id'=>$selfTarget]);
$selfStarted=Store::advance($self,1,0,null,1);
check_participation(!is_wp_error($selfStarted)&&$selfStarted['status']==='active'&&$realGateway->state(1)['managed'],'A teacher with the original learner grant starts their own real assigned attempt without a role bypass.');
$other=Participation::scope($recover,$recoverTarget)+['student'=>7];
reject_participation(fn()=>Participation::source(1,$other,'prepare'),403,'A teacher cannot prepare another student participation by using teacher permissions.');
$selfLease=$realGateway->state(1)['participation'];$selfBefore=Store::row($self,1);
$selfReleased=$realGateway->command(1,['operation'=>'release','participationId'=>$selfLease['id'],'requestId'=>'essay-teacher-self-release','reason'=>'본인 참여 복구']);
check_participation($selfReleased['participation']['status']==='released'&&Store::row($self,1)===$selfBefore,'Scoped self recovery releases common restrictions without changing the native teacher-student attempt.');
foreach(['expired','released']as$terminal){
    $GLOBALS['actor']=1;$GLOBALS['admin']=true;
    $lateId=deployed(1,'준비 종료 뒤 원본 복구 '.$terminal,$rubric,2,[6],['durationMinutes'=>40]);
    $lateRow=Store::row($lateId,6);$lateTarget=(int)$lateRow['target_id'];$lateScope=Participation::scope($lateId,$lateTarget);
    $wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'pending'],['id'=>$lateTarget]);
    $latePolicy=Policy::defaults();$latePolicy['restrictionExpiresAt']=Policy::stamp($clock+($terminal==='expired'?10:600));
    $realGateway->savePolicy(1,Participation::scope($lateId),$latePolicy,0,'essay-late-policy-'.$terminal);
    $realGateway->freezePolicy(1,$lateScope,1,'essay-late-pin-'.$terminal);
    $wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'1'],['id'=>$lateTarget]);
    $fault->failed=false;(new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$faultRuntime);
    $GLOBALS['actor']=6;$GLOBALS['admin']=false;$failed=Store::advance($lateId,6,0,null,1);$beforeLate=Store::row($lateId,6);
    $prepared=$realGateway->state(6)['participation'];
    check_participation(is_wp_error($failed)&&$beforeLate['participation_reservation_id']===$prepared['id'],'The native start transaction durably records the exact reservation before an injected bind outage: '.$terminal);
    if($terminal==='expired'){$clock+=11;}else{$GLOBALS['actor']=1;$GLOBALS['admin']=true;$realGateway->command(1,['operation'=>'release','participationId'=>$prepared['id'],'requestId'=>'essay-release-prepared-native','reason'=>'시작 연결 복구']);}
    $GLOBALS['actor']=6;$GLOBALS['admin']=false;
    $lateView=Store::session($lateId,6);
    check_participation(!is_wp_error($lateView)&&$lateView['participation']['participation']['status']===$terminal&&$lateView['participation']['participation']['context']['attempt']==='1'&&Store::row($lateId,6)===$beforeLate,'An ended prepared lease recovers only its original native run and leaves answers/time unchanged: '.$terminal);
    $continuedLate=Store::advance($lateId,6,0,null,1);$afterLate=Store::row($lateId,6);
    check_participation(!is_wp_error($continuedLate)&&$afterLate['status']==='active'&&$afterLate['started_at']===$beforeLate['started_at']&&$afterLate['deadline_at']===$beforeLate['deadline_at'],'Native question generation continues without reapplying fullscreen or control after '.$terminal.' preparation.');
}
// Native answer acceptance ends common access control before fallible AI grading.
require_once dirname((new ReflectionClass(Store::class))->getFileName()).'/SocraticAI.php';
function completionFixture(int $limit=2,bool $socratic=false):array {
    global $wpdb,$rubric,$clock,$realGateway,$realRuntime;
    (new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$realRuntime);
    $GLOBALS['actor']=1;$GLOBALS['admin']=true;
    $criteria=$rubric;
    if($socratic){foreach($criteria as&$criterion){$criterion['standardCodes']=['9정05-01'];foreach($criterion['levels']as&$level){$level['achievementLevel']='등록 수행 '.$level['score'];}unset($level);}unset($criterion);}
    $id=deployed(1,'최종 접수와 AI 채점 분리',$criteria,$socratic?0:$limit,[6],['durationMinutes'=>40]);
    if($socratic){$raw=$wpdb->get_row('SELECT * FROM wp_oj_essay_assignments WHERE id='.$id,ARRAY_A);$p=Store::policy($raw);$p['dialoguePolicy']=['kind'=>'socratic','version'=>1];$p['standards']=[['code'=>'9정05-01','text'=>'상황의 판단 근거를 설명한다.']];$plan=['kind'=>'socratic','version'=>1,'criteria'=>[['evidence'=>'비공개 판단 범위','publicContext'=>'공개 상황에서 두 선택을 비교해 보세요.']]];$wpdb->update('wp_oj_essay_assignments',['mode'=>'socratic','rubric'=>wp_json_encode($p),'settings'=>wp_json_encode(['engine'=>3]),'blueprint'=>wp_json_encode($plan)],['id'=>$id]);}
    $row=Store::row($id,6);$target=(int)$row['target_id'];$scope=Participation::scope($id,$target);
    $wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'pending'],['id'=>$target]);
    $policy=Policy::defaults();$policy['restrictionExpiresAt']=Policy::stamp($clock+600);
    $realGateway->savePolicy(1,Participation::scope($id),$policy,0,'completion-policy-'.$id);
    $pin=$realGateway->freezePolicy(1,$scope,1,'completion-pin-'.$id);
    $wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>(string)$pin['pinnedRevision']],['id'=>$target]);
    $GLOBALS['actor']=6;$GLOBALS['admin']=false;
    \OJ\EssayInterview\InterviewAI::$respond=static fn()=>['question'=>'현재 생각의 까닭을 설명해 주세요.','basis'=>['criterion'=>'근거','score'=>8]];
    \OJ\EssayInterview\InterviewAI::$asker=static function(string $mode,array $input):array {
        return $mode==='socratic_question'?['criterion'=>$input['eligibleCriteria'][0],'question'=>'이 상황에서 어떤 판단을 하겠어요?','purpose'=>'diagnose','gap'=>'판단 근거']
            :['safe'=>true,'grounded'=>true,'neutral'=>true];
    };
    $started=Store::advance($id,6,0,null,1);
    if(is_wp_error($started)||$started['status']!=='active')throw new RuntimeException('Completion fixture failed to start: '.wp_json_encode($started));
    return ['id'=>$id,'target'=>$target,'scope'=>$scope,'context'=>$scope+['student'=>6,'attempt'=>'1'],'lease'=>$started['participation']['participation'],'row'=>Store::row($id,6)];
}
function completionRelease(array $fixture):void {
    global $realGateway;
    $GLOBALS['actor']=1;$GLOBALS['admin']=true;
    $realGateway->command(1,['operation'=>'release','participationId'=>$fixture['lease']['id'],'requestId'=>'completion-release-'.$fixture['id'],'reason'=>'격리 회귀 다음 사례 준비']);
    $GLOBALS['actor']=6;$GLOBALS['admin']=false;
}
function completionRawLease(array $fixture):array {
    global $commonStore;
    return $commonStore->contextLease(\CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Context::key($fixture['context']));
}
$route=['kind'=>'route','key'=>'problems.index','path'=>'/problems','method'=>'GET'];
$final=completionFixture(1);$endedBeforeAi=false;
check_participation(Participation::source(6,$final['context'],'resume')['native']['state']==='active','A finite final question without its student answer remains active.');
\OJ\EssayInterview\InterviewAI::$respond=static function()use($final,&$endedBeforeAi):array{$endedBeforeAi=completionRawLease($final)['status']==='ended';throw new RuntimeException('Isolated final grading failure');};
$failure=Store::advance($final['id'],6,1,'최종 답변의 원문을 그대로 보존합니다.',1);$finalRow=Store::row($final['id'],6);
check_participation($endedBeforeAi,'The durable final answer releases common access before the first failing grading call.');
check_participation(is_wp_error($failure)&&$finalRow['status']==='pending'&&$finalRow['grade']===null,'AI failure keeps final acceptance pending without inventing a grade.');
check_participation($finalRow['started_at']===$final['row']['started_at']&&$finalRow['deadline_at']===$final['row']['deadline_at']&&json_decode($finalRow['transcript'],true)[1]['text']==='최종 답변의 원문을 그대로 보존합니다.','Completion changes neither the original timer nor the durably accepted answer.');
$allow=$realGateway->guard(6,$route);$finalView=Store::session($final['id'],6);
check_participation($allow['allowed']&&!$allow['managed']&&$finalView['participation']['configured']&&!$finalView['participation']['managed']&&$finalView['participation']['participation']['status']==='ended','Unlisted platform navigation is released and the fresh native DTO reports ended while grading is pending.');
$GLOBALS['actor']=1;$GLOBALS['admin']=true;$acceptedMonitor=Participation::source(1,$final['scope'],'monitor');
check_participation($acceptedMonitor['students'][0]['nativeState']==='finished'&&Store::row($final['id'],6)===$finalRow,'The bounded native monitor recognizes a final accepted pending answer without changing its record.');
$GLOBALS['actor']=6;$GLOBALS['admin']=false;
$enginePayload=['taskKey'=>\OJ\EssayInterview\InterviewAI::TASK_KEY,'mode'=>'grade','request'=>['kind'=>'rest','path'=>'/'.\OJ\EssayInterview\Rest::NS.'/assignments/'.$final['id'].'/advance','method'=>'POST']];
check_participation(Participation::source(6,$final['context'],'ai.authorize',$enginePayload)['aiTaskAllowed'],'Final acceptance does not revoke the original essential grading operation.');
\OJ\EssayInterview\InterviewAI::$respond=static fn()=>['grade'=>['rubricVersion'=>2,'items'=>[['label'=>'근거','score'=>0,'max'=>10,'observed'=>false,'reason'=>'등록된 기본 수준','evidence'=>'']],'total'=>0,'max'=>10]];
$retried=Store::advance($final['id'],6,0,null,1);$afterRetry=Store::row($final['id'],6);
check_participation(!is_wp_error($retried)&&$retried['status']==='graded'&&json_decode($afterRetry['grade'],true)['total']===0&&$afterRetry['transcript']===$finalRow['transcript']&&$afterRetry['deadline_at']===$finalRow['deadline_at'],'Retry after access release can finish original grading with no duplicated answer or timer reset.');
$GLOBALS['actor']=1;$GLOBALS['admin']=true;$copy=\OJ\EssayInterview\Authoring::copy($final['id'],1);
$changed=is_wp_error($copy)?$copy:\OJ\EssayInterview\Authoring::saveDesign($copy['id'],1,['revision'=>$copy['revision'],'mode'=>'fixed','limit'=>3,'durationMinutes'=>90,'questions'=>[$rubric[0]['coreQuestions']]]);
$nativeMonitor=Participation::source(1,$final['scope'],'monitor');
check_participation(!is_wp_error($changed)&&$changed['limit']===3&&$nativeMonitor['students'][0]['nativeState']==='finished'&&(int)Store::row($final['id'],6)['question_limit']===1,'Editing a separate teacher draft cannot change the original published attempt completion classification.');
$GLOBALS['actor']=6;$GLOBALS['admin']=false;

$middle=completionFixture(3);
\OJ\EssayInterview\InterviewAI::$respond=static fn()=>throw new RuntimeException('Isolated next-question failure');
$failedMiddle=Store::advance($middle['id'],6,1,'아직 다음 질문을 받을 수 있는 중간 답변입니다.',1);
$deny=$realGateway->guard(6,$route);
check_participation(is_wp_error($failedMiddle)&&Participation::source(6,$middle['context'],'resume')['native']['state']==='active'&&completionRawLease($middle)['status']==='active'&&!$deny['allowed']&&$deny['status']===423,'An ordinary intermediate pending answer retains common access control.');
$GLOBALS['actor']=1;$GLOBALS['admin']=true;$monitor=Participation::source(1,$middle['scope'],'monitor');
check_participation($monitor['students'][0]['nativeState']==='active'&&!isset($monitor['students'][0]['transcript'])&&!isset($monitor['students'][0]['rubric']),'Bounded teacher monitor uses the same nonterminal classification without exposing native text or rubric.');
completionRelease($middle);

$stop=completionFixture(2,true);$stopEndedBeforeAi=false;
\OJ\EssayInterview\InterviewAI::$asker=static function()use($stop,&$stopEndedBeforeAi):array{$stopEndedBeforeAi=completionRawLease($stop)['status']==='ended';throw new RuntimeException('Isolated stop grading failure');};
$stopped=Store::stop($stop['id'],6,1,1,'마치기 전에 보낸 학생 원문입니다.');$stoppedRow=Store::row($stop['id'],6);
check_participation($stopEndedBeforeAi&&is_wp_error($stopped)&&$stoppedRow['closed_reason']==='student_stop'&&$stoppedRow['status']==='pending','The committed student-stop releases control before failed Socratic grading.');
$GLOBALS['actor']=1;$GLOBALS['admin']=true;$stopMonitor=Participation::source(1,$stop['scope'],'monitor');
check_participation($stopMonitor['students'][0]['nativeState']==='finished'&&Store::row($stop['id'],6)===$stoppedRow,'The bounded native monitor recognizes a stopped pending dialogue without reading or exposing its transcript.');
$GLOBALS['actor']=6;$GLOBALS['admin']=false;
check_participation($stoppedRow['started_at']===$stop['row']['started_at']&&$stoppedRow['deadline_at']===$stop['row']['deadline_at']&&json_decode($stoppedRow['transcript'],true)[1]['text']==='마치기 전에 보낸 학생 원문입니다.'&&$stoppedRow['grade']===null,'Student-stop failure preserves its accepted answer, timer and ungraded state.');
$allowedStop=$realGateway->guard(6,$route);$beforeReads=Store::row($stop['id'],6);Store::session($stop['id'],6);Store::session($stop['id'],6);
check_participation($allowedStop['allowed']&&!$allowedStop['managed']&&Store::row($stop['id'],6)===$beforeReads,'Repeated stopped-result reads release navigation without mutating the native record.');
$enginePayload['mode']='socratic_observe';$enginePayload['request']['path']='/'.\OJ\EssayInterview\Rest::NS.'/assignments/'.$stop['id'].'/stop';
check_participation(Participation::source(6,$stop['context'],'ai.authorize',$enginePayload)['aiTaskAllowed'],'Essential Socratic grading remains authorized after the original student-stop.');
\OJ\EssayInterview\InterviewAI::$asker=static function(string $mode,array $input):array{$items=[];foreach($input['criteria']as$i=>$_)$items[]=['criterion'=>$i+1,'state'=>'unobserved','score'=>null,'origin'=>'absent','evidence'=>[],'boundaryEvidence'=>[],'settled'=>false,'gap'=>'추가 확인','reason'=>'독립 수행을 아직 확인하지 못했습니다.'];return['items'=>$items];};
$stopRetried=Store::stop($stop['id'],6,1,1,'마치기 전에 보낸 학생 원문입니다.');$stopAfter=Store::row($stop['id'],6);
check_participation(!is_wp_error($stopRetried)&&$stopRetried['status']==='graded'&&$stopAfter['transcript']===$stoppedRow['transcript']&&$stopAfter['deadline_at']===$stoppedRow['deadline_at']&&json_decode($stopAfter['grade'],true)['total']===null,'Stopped grading can resume without duplicate answers or converting an unobserved proposal to zero.');

$grace=completionFixture(3);
$wpdb->update('wp_oj_essay_sessions',['started_at'=>gmdate('Y-m-d H:i:s',time()-2410),'deadline_at'=>gmdate('Y-m-d H:i:s',time()-10),'last_question_at'=>gmdate('Y-m-d H:i:s',time()-20)],['id'=>(int)$grace['row']['id']]);
$graceRow=Store::row($grace['id'],6);$deny=$realGateway->guard(6,$route);
check_participation(Store::window($graceRow)==='grace'&&Participation::source(6,$grace['context'],'resume')['native']['state']==='active'&&!$deny['allowed'],'The real last-answer grace keeps control while the student can still answer.');
$graceEndedBeforeAi=false;\OJ\EssayInterview\InterviewAI::$respond=static function()use($grace,&$graceEndedBeforeAi):array{$graceEndedBeforeAi=completionRawLease($grace)['status']==='ended';throw new RuntimeException('Isolated grace grading failure');};
$graceFailed=Store::advance($grace['id'],6,1,'유예 안에 도착한 마지막 답변입니다.',1);$graceAfter=Store::row($grace['id'],6);
check_participation($graceEndedBeforeAi&&is_wp_error($graceFailed)&&json_decode($graceAfter['transcript'],true)[1]['text']==='유예 안에 도착한 마지막 답변입니다.'&&$graceAfter['deadline_at']===$graceRow['deadline_at'],'The accepted grace answer ends control before final grading without changing the server deadline.');

echo 'Essay actual common participation: '.$checks." checks passed.\n";
