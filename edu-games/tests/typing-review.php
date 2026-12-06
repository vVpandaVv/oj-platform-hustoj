<?php
declare(strict_types=1);
// D-016: per-learner teacher review (score approval, feedback approval, result publishing) for typing evaluations.
require __DIR__.'/typing-support.php';
use EduGames\Typing\{Repository,Review,Rules,Service};
use EduGames\Rest\Controllers\Typing_Controller;
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
function wp_timezone_string(){return 'Asia/Seoul';}
if(!function_exists('sanitize_textarea_field')){function sanitize_textarea_field($text){return strip_tags((string)$text);}}
$checks=0;
function ck(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function teacher(int $id=1,bool $manage=true):void {$GLOBALS['test_user_id']=$id;$GLOBALS['caps']=$manage?['edu_games_manage']:['edu_games_play'];}
function review_of(int $eid,int $user):array {foreach(Service::results($eid,1,100,true)['rows'] as $row)if($row['userId']===$user)return $row['review'];throw new RuntimeException('missing row '.$user);}
function outcomes(array $result):array {return array_column(array_map(static fn($r)=>[$r['userId'],$r['outcome'].($r['reason']!==''?':'.$r['reason']:'')],$result['results']),1,0);}

$wpdb=new Typing_Test_DB();typing_test_runtime();teacher();
// This suite covers the still-supported native publication path. API 1.16 must
// explicitly report that no common publication record manages this evaluation;
// an absent gateway is unavailable and must never imply legacy permission.
$runtimeProperty=new ReflectionProperty(\EduGames\Addon\AiModelLab\Runtime_Bridge::class,'runtime');
$nativeRuntime=$runtimeProperty->getValue();
$publicationGateway=new class implements Api\AddonAssessmentWorkflowGatewayV1 {
    public bool $managed=false;
    public function deploymentSnapshot(int $actor,array $context):array{throw new LogicException('Native review fixture has no deployment command.');}
    public function publishedResult(int $actor,array $context):array{
        if($actor!==get_current_user_id()||($context['source']??null)!=='edu-games'||($context['student']??null)!==$actor)throw new DomainException('Own publication only.',403);
        return ['context'=>$context,'publicationManaged'=>$this->managed,'publication'=>null,'published'=>false];
    }
    public function publishedResults(int $actor,array $contexts):array{
        if(count($contexts)>100)throw new DomainException('Bounded publication request.',400);
        return array_map(fn(array $context):array=>$this->publishedResult($actor,$context),$contexts);
    }
};
$reviewRuntime=new class($nativeRuntime,$publicationGateway) implements Api\AddonAssessmentWorkflowRuntimeContextV1 {
    public function __construct(private Api\AddonRuntimeContextV1 $native,private Api\AddonAssessmentWorkflowGatewayV1 $workflow){}
    public function contexts():Api\AddonContextGatewayV1{return $this->native->contexts();}
    public function snapshot():Api\AddonRuntimeSnapshotV1{return $this->native->snapshot();}
    public function aiTasks():Api\AddonAiTaskGatewayV1{return $this->native->aiTasks();}
    public function assessmentWorkflow():Api\AddonAssessmentWorkflowGatewayV1{return $this->workflow;}
};
$runtimeProperty->setValue(null,$reviewRuntime);
$GLOBALS['test_user_names']=[7=>'김가람',8=>'이나래',9=>'박다솜',10=>'최라온',11=>'정마루'];
$sample=array_values(array_filter(Service::catalog()['samples'],fn($s)=>$s['language']==='python'))[0];
$rubric=[['metric'=>'effectiveCpm','label'=>'속도','levels'=>[['min'=>0,'points'=>0],['min'=>100,'points'=>5]]],['metric'=>'inputAccuracy','label'=>'정확도','levels'=>[['min'=>0,'points'=>0],['min'=>95,'points'=>5]]]];
$config=['title'=>'타이핑 검토','language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>3,'sampleIds'=>[$sample['id']],'rubric'=>$rubric,'contexts'=>[['type'=>'group','id'=>'g1','revision'=>'r1','label'=>'1반']]];
$id=Service::create_evaluation($config)['evaluation']['id'];
$draft=Service::create_evaluation(array_replace($config,['title'=>'작업본']))['evaluation']['id'];
function run_row(int $eid,int $user,int $attempt,float $cpm,float $acc,string $status='finished',?string $issue=null):void {
    global $wpdb;
    $m=['verificationIssue'=>$issue,'attempted'=>1,'validCharacters'=>40,'mistakes'=>1,'effectiveCpm'=>$cpm,'inputAccuracy'=>$acc,'finalAccuracy'=>$acc,'qualified'=>$acc>=95,'durationSeconds'=>60];
    if(!$wpdb->insert(Repository::table('runs'),['evaluation_id'=>$eid,'user_id'=>$user,'attempt_no'=>$attempt,'version'=>Rules::VERSION,'challenge'=>'evaluation-'.$eid,'token'=>bin2hex(random_bytes(24)),'status'=>$status,'state_json'=>'{}','metrics_json'=>wp_json_encode($m),
        'deadline_at'=>gmdate('Y-m-d H:i:s',time()+600),'effective_cpm'=>$cpm,'input_accuracy'=>$acc,'qualified'=>$acc>=95?1:0,'started_at'=>gmdate('Y-m-d H:i:s'),'completed_at'=>$status==='finished'?'2026-11-30 01:00:00':null]))throw new RuntimeException('fixture');
}
run_row($id,7,1,120,97);run_row($id,8,1,90,90,'running');run_row($id,10,1,80,96);run_row($id,11,1,150,99,'finished','late-input');
Service::set_status($id,'open');

// Validation and permission
foreach([['action'=>'grade','userIds'=>[7]],['action'=>'score','userIds'=>[]],['action'=>'score','userIds'=>range(1,101)],['action'=>'score','userIds'=>[7,7]],['action'=>'score','userIds'=>['7']]] as $bad)
    ck(is_wp_error(Review::bulk($id,$bad)),'malformed bulk request refused');
ck(Review::bulk($draft,['action'=>'score','userIds'=>[7]])->data['status']===409,'draft evaluation cannot be approved');
teacher(2);ck(Review::bulk($id,['action'=>'score','userIds'=>[7]])->data['status']===403&&Review::save($id,7,['feedback'=>'x','revision'=>0])->data['status']===403,'other teacher refused');
teacher(7,false);ck(Review::bulk($id,['action'=>'publish','userIds'=>[7]])->data['status']===403,'student refused');
teacher();

// Dry run previews without writing; feedback/publish need score approval first
$dry=Review::bulk($id,['action'=>'score','userIds'=>[7,8,9,11,999],'dryRun'=>true]);
ck(outcomes($dry)===[7=>'success',8=>'skipped:응시 중',9=>'skipped:완료 기록 없음',11=>'skipped:전송 확인 필요',999=>'failed:평가 대상 학생이 아님']&&$dry['dryRun']===true,'score preview per learner');
ck(!$wpdb->get_var('SELECT COUNT(*) FROM wp_edu_games_typing_reviews'),'dry run writes nothing');
ck(outcomes(Review::bulk($id,['action'=>'feedback','userIds'=>[7]]))===[7=>'skipped:점수 미승인'],'feedback approval skipped before score approval');
ck(outcomes(Review::bulk($id,['action'=>'publish','userIds'=>[7]]))===[7=>'skipped:점수 미승인'],'publish skipped before score approval');

// Score approval stores the automatic snapshot and touches nothing else
$scored=Review::bulk($id,['action'=>'score','userIds'=>[7,10]]);
ck($scored['counts']===['success'=>2,'skipped'=>0,'failed'=>0],'score approval writes');
$r=review_of($id,7);
ck($r['scoreApproved']&&!$r['feedbackApproved']&&!$r['published']&&$r['score']['effectiveCpm']==120&&$r['score']['rubricResult']['total']===10&&$r['score']['attemptNo']===1,'snapshot stored, other states untouched');
ck(outcomes(Review::bulk($id,['action'=>'score','userIds'=>[7]]))===[7=>'skipped:이미 승인됨'],'score approval idempotent');
ck(outcomes(Review::bulk($id,['action'=>'feedback','userIds'=>[7]]))===[7=>'skipped:작성한 피드백 없음'],'empty feedback cannot be approved');

// Feedback save, approval, and approval reset on edit
$saved=Review::save($id,7,['feedback'=>'<b>정확</b>하게 입력했습니다.','strengths'=>'오타 수정','nextSteps'=>'속도 올리기','overall'=>'좋아요','revision'=>$r['revision']]);
ck($saved['changed']&&$saved['review']['feedback']==='정확하게 입력했습니다.'&&$saved['review']['revision']===$r['revision']+1&&$saved['review']['scoreApproved'],'feedback saved, markup removed, score approval kept');
ck(Review::save($id,7,['feedback'=>'old','revision'=>0])->data['status']===409,'stale revision refused');
ck(Review::save($id,7,['feedback'=>str_repeat('가',2001),'revision'=>$r['revision']+1])->data['status']===400,'length limit');
ck(Review::save($id,999,['feedback'=>'x','revision'=>0])->data['status']===404,'non-target refused');
ck(outcomes(Review::bulk($id,['action'=>'feedback','userIds'=>[7,10]]))===[7=>'success',10=>'skipped:작성한 피드백 없음'],'feedback approval per learner');
$r=review_of($id,7);ck($r['feedbackApproved']&&!$r['published'],'feedback approval does not publish');
$same=Review::save($id,7,['feedback'=>'정확하게 입력했습니다.','strengths'=>'오타 수정','nextSteps'=>'속도 올리기','overall'=>'좋아요','revision'=>$r['revision']]);
ck(!$same['changed']&&$same['review']['feedbackApproved'],'unchanged save keeps approval');
$edited=Review::save($id,7,['feedback'=>'정확하게 입력했습니다.','strengths'=>'오타 수정','nextSteps'=>'속도를 올려 봅시다','overall'=>'좋아요','revision'=>$r['revision']]);
ck($edited['changed']&&!$edited['review']['feedbackApproved']&&$edited['review']['scoreApproved'],'editing feedback clears feedback approval only');
Review::bulk($id,['action'=>'feedback','userIds'=>[7]]);

// Publishing: approved feedback becomes visible; score-only publish keeps today's automatic view
$pubDry=Review::bulk($id,['action'=>'publish','userIds'=>[7,8,10],'dryRun'=>true]);
ck($pubDry['scoreOnly']===1&&outcomes($pubDry)===[7=>'success',8=>'skipped:점수 미승인',10=>'success:점수만 공개'],'publish preview counts score-only learners');
teacher(7,false);$before=Service::own_result($id);teacher();
ck($before['evaluation']['teacherReview']===null&&$before['evaluation']['result']['effectiveCpm']==120,'unpublished feedback hidden; automatic result visible as before');
Review::bulk($id,['action'=>'publish','userIds'=>[7,10]]);
$r=review_of($id,7);ck($r['published']&&$r['feedbackApproved']&&$r['scoreApproved'],'publish leaves approvals unchanged');
teacher(7,false);$mine=Service::own_result($id)['evaluation'];
ck($mine['teacherReview']['nextSteps']==='속도를 올려 봅시다'&&$mine['teacherReview']['strengths']==='오타 수정'&&$mine['result']==$before['evaluation']['result'],'learner sees four sections; automatic score unchanged');
ck(!isset($mine['teacherReview']['score'])&&!array_key_exists('revision',$mine['teacherReview']),'learner receives only published texts');
$runtimeProperty->setValue(null,$nativeRuntime);
$unavailable=Service::own_result($id)['evaluation'];
ck($unavailable['teacherReview']===null&&$unavailable['workflowResult']['unavailable']===true&&$unavailable['result']===$mine['result'],'missing gateway hides native published text while preserving automatic measurements');
$runtimeProperty->setValue(null,$reviewRuntime);$publicationGateway->managed=true;
$revoked=Service::own_result($id)['evaluation'];
ck($revoked['teacherReview']===null&&$revoked['workflowResult']['published']===false&&$revoked['result']===$mine['result'],'managed revocation never falls back to legacy text or changes automatic measurements');
$publicationGateway->managed=false;
teacher(10,false);ck(Service::own_result($id)['evaluation']['teacherReview']===null,'score-only publish shows no feedback');
teacher(8,false);ck(Service::assigned()['evaluations'][0]['teacherReview']===null,'other learner sees nothing');
teacher();
ck(outcomes(Review::bulk($id,['action'=>'publish','userIds'=>[7]]))===[7=>'skipped:이미 공개됨'],'publish idempotent');
// D-017 keeps the previously published snapshot; edits and approvals require another publish.
$r=review_of($id,7);Review::save($id,7,['feedback'=>'수정','strengths'=>'오타 수정','nextSteps'=>'속도를 올려 봅시다','overall'=>'좋아요','revision'=>$r['revision']]);
teacher(7,false);ck(Service::own_result($id)['evaluation']['teacherReview']['feedback']==='정확하게 입력했습니다.','edited draft never replaces the published snapshot');teacher();
ck(!review_of($id,7)['feedbackApproved']&&review_of($id,7)['publishState']==='changed','edit invalidates approval and marks publication changed');
Review::bulk($id,['action'=>'feedback','userIds'=>[7]]);
teacher(7,false);ck(Service::own_result($id)['evaluation']['teacherReview']['feedback']==='정확하게 입력했습니다.','approval alone does not republish');teacher();
Review::bulk($id,['action'=>'publish','userIds'=>[7]]);
teacher(7,false);ck(Service::own_result($id)['evaluation']['teacherReview']['feedback']==='수정','republish exposes the approved revision');teacher();

// D-017 note drafts, teacher-only access, score prerequisite and explicit publication.
$r=review_of($id,7);
$note=Review::save_note($id,7,['revision'=>$r['revision'],'noteBasis'=>'교사가 입력 오류 수정 과정을 관찰함.','note'=>'입력 오류를 찾아 정확하게 수정함.']);
ck($note['changed']&&!$note['review']['noteApproved']&&$note['review']['feedbackApproved']&&$note['review']['scoreApproved'],'note draft does not approve itself or change other approvals');
ck(Review::save_note($id,7,['revision'=>$note['review']['revision'],'note'=>str_repeat('가',501)])->data['status']===400,'note limit enforced on server');
teacher(2);ck(Review::save_note($id,7,['revision'=>0,'note'=>'다른 교사'])->data['status']===403,'other teacher cannot save note');
teacher(7,false);ck(Review::bulk($id,['action'=>'note','userIds'=>[7]])->data['status']===403,'student cannot approve note');teacher();
ck(Review::save_note($id,999,['revision'=>0,'note'=>'명단 밖'])->data['status']===404,'non-target note refused');
Review::save_note($id,9,['revision'=>0,'note'=>'완료 기록 없음']);
ck(outcomes(Review::bulk($id,['action'=>'note','userIds'=>[9]]))===[9=>'skipped:점수 미승인'],'note approval requires score approval');
ck(outcomes(Review::bulk($id,['action'=>'note','userIds'=>[7]]))===[7=>'success'],'approved note stored separately');
Review::bulk($id,['action'=>'publish','userIds'=>[7]]);
teacher(7,false);ck(!isset(Service::own_result($id)['evaluation']['teacherReview']['note']),'approved note is hidden by default');teacher();
Review::bulk($id,['action'=>'publish','userIds'=>[7],'includeNotes'=>true]);
teacher(7,false);ck(Service::own_result($id)['evaluation']['teacherReview']['note']==='입력 오류를 찾아 정확하게 수정함.','only explicit publish includes approved note');teacher();
$r=review_of($id,7);$basisEdit=Review::save_note($id,7,['revision'=>$r['revision'],'noteBasis'=>'추가 관찰 근거','note'=>$r['note']]);
ck($basisEdit['review']['noteRecheck']&&!$basisEdit['review']['noteApproved']&&$basisEdit['review']['feedbackApproved'],'basis edit invalidates note approval only');

// A better retake after approval makes the score approval stale
run_row($id,7,2,200,99);
$r=review_of($id,7);ck(!$r['scoreApproved']&&$r['scoreStale']&&$r['score']['effectiveCpm']==120,'retake marks approval stale without changing the snapshot');
ck(outcomes(Review::bulk($id,['action'=>'feedback','userIds'=>[7],'dryRun'=>true]))===[7=>'skipped:점수 재승인 필요'],'stale score blocks feedback approval');
ck(outcomes(Review::bulk($id,['action'=>'score','userIds'=>[7]]))===[7=>'success']&&review_of($id,7)['score']['effectiveCpm']==200&&review_of($id,7)['feedbackApproved'],'re-approval refreshes the snapshot only');
$single=Service::results($id,1,20,false,7);ck($single['review']['scoreApproved']&&$single['review']['feedback']==='수정','student detail carries review');

// REST wiring
$routes=[];function register_rest_route($ns,$path,$args){$GLOBALS['routes'][$path]=$args;}
Typing_Controller::register_routes();
ck(isset($GLOBALS['routes']['/typing/evaluations/(?P<id>\d+)/reviews/bulk'],$GLOBALS['routes']['/typing/evaluations/(?P<id>\d+)/reviews/(?P<student>\d+)'])
    &&$GLOBALS['routes']['/typing/evaluations/(?P<id>\d+)/reviews/bulk']['permission_callback']===[EduGames\Support\Capabilities::class,'can_manage'],'teacher-only review routes');
echo "$checks typing D-016 review checks passed\n";
