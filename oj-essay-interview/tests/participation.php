<?php
declare(strict_types=1);
// Actual native SQL/Store/Deployment; the platform gateway is an explicit transport boundary.
define('OJEI_STORE_FIXTURE_ONLY', true);
require __DIR__ . '/store.php';
require_once dirname(__DIR__) . '/src/Participation.php';
require_once dirname(__DIR__) . '/src/Rest.php';

use OJ\EssayInterview\{Participation,Store,Authoring,Deployment};
use OJ\EssayInterview\Core\Plugin;

$checks = 0;
function check_participation(bool $ok, string $reason): void {
    global $checks; ++$checks;
    if (!$ok) { throw new RuntimeException($reason); }
}
function reject_participation(callable $run, int $status, string $reason): void {
    try { $run(); } catch (DomainException $error) { check_participation($error->getCode() === $status, $reason); return; }
    throw new RuntimeException('Not rejected: ' . $reason);
}
$boundary = new class {
    public bool $configured = true, $failFreeze = false, $failBegin = false;
    public array $calls = [], $ended = [];
    public function policy(int $actor,array $scope): array {
        Participation::source($actor,$scope,'policy.read');
        return ['managed'=>$this->configured,'revision'=>1,'pinnedRevision'=>$scope['deployment']==='draft'?null:1,
            'policy'=>['version'=>1,'monitoring'=>false,'access'=>'selected','resources'=>[],'aiHelp'=>false,'fullscreen'=>'optional']];
    }
    public function freezePolicy(int $actor,array $scope,int $revision,string $request): array {
        Participation::source($actor,$scope,'policy.freeze');
        $this->calls[]=['freeze',$scope];
        if($this->failFreeze)throw new DomainException('pin unavailable',503);
        return ['pinnedRevision'=>1];
    }
    public function prepare(int $actor,array $scope,string $request): array {
        $source=Participation::source($actor,$scope+['student'=>$actor],'prepare');
        $this->calls[]=['prepare',$source['native']];
        return ['managed'=>true,'reservationId'=>'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa'];
    }
    public function begin(int $actor,array $context,string $reservation,string $request): array {
        $source=Participation::source($actor,$context,'begin',['reservation'=>['id'=>$reservation]]);
        if($this->failBegin)throw new DomainException('bind unavailable',503);
        check_participation($source['native']['state']==='active','Bind verifies the actual committed native start.');
        $this->calls[]=['begin',$context];return ['managed'=>true];
    }
    public function resume(int $actor,array $context): array {
        $source=Participation::source($actor,$context,'resume');$this->calls[]=['resume',$context];
        $ended=isset($this->ended[wp_json_encode($context)]);
        return ['managed'=>!$ended,'participation'=>['id'=>'participation-'.$context['attempt'],'status'=>$ended?'ended':'active','collectorOwner'=>'core','policy'=>['monitoring'=>false,'fullscreen'=>'optional'],'context'=>$context]];
    }
    public function end(int $actor,array $context,string $request): array {
        $source=Participation::source($actor,$context,'end');
        check_participation($source['native']['state']==='finished','End verifies terminal native state.');
        $this->calls[]=['end',$context];$this->ended[wp_json_encode($context)]=true;return ['managed'=>false];
    }
};
$runtime = new class($boundary) implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public function __construct(private object $boundary){}
    public function participation():object{return $this->boundary;}
    public function contexts():?object{return $GLOBALS['essayContextGateway']??null;}
    public function assessmentWorkflow():object{return $GLOBALS['essayPublicationGateway'];}
};
(new ReflectionProperty(Plugin::class,'runtime'))->setValue(null,$runtime);
$GLOBALS['actor']=1;$GLOBALS['admin']=true;$GLOBALS['workflowLearner']=true;
$legacy=deployed(1,'기존 응시 보존',$rubric,2,[6],['durationMinutes'=>40]);
$GLOBALS['actor']=6;$GLOBALS['admin']=false;
$legacyRow=Store::row($legacy,6,studentView:true);
check_participation(Participation::view($legacyRow)===null&&Participation::prepare($legacyRow)===null,'Configuring a later draft never adopts an old target.');
$target=(int)$legacyRow['target_id'];
$wpdb->update('wp_oj_essay_targets',['participation_policy_revision'=>'1'],['id'=>$target]);
$context=Participation::scope($legacy,$target)+['student'=>6,'attempt'=>'1'];
$source=Participation::source(6,$context,'prepare');
check_participation($source['policyRequired']&&$source['native']['state']==='not_started'&&$source['durationSeconds']===2520,'Monitoring OFF still has an independent native duration and required pin.');
reject_participation(fn()=>Participation::source(6,$context+['extra'=>true],'policy.save'),403,'A learner cannot save the assessment policy.');
$foreign=$context;$foreign['student']=7;
reject_participation(fn()=>Participation::source(6,$foreign,'resume'),403,'A student cannot inspect another participant.');
$stale=$context;$stale['attempt']='2';
reject_participation(fn()=>Participation::source(6,$stale,'resume'),409,'CAS/turn is never accepted as another native attempt.');
$request=['kind'=>'rest','path'=>'/oj-essay-interview/v1/assignments/'.$legacy.'/advance','method'=>'POST'];
check_participation(Participation::source(6,$context,'request',['request'=>$request])['requestAllowed'],'The native answer command stays available.');
$request['path']='/oj-essay-interview/v1/assignments/'.($legacy+1).'/advance';
check_participation(!Participation::source(6,$context,'request',['request'=>$request])['requestAllowed'],'Another assessment command is not required work.');
$before=$wpdb->get_row($wpdb->prepare('SELECT * FROM wp_oj_essay_sessions WHERE assignment_id=%d',$legacy),ARRAY_A);
$view=Store::session($legacy,6);
check_participation($view['participation']['managed']&&$view['status']==='assigned','The learner sees the pinned settings before starting.');
check_participation($before===$wpdb->get_row($wpdb->prepare('SELECT * FROM wp_oj_essay_sessions WHERE assignment_id=%d',$legacy),ARRAY_A),'Settings read does not start a timer or change an answer.');
\OJ\EssayInterview\InterviewAI::$respond=static fn()=>['question'=>'현재 생각의 근거를 설명해 주세요.','basis'=>['criterion'=>'근거','score'=>8]];
$started=Store::advance($legacy,6,0,null,1);
check_participation(!is_wp_error($started)&&$started['status']==='active'&&$started['participation']['managed'],'The real start binds to the common reservation with monitoring OFF: '.wp_json_encode($started));
check_participation(array_column($boundary->calls,0)===['prepare','begin','resume'],'Start reserves before native work, then binds and resumes that same attempt.');
$saved=Store::row($legacy,6,studentView:true);
check_participation($saved['started_at']!==null&&$saved['deadline_at']!==null,'Native start/deadline behavior remains intact.');
$wpdb->update('wp_oj_essay_sessions',['status'=>'graded','finished_at'=>gmdate('Y-m-d H:i:s')],['id'=>(int)$saved['id']]);
$terminalView=Participation::view(Store::row($legacy,6,studentView:true));
check_participation(array_slice(array_column($boundary->calls,0),-2)===['end','resume']&&!$terminalView['managed']&&$terminalView['participation']['status']==='ended','Terminal native work releases the common parent and returns its refreshed terminal DTO.');
$GLOBALS['actor']=1;$GLOBALS['admin']=true;
$scoped=Participation::source(1,Participation::scope($legacy,$target),'monitor');
check_participation($scoped['students']===[['student'=>6,'attempt'=>'1','nativeState'=>'finished']],'Teacher monitoring uses the authorized native latest roster.');
$draft=Authoring::create(1,'배포 원자성');$id=(int)$draft['id'];
$wpdb->update('wp_oj_essay_assignments',['status'=>'design_approved','rubric'=>wp_json_encode(['criteria'=>$rubric,'durationMinutes'=>40]),'mode'=>'fixed'],['id'=>$id]);
$boundary->failFreeze=true;
$failed=Deployment::deploy($id,1,['targets'=>[['type'=>'group','id'=>'g3']],'opensAt'=>null,'closesAt'=>null]);
check_participation(is_wp_error($failed),'A failed publication pin is reported as a failed native publication.');
check_participation(end($boundary->calls)[0]==='freeze','The failure exercised the real publication pin, not input validation.');
check_participation((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM wp_oj_essay_targets WHERE assignment_id=%d',$id))===0,'Failed pin leaves no unmanaged native target.');
echo 'Essay participation: '.$checks." checks passed.\n";
