<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/lib/SqliteWpdb.php';
require_once __DIR__.'/lib/AssessmentActors.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjPhysicalComputing\Assessment\{Module,Rest,Service};
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Addon\RestController;

$gateway=new class implements Api\AddonLearningContextGatewayV1,Api\AddonAssignmentRosterGatewayV1 {
    public bool $allowed=true;
    public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q): Api\AddonContextPageV1 {
        if(!$this->allowed || !in_array('group',$q->types(),true))return new Api\AddonContextPageV1(true,[],'',null);
        $second=$q->cursor()!=='';
        return new Api\AddonContextPageV1(true,[new Api\AddonContextSummaryV1('group',$second?'group:6':'group:5',$second?'센서 실습반':'회로 실습반','active','r1',['enabled'=>true])],$second?'':'next-group',null);
    }
    public function listLearningContexts(Api\AddonLearningContextQueryV1 $q): Api\AddonContextPageV1 {
        return new Api\AddonContextPageV1(true,[],'',null);
    }
    public function authorize(Api\AddonContextAccessRequestV1 $q): Api\AddonContextAccessDecisionV1 {
        $yes=$this->allowed&&in_array($q->contextId(),['group:5','group:6'],true);
        return new Api\AddonContextAccessDecisionV1($yes,$yes?'':'addon_context_denied',$yes?new Api\AddonContextSnapshotV1('group',$q->contextId(),$q->contextId()==='group:5'?'회로 실습반':'센서 실습반','active','r1','owner',['enabled'=>true]):null,str_repeat('a',32));
    }
    public function snapshot(Api\AddonContextSnapshotRequestV1 $q): Api\AddonContextSnapshotResultV1 {throw new LogicException('unused');}
    public function listAssignmentLearners(Api\AddonAssignmentRosterQueryV1 $q): Api\AddonAssignmentLearnerPageV1 {
        $offset=$q->cursor()===''?0:8;$members=array_slice(range(20,29),$offset,min(8,$q->limit()));
        return new Api\AddonAssignmentLearnerPageV1(true,array_map(fn($n)=>new Api\AddonAssignmentLearnerV1($n,'m1','실습생 '.$n,'번호 '.$n),$members),
            $offset+count($members)<10?'next-8':'','roster-r1',null);
    }
};
Plugin::connect(new class($gateway) implements Api\AddonAssessmentWorkflowRuntimeContextV1 {
    use \PcCompatiblePublicationRuntime;
    public function __construct(private Api\AddonContextGatewayV1 $gateway){}
    public function snapshot(): Api\AddonRuntimeSnapshotV1 {return new Api\AddonRuntimeSnapshotV1('oj-physical-computing',OJ_PHYSICAL_COMPUTING_VERSION,'>=2.17','2.17.1','^1.16','1.16.0','accepted','','catalog',[],str_repeat('a',32));}
    public function aiTasks(): Api\AddonAiTaskGatewayV1 {throw new LogicException('unused');}
    public function contexts(): Api\AddonContextGatewayV1 {return $this->gateway;}
});
$wpdb=new SqliteWpdb();$store=Module::store();$runner=new PcRunner();$actor=new PcActor(20);
$teacher=new Service($store,new PcActor(10,true),Plugin::repository(),$runner);
$student=new Service($store,$actor,Plugin::repository(),$runner);
$sheet=['exercise'=>fixtureExercise(),'rubric'=>[['id'=>'execution','label'=>'동작 검사','maxScore'=>60,'type'=>'execution'],['id'=>'reason','label'=>'설명','maxScore'=>40,'type'=>'teacher']]];
$original=$teacher->save(['sheet'=>$sheet]);$teacher->validate($original['id'],['revision'=>1]);
$deploy=fn()=>$teacher->distribute($original['id'],['revision'=>2,'groupId'=>5,'confirmed'=>true])['id'];
$id=$deploy();$other=$deploy();
$answer=['project'=>fixtureProject(),'explanation'=>'이전 제출 문장','submissionKey'=>'report-answer-001'];
$student->submit($id,$answer);
$latest=$student->submit($id,array_replace($answer,['explanation'=>'최신 센서 설명','submissionKey'=>'report-answer-002']));
$teacher->review($latest['id'],['revision'=>1,'scores'=>['reason'=>31],'feedback'=>'비공개 확정 피드백']);
$actor->id=28;$pending=$student->submit($id,array_replace($answer,['explanation'=>'둘째 페이지 설명']));
$student->submit($other,array_replace($answer,['explanation'=>'다른 배포 근거']));
// Seed the second synthetic group before exposing these historical records through the real callbacks.
$wpdb->pdo->exec('UPDATE '.$wpdb->prefix.'oj_physical_computing_pc_records SET group_id=6 WHERE id='.(int)$other.' OR parent_id='.(int)$other);
Rest::register();RestController::registerRoutes();
function dispatch(string $path,string $method='GET',?array $body=null,int $actor=10,string $nonce='valid-rest'):array {
    $GLOBALS['testUserId']=$actor;$GLOBALS['testCapabilities']=[Api\AddonCapabilityKeyV1::wordpress($actor===20?'oj_physical_computing_learn':'oj_physical_computing_teach')=>true];
    parse_str(parse_url($path,PHP_URL_QUERY)??'',$query);
    foreach($GLOBALS['testRoutes'] as [$namespace,$pattern,$route]){
        if($route['methods']!==$method||!preg_match('~^'.$pattern.'$~','/'.ltrim(parse_url($path,PHP_URL_PATH),'/'),$m))continue;
        $r=new WP_REST_Request($m+$query,['X-WP-Nonce'=>$nonce],json_encode($body??[],JSON_THROW_ON_ERROR));
        $out=$route['permission_callback']($r);if($out===true)$out=$route['callback']($r);
        return $out instanceof WP_Error?[$out->data['status'],['message'=>$out->message]]:[200,$out->data];
    }
    return [404,['message'=>'Not found']];
}
if(in_array('--bridge',$argv,true)){
    $views=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/src/Ui/View/';
    require_once $views.'WorkbenchBar.php';require_once $views.'AssessmentShell.php';
    $bar=\CodingPanda\OjPlatform\Ui\View\WorkbenchBar::addon('<header class="ojp-page-header ojphysical-workbar"><div><h1>평가</h1></div></header>',
        '<nav aria-label="기능 화면"><a href="/">평가</a></nav>',\CodingPanda\OjPlatform\Ui\View\AssessmentShell::button(10));
    echo json_encode(['id'=>$id,'other'=>$other,'sheet'=>$original['id'],'submission'=>$latest['id'],'bar'=>$bar])."\n";
    while(($line=fgets(STDIN))!==false){
        $call=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        // CLI-only setup: use the same real submission service, SQLite store and
        // declared PcRunner test double as the initial records, never a fake
        // successful REST/AI/runner response in the browser transport.
        if($call[0]==='__fixture/next-submission'&&$call[1]==='POST'){$actor->id=20;$out=[200,$student->submit($id,$call[2])];}
        else{$out=dispatch(...$call);}
        echo json_encode($out,JSON_THROW_ON_ERROR)."\n";
    }
    exit;
}
$path="teacher/assessments/deployments/$id/report";$otherPath="teacher/assessments/deployments/$other/report";
$receipts="teacher/assessments/deployments/$id/receipts";
$sourcePath=$receipts.'/'.$latest['id'];
[$code,$projectList]=dispatch('teacher/assessments');
verify($code===200&&$projectList['items'][0]['receiptSummary']===['count'=>4,'deployment'=>null],'One sheet, two scoped deployments, four receipt records including resubmissions');
[$code,$deploymentList]=dispatch('teacher/assessments/deployments?sheet_id='.$original['id']);
verify($code===200 && array_column(array_column($deploymentList['items'],'receiptSummary'),'count')===[1,3],'Filtered teacher list reports independent deployment counts');
verify(array_column($deploymentList['items'],'targetTitle')===['센서 실습반','회로 실습반'],'Includes a managed group from the next teaching-context page');
$gateway->allowed=false;
verify(!isset(dispatch('teacher/assessments')[1]['items'][0]['receiptSummary']) && dispatch('teacher/assessments/deployments')[1]['items']===[] && dispatch($sourcePath)[0]===403,'Losing target authority removes rows, counts and original access');
$gateway->allowed=true;
$wpdb->pdo->beginTransaction();
try {
    // A later invalid row must neither count nor conceal the last valid receipt for the same pupil.
    $store->insert('submission',['owner_id'=>20,'teacher_id'=>11,'group_id'=>5,'parent_id'=>$id],[]);
    $store->insert('submission',['owner_id'=>20,'teacher_id'=>10,'group_id'=>6,'parent_id'=>$id],[]);
    $store->insert('submission',['owner_id'=>20,'teacher_id'=>10,'group_id'=>5,'class_id'=>8,'parent_id'=>$id],[]);
    verify(dispatch('teacher/assessments')[1]['items'][0]['receiptSummary']['count']===4,'Foreign teacher/group/class rows excluded from aggregate');
    verify(dispatch($receipts.'/roster')[1]['items'][0]['latest']['id']==$latest['id'],'Scope applies before picking latest receipt');
    for($i=0;$i<40;$i++){
        $new=$store->insert('sheet',['teacher_id'=>10,'owner_id'=>10],[]);
        $store->insert('deployment',['teacher_id'=>10,'owner_id'=>10,'parent_id'=>$new['id'],'group_id'=>5],[]);
    }
    foreach([1,40] as $size){
        $wpdb->queries=[];[$code,$countPage]=dispatch('teacher/assessments?limit='.$size);
        $selects=array_values(array_filter($wpdb->queries,static fn($sql)=>str_starts_with($sql,'SELECT')));
        verify($code===200 && count($countPage['items'])===$size && count($selects)===2 && !str_contains(implode(' ',$selects),'data_json'),'One metadata page and one aggregate; no per-sheet detail reads');
        foreach($countPage['items'] as $r)verify($r['receiptSummary']['count']===0 && $r['receiptSummary']['deployment']>0 && !array_key_exists('score',$r),'Zero receipts links to exact empty deployment');
        echo "[receipt-counts] $size sheets: ".count($selects)." SELECTs\n";
    }
} finally { $wpdb->pdo->rollBack(); }
[$code,$context]=dispatch($receipts.'/context');
verify($code===200 && count($context)===10 && $context['receiptCount']===3 && !array_diff(array_keys($context),['id','board','parent_id','group_id','class_id','title','state','revision','created_at','receiptCount']),'Status header exposes only context, start and scoped real receipt count');
$archive='teacher/assessments/'.$original['id'].'/archive';$ar=['revision'=>2,'archived'=>true];
verify(dispatch($archive,'POST',$ar,20)[0]===403 && dispatch($archive,'POST',$ar,11)[0]===403,'Only owner can archive');
verify(dispatch($archive,'POST',$ar)[1]['state']==='archived' && dispatch($archive,'POST',$ar)[0]===409,'Archive uses server revision');
verify(!dispatch('teacher/assessments')[1]['items'] && dispatch('teacher/assessments?view=archive')[1]['items'][0]['id']===$original['id'],'Real archive and working lists are disjoint');
verify(dispatch('teacher/assessments/'.$original['id'].'/validate','POST',['revision'=>3])[0]===409 && dispatch($receipts.'/context')[1]['receiptCount']===3,'Archive leaves independent deployed work active');
verify(dispatch($archive,'POST',['revision'=>3,'archived'=>false])[1]['state']==='validated','Restore original validated sheet');
[$code,$list]=dispatch($receipts);
verify($code===200 && count($list['items'])===3 && array_reduce($list['items'],static fn($ok,$r)=>$ok && array_keys($r)===['id','owner_id','created_at'],true),'Status list has identity and time only');
[$code,$roster]=dispatch($receipts.'/roster');
verify($code===200 && array_keys($roster['items'][0])===['displayName','latest'] && array_keys($roster['items'][0]['latest'])===['id','created_at'],'Status roster contains no grading or publication state');
[$code,$raw]=dispatch($sourcePath);
verify($code===200 && array_keys($raw['data'])===['project','explanation','objective'] && $raw['data']['explanation']==='최신 센서 설명'
    && $raw['data']['objective']===['scenarios'=>[['name'=>'공개 예제','passed'=>true]]] && !str_contains(serialize($raw),'비공개 확정 피드백'),'Real receipt callback returns original evidence, not an unpublished grade');
verify(dispatch($sourcePath,'GET',null,20)[0]===403 && dispatch("teacher/assessments/deployments/$other/receipts/".$latest['id'])[0]===404,'Receipt callback rejects learner and foreign deployment');
$input=['revision'=>0,'fields'=>['evidence'=>'편집한 근거','observations'=>'교사 관찰 전용','nextLesson'=>'보완할 점']];
verify(dispatch($path)[1]['revision']===0,'No implicit report creation');
[$code,$first]=dispatch("$path/evidence");verify($code===200&&count($first['items'])===8&&$first['nextCursor']==='next-8','Bounded first roster page');
$work=$first['items'][0]['submission'];verify($work['explanation']==='최신 센서 설명'&&$work['id']===$latest['id']&&$work['scores']['reason']===31,'Latest submission and confirmed criterion');
verify($first['items'][1]['submission']===null&&$work['checks']===[['name'=>'공개 예제','passed'=>true]],'Missing submission stays absent and private checks excluded');
[$code,$second]=dispatch("$path/evidence?cursor=next-8&contextRevision=r1&rosterRevision=roster-r1");
verify($code===200&&$second['items'][0]['submission']['scores']===null&&$second['nextCursor']===null,'Pending does not become a score');
foreach(['비밀 입력','901','assertions','referenceProject','비공개 확정 피드백','이전 제출 문장','다른 배포 근거'] as $secret)verify(!str_contains(json_encode([$first,$second],JSON_UNESCAPED_UNICODE),$secret),'Draft excludes '.$secret);
verify(dispatch("$path/evidence?cursor=next-8&contextRevision=wrong&rosterRevision=roster-r1")[0]===409,'Roster scope revision is enforced');
foreach([[$path,'GET',null],[$path,'POST',$input],["$path/evidence",'GET',null]] as [$p,$m,$b]){
    verify(dispatch($p,$m,$b,20)[0]===403&&dispatch($p,$m,$b,11)[0]===403&&dispatch($p,$m,$b,10,'expired')[0]===403,'Role, ownership and nonce checked');
    $gateway->allowed=false;verify(dispatch($p,$m,$b)[0]===403,'Revoked group management denied');$gateway->allowed=true;
}
verify(dispatch($path,'POST',$input)[1]['revision']===1&&dispatch($path,'POST',$input)[0]===409,'First-write race cannot overwrite a report');
verify(dispatch($path)[1]['fields']===$input['fields']&&dispatch($otherPath)[1]['revision']===0,'Server readback separated by deployment');
$input['revision']=1;verify(dispatch($path,'POST',$input)[1]['revision']===2&&dispatch($path,'POST',$input)[0]===409,'Existing report compare-and-swap');
$actor->id=20;verify(!str_contains(json_encode($student->deployment($id),JSON_UNESCAPED_UNICODE),'교사 관찰')&&!isset($student->submission($latest['id'],false)['data']['review']),'Saving never publishes a report or score');
$records="teacher/assessments/deployments/$id/records";$settings="$records/settings";$pupil="$records/".$latest['id'];$included="$records/included";
$post=static fn($p,$body)=>dispatch($p,'POST',$body);
$action=static fn($v,$op,$more=[])=>['action'=>$op,'revision'=>$v['revision'],'sourceHash'=>$v['sourceHash']]+$more;
$open=dispatch($pupil)[1];verify($open['reason']==='활동 마감 전'&&$open['suggestion']===''&&$post($pupil,$action($open,'save',['text'=>'premature']))[0]===409,'Open deployment cannot prepare or save a note');
$conf=['onClose'=>true,'writeDraft'=>true,'sources'=>['explanation'],'revision'=>1];
verify($post($settings,$conf)[0]===200&&$post($settings,$conf)[0]===409,'Settings use server CAS');
verify(dispatch("teacher/assessments/deployments/$other/records/settings")[1]['settings']['sources']===['code','checks','explanation'],'Settings do not cross deployments');
$teacher->close($id,['revision'=>2]);
$v=dispatch($pupil)[1];verify($v['closed']&&$v['autoPrepare']&&$v['proof']===['explanation'=>'최신 센서 설명']&&str_contains($v['suggestion'],'31/40점'),'Closed confirmed pupil gets only selected original and confirmed criteria');
verify(!str_contains(json_encode($v,JSON_UNESCAPED_UNICODE),'basic.forever')&&!str_contains(json_encode($v,JSON_UNESCAPED_UNICODE),'비밀 입력'),'Unselected code and private checks absent from record DTO');
verify(dispatch("$records/".$pending['id'])[1]['reason']==='교사 평가 미확정'&&dispatch("$records/99999")[0]===404,'Pending and missing do not invent an achievement');
verify(dispatch("teacher/assessments/deployments/$other/records/".$latest['id'])[0]===403,'Matching teacher cannot mix deployments');
foreach([[$settings,'GET',null],[$settings,'POST',$conf],[$pupil,'GET',null],[$pupil,'POST',$action($v,'save',['text'=>'비공개 세특'])],[$included,'GET',null]] as [$p,$m,$b]){
    verify(dispatch($p,$m,$b,20)[0]===403&&dispatch($p,$m,$b,11)[0]===403&&dispatch($p,$m,$b,10,'expired')[0]===403,'Private record checks learner, other owner, nonce');
    $gateway->allowed=false;verify(dispatch($p,$m,$b)[0]===403,'Revoked scope denies records and export');$gateway->allowed=true;
}
$save=$action($v,'save',['text'=>'교사가 수정한 개인 문장','observation'=>'']);
[$code,$v]=$post($pupil,$save);verify($code===200&&$v['state']==='draft'&&$post($pupil,$save)[0]===409,'Note saved privately; concurrent first save rejected');
verify($post($pupil,$action($v,'include'))[0]===409,'Draft cannot be included');
$before=$store->get($latest['id'],'submission');
foreach([20,11] as $who)verify(dispatch($pupil,'POST',$action($v,'approve'),$who)[0]===403,'Note approval (single or bulk) denies learner and other teacher');
verify(dispatch($pupil,'POST',$action($v,'approve'),10,'expired')[0]===403,'Note approval checks nonce');
$gateway->allowed=false;verify(dispatch($pupil,'POST',$action($v,'approve'))[0]===403,'Note approval needs group scope');$gateway->allowed=true;
[, $v]=$post($pupil,$action($v,'approve'));verify($v['state']==='approved'&&$v['approvedAt']&&dispatch($included)[1]['items']===[],'Approval with optional memo blank is not inclusion');
$after=$store->get($latest['id'],'submission');verify($after['state']===$before['state']&&$after['revision']===$before['revision']&&$after['data']['review']===$before['data']['review'],'Note approval leaves score, feedback approval and publication unchanged');
verify($post($pupil,$action($v,'approve'))[0]===409,'An approved note is not approved again');
[, $v]=$post($pupil,$action($v,'include'));verify(dispatch($included)[1]['items']===[['studentId'=>20,'name'=>'실습생 20','text'=>'교사가 수정한 개인 문장']],'Only separately selected approved saved text is exported');
[, $v]=$post($pupil,$action($v,'exclude'));verify(dispatch($included)[1]['items']===[]&&$v['state']==='approved','Removing inclusion preserves approval');
[, $v]=$post($pupil,$action($v,'include'));
$published=$teacher->release($latest['id'],['revision'=>2,'confirmed'=>true]);
verify(dispatch($pupil)[1]['state']==='included'&&count(dispatch($included)[1]['items'])===1,'Publication alone does not stale underlying proof');
$GLOBALS['testUsers']['student@example.test']=(object)['ID'=>20];$export='';
for($n=1;$n<10;$n++){$res=\OjPhysicalComputing\Assessment\Privacy::export('student@example.test',$n);$export.=json_encode($res,JSON_UNESCAPED_UNICODE);if($res['done'])break;}
verify(!str_contains($export,'교사가 수정한 개인 문장')&&!str_contains($export,'pupilnote')&&!str_contains(json_encode($student->submission($latest['id'],false),JSON_UNESCAPED_UNICODE),'교사가 수정한 개인 문장'),'Personal export and released student feedback exclude teacher note');
$teacher->review($latest['id'],['revision'=>$published['revision'],'scores'=>['reason'=>21],'feedback'=>'새 확정본']);
$stale=dispatch($pupil)[1];verify($stale['state']==='stale'&&$stale['text']===$v['text']&&dispatch($included)[1]['items']===[],'Regrade excludes stale text without losing teacher edits');
verify($post($pupil,$action($v,'save',['text'=>'old window']))[0]===409&&$post($pupil,$action($stale,'approve'))[0]===409,'Stale evidence cannot be silently reapproved');
[, $v]=$post($pupil,$action($stale,'save',['text'=>'다시 대조한 문장','observation'=>'수업 중 관찰']));
[, $v]=$post($pupil,$action($v,'approve'));[, $v]=$post($pupil,$action($v,'include'));
// An actual source change must be noticed even when no grading event is dispatched.
$raw=$store->get($latest['id'],'submission');$d=$raw['data'];$d['explanation']='정정한 학생 원문';$store->update($raw,$raw['state'],$d,$raw['score']);
verify(dispatch($included)[1]['items']===[]&&dispatch($pupil)[1]['state']==='stale','Changed student original is excluded on next teacher report read');
$cfg=dispatch($settings)[1];$post($settings,['revision'=>$cfg['revision'],'onClose'=>false,'writeDraft'=>false,'sources'=>[]]);
$v=dispatch($pupil)[1];verify(!$v['autoPrepare']&&$v['suggestion']===''&&$v['reason']==='선택한 근거 없음'&&$v['text']==='다시 대조한 문장','No evidence means no new note; changing settings preserves saved wording');
$cfg=dispatch($settings)[1];$post($settings,['revision'=>$cfg['revision'],'onClose'=>false,'writeDraft'=>false,'sources'=>['code','checks']]);
$v=dispatch($pupil)[1];verify(!$v['autoPrepare']&&$v['suggestion']===''&&isset($v['proof']['code'])&&$v['proof']['checks']==='공개 예제: 통과'&&!isset($v['proof']['explanation']),'Manual writing mode keeps only chosen safe originals');
verify(dispatch($path)[1]['fields']===$input['fields'],'Personal records never rewrite group report fields');
$wpdb->query("UPDATE wp_oj_physical_computing_pc_records SET created_at='2000-01-01 00:00:00' WHERE kind IN ('submission','pupilnote') AND owner_id=20");
verify(\OjPhysicalComputing\Assessment\Privacy::purge(1)===false&&$store->list('pupilnote',['parent_id'=>$id],0,1)['items']===[],'Retention also removes notes at the source retention date');
echo '[deployment-report] '.$testChecks." checks passed (real REST callbacks, in-memory SQLite).\n";
