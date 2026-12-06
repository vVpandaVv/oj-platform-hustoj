<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use EduGames\Typing\{Assessment_Share,Evaluation_Config,Evaluation_Editor,Learning_Workspace,Repository,Review,Rubric,Rules,Service};

$wpdb=new Typing_Test_DB();
$function=method_exists($wpdb->db,'createFunction')?'createFunction':'sqliteCreateFunction';
$wpdb->db->$function('JSON_UNQUOTE',static fn($x)=>$x,1);
$wpdb->db->$function('JSON_CONTAINS',static fn($doc,$s)=>in_array($s,json_decode($doc,true)??[],true)?1:0,2);
$wpdb->db->$function('JSON_TYPE',static fn($s)=>str_starts_with($s,'[')?'ARRAY':'OBJECT',1);
$wpdb->db->$function('CONCAT',static fn(...$v)=>implode('',$v),-1);
$GLOBALS['typing_test_rosters']=[1=>['group:1'=>[7,8,9,10,11,12]]];
typing_test_runtime(static function($r){
    $teacher=$r->actorUserId()===1&&$r->operation()==='report';
    $ok=$r->contextId()==='group:1'&&($teacher||($r->actorUserId()===7&&$r->operation()==='participate'&&$r->learnerUserId()===7));
    return new Api\AddonContextAccessDecisionV1($ok,$ok?'':'addon_context_denied',$ok?new Api\AddonContextSnapshotV1('group','group:1','Group','active','r1',$teacher?'owner':'member'):null,'rubric-test');
});
// The native publication fixture explicitly reports unmanaged common publication.
// This preserves the existing manual Review approval/publication boundary.
$nativeRuntime=(new ReflectionProperty(EduGames\Addon\AiModelLab\Runtime_Bridge::class,'runtime'))->getValue();
$publication=new class implements Api\AddonAssessmentWorkflowGatewayV1{
    public function deploymentSnapshot(int $actor,array $context):array{throw new LogicException('Not a deployment fixture');}
    public function publishedResult(int $actor,array $context):array{if($actor!==get_current_user_id()||($context['student']??null)!==$actor)throw new DomainException('Own publication only',403);return ['context'=>$context,'publicationManaged'=>false,'publication'=>null,'published'=>false];}
    public function publishedResults(int $actor,array $contexts):array{return array_map(fn($context)=>$this->publishedResult($actor,$context),$contexts);}
};
EduGames\Addon\AiModelLab\Runtime_Bridge::reset(new class($nativeRuntime,$publication) implements Api\AddonAssessmentWorkflowRuntimeContextV1{
    public function __construct(private Api\AddonRuntimeContextV1 $native,private Api\AddonAssessmentWorkflowGatewayV1 $workflow){}
    public function contexts():Api\AddonContextGatewayV1{return $this->native->contexts();}public function snapshot():Api\AddonRuntimeSnapshotV1{return $this->native->snapshot();}
    public function aiTasks():Api\AddonAiTaskGatewayV1{return $this->native->aiTasks();}public function assessmentWorkflow():Api\AddonAssessmentWorkflowGatewayV1{return $this->workflow;}
});
$checks=0;
function ck(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);++$checks;}
function actor(int $id): void {$GLOBALS['test_user_id']=$id;$GLOBALS['caps']=[$id===1?'edu_games_manage':'edu_games_play'];}
function workspace(int $eid,string $view=''): array {
    $user=get_current_user_id();
    return Learning_Workspace::query(['scope'=>'assessments','actor_id'=>$user,'teacher'=>$user===1,'group_ids'=>[1],
        'ref'=>'typing:'.$eid.':1','limit'=>100,'offset'=>0,'view'=>$view]);
}

actor(1);
$speed=['metric'=>'effectiveCpm','label'=>'속도','levels'=>[['min'=>0,'points'=>0],['min'=>15,'points'=>2]]];
$accuracy=['metric'=>'inputAccuracy','label'=>'정확도','levels'=>[['min'=>0,'points'=>0],['min'=>95.5,'points'=>10]]];
$rubric=[$speed,$accuracy];
$body=['title'=>'Typing','language'=>'python','contexts'=>[['type'=>'group','id'=>'group:1','revision'=>'r1','label'=>'Group']],
    'minAccuracy'=>70,'durationSeconds'=>60,'maxAttempts'=>3,'sampleIds'=>[Service::catalog()['samples'][0]['id']]];
foreach([null,'','bad',[$speed,$speed],[$accuracy,$speed,$accuracy],[array_replace($speed,['metric'=>'score'])],
    [array_replace($speed,['label'=>' '])],[$speed+['user'=>7]],[array_replace($speed,['levels'=>[]])],
    [array_replace($speed,['levels'=>[['min'=>1,'points'=>2]]])],[array_replace($speed,['levels'=>[['min'=>0,'points'=>2],['min'=>0,'points'=>4]]])],
    [array_replace($speed,['levels'=>[['min'=>0,'points'=>2],['min'=>3,'points'=>1]]])],
    [array_replace($speed,['levels'=>[['min'=>-1,'points'=>1]]])],[array_replace($speed,['levels'=>[['min'=>INF,'points'=>1]]])],
    [array_replace($accuracy,['levels'=>[['min'=>101,'points'=>2]]])],[array_replace($speed,['levels'=>[['min'=>1,'points'=>1.5]]])],
    [array_replace($speed,['levels'=>[['min'=>'15','points'=>2]]])]] as $invalid)
    ck(is_wp_error(Service::create_evaluation($body+['rubric'=>$invalid])),'Reject malformed rubric before storage');
$legacy=Service::create_evaluation($body)['evaluation'];$copy=Service::create_evaluation($body+['rubric'=>$rubric])['evaluation'];
$legacyId=$legacy['id'];$id=$copy['id'];
ck($copy['rubric']===$rubric&&$legacy['settingsRevision']!==$copy['settingsRevision'],'Rubric affects preview identity');
$duplicate=Service::create_evaluation(array_replace($copy,['title'=>'Copy']))['evaluation'];
ck($duplicate['id']!==$id&&$duplicate['rubric']===$rubric,'Normal create-from-copy preserves rubric');
$edit=Evaluation_Editor::form($duplicate['id']);
$cleared=Evaluation_Editor::save($duplicate['id'],array_replace($body,['revision'=>$edit['revision'],'rubric'=>[]]))['evaluation'];
ck(!$cleared['rubric']&&$cleared['settingsRevision']===$legacy['settingsRevision']
    &&Evaluation_Editor::form($id)['evaluation']['rubric']===$rubric,'Pre-attempt clearing invalidates the old copied preview only');
$oldConfig=json_decode(Repository::evaluation($legacyId)['config_json'],true);unset($oldConfig['rubric']);
ck(Evaluation_Config::revision($oldConfig)===$legacy['settingsRevision'],'No-rubric legacy preview remains valid');
$wpdb->db->prepare('UPDATE wp_edu_games_typing_evaluations SET config_json=? WHERE id=?')->execute([wp_json_encode($oldConfig),$legacyId]);
$definition=Assessment_Share::export(1,(string)$id)['definition'];
$import=Assessment_Share::restore(1,$definition,[]);
ck(Assessment_Share::export(1,$import['ref'])['definition']===$definition,'Independent share keeps threshold order and labels');
$bad=$definition;$bad['config']['rubric'][0]['levels'][0]['points']=-1;
try{Assessment_Share::restore(1,$bad,[]);throw new RuntimeException('Invalid import accepted');}catch(DomainException){ck(true,'Reject invalid import');}
$legacyDefinition=Assessment_Share::export(1,(string)$legacyId)['definition'];
ck(!isset($legacyDefinition['config']['rubric'])&&Assessment_Share::restore(1,$legacyDefinition,[])['ref']!=='','Legacy archive without rubric');
foreach([$legacyId,$id] as $eid)Service::set_status($eid,'open');

// Use native server verification to produce both metric snapshots, not supplied rubric totals.
$trial=static function(int $eid,int $uid,int $n,string $typed,bool $finish=true,bool $late=false)use($wpdb){
    $s=Rules::create([['content'=>str_repeat('a',30)]],60,70,1000);
    $events=$typed===''?[]:[['start'=>0,'delete'=>0,'at'=>1000,'kind'=>'type','text'=>$typed]];
    $s=Rules::apply($s,$events,$late?1012:1001);
    if($finish)$s=Rules::apply($s,[],1061,true);
    $m=Rules::metrics($s,1061);
    ck($wpdb->insert(Repository::table('runs'),['evaluation_id'=>$eid,'user_id'=>$uid,'attempt_no'=>$n,'version'=>Rules::VERSION,
        'status'=>$s['status'],'metrics_json'=>wp_json_encode($m),'effective_cpm'=>$m['effectiveCpm'],'input_accuracy'=>$m['inputAccuracy'],
        'qualified'=>(int)$m['qualified'],'deadline_at'=>'2099-01-01 00:00:00'])!==false,'Store synthetic verified trial');
};
foreach([$id,$legacyId] as $eid){
    $trial($eid,7,1,str_repeat('a',18).'xx');
    $trial($eid,7,2,str_repeat('a',10));
    $trial($eid,7,3,str_repeat('a',25),true,true);
}
$trial($id,8,1,'xxxx');$trial($id,9,1,'aaaa',false);$trial($id,10,1,'aaa',true,true);$trial($id,12,1,'');
$flat=[['metric'=>'inputAccuracy','label'=>'Same score','levels'=>[['min'=>0,'points'=>2]]]];
$tied=$wpdb->get_results("SELECT * FROM wp_edu_games_typing_runs WHERE evaluation_id=$id AND user_id=7 ORDER BY attempt_no",ARRAY_A);
ck(Rubric::best_finished($tied,$flat)['attempt_no']===1,'Equal rubric totals use faster native result');
$a=$tied[0];$b=array_replace($a,['id'=>$a['id']+1]);
foreach([['qualified',0,1],['effective_cpm',11,12],['input_accuracy',88,89]] as [$field,$lower,$higher])
    ck(Rubric::best_finished([array_replace($a,[$field=>$lower]),array_replace($b,[$field=>$higher])],$flat)['id']===$b['id'],'Tied totals break on '.$field);
ck(Rubric::best_finished([$b,$a],$flat)['id']===$a['id'],'Fully tied totals choose earliest ID');
$form=Evaluation_Editor::form($id);
foreach([[],[$accuracy],array_reverse($rubric)] as $change){
    $error=Evaluation_Editor::save($id,array_replace($body,['revision'=>$form['revision'],'rubric'=>$change]));
    ck(is_wp_error($error)&&$error->data['status']===409,'Freeze clear, modification and ordering after attempts');
}
ck(Evaluation_Editor::save($id,$body+['revision'=>$form['revision']])['evaluation']['rubric']===$rubric,'Older edit client omitting rubric preserves it');
$error=Evaluation_Editor::save($legacyId,$body+['revision'=>Evaluation_Editor::form($legacyId)['revision'],'rubric'=>$rubric]);
ck(is_wp_error($error)&&$error->data['status']===409,'Cannot grade a previously metrics-only evaluation retroactively');
$expected=['total'=>10,'maximum'=>12,'criteria'=>[['label'=>'속도','score'=>0,'max_score'=>2],['label'=>'정확도','score'=>10,'max_score'=>10]]];
$rows=array_column(Service::results($id)['rows'],null,'userId');
ck($rows[7]['rubricResult']===$expected&&$rows[7]['attemptNo']===2&&$rows[7]['effectiveCpm']==10,'Teacher selects slower, higher rubric total');
ck($rows[8]['rubricResult']['total']===0,'A real zero is not missing');
foreach([9,10,11,12] as $uid)ck(array_key_exists('rubricResult',$rows[$uid])&&$rows[$uid]['rubricResult']===null,'No grade for running, review, absent or empty attempt');
ck(Service::results($id,1,20,false,7)['rubricResult']===$expected,'Teacher detail agrees');
ck(Service::results($legacyId)['rows'][0]['attemptNo']===1&&Service::results($legacyId)['rows'][0]['rubricResult']===null,'Legacy winner still fastest qualified');
$unapproved=workspace($id);ck($unapproved[0]['state']==='submitted'&&!isset($unapproved[0]['score']),'Completed native rubric results require explicit teacher approval');
ck(Review::bulk($id,['action'=>'score','userIds'=>[7,8]])['counts']['success']===2,'Actual native teacher score approval stores both nonzero and zero results');
ck(Review::bulk($id,['action'=>'publish','userIds'=>[7,8]])['counts']['success']===2,'Actual native teacher publication follows score approval');
$grade=workspace($id);
ck(array_column($grade,'student_id')===[7,8,9,10,11,12]&&$grade[0]['state']==='published'&&$grade[0]['score']===10&&$grade[0]['max_score']===12
    &&$grade[0]['rubric']===$expected['criteria']&&$grade[0]['metrics'][0]['value']==10,'Teacher gradebook uses same trial after explicit native approval and publication');
ck($grade[1]['score']===0&&!isset($grade[2]['score'],$grade[3]['rubric'])&&!array_filter(array_slice($grade,2),fn($r)=>isset($r['score'])||isset($r['rubric'])),'No phantom grade');
$plain=workspace($legacyId);ck($plain[0]['metrics'][0]['value']==18&&!isset($plain[0]['score']),'Legacy group gradebook remains metrics-only');
$status=static function($view)use($id,$wpdb){
    $wpdb->queries=[];$rows=workspace($id,$view);
    ck((bool)$rows&&!array_filter($rows,fn($row)=>array_intersect(['score','max_score','rubric','metrics','rubricResult'],array_keys($row))),'Status-only response whitelist');
    ck(!preg_match('/metrics_json|effective_cpm|input_accuracy|qualified|rubric/i',end($wpdb->queries)),'Status-only SQL never reads metrics or grading policy');
};
$status('teacher_today');$status('submissions');
actor(7);$own=Service::own_result($id);
ck($own['rubricResult']===$expected&&$own['evaluation']['result']['attemptNo']===2&&$own['evaluation']['result']['rubricResult']===$expected,'Student sees same best result immediately');
$history=array_column($own['attempts'],null,'attemptNo');
ck($history[1]['rubricResult']['total']===2&&$history[2]['rubricResult']===$expected&&$history[3]['rubricResult']===null,'Attempt history and CSV receive only their own verified scores');
ck(array_column(workspace($id),'student_id')===[7]&&workspace($id)[0]['rubric']===$expected['criteria'],'Student gradebook returns only own published score');
$status('today');
ck(Service::own_result($legacyId)['evaluation']['result']['attemptNo']===1,'Legacy learner remains unchanged');
actor(99);ck(is_wp_error(Service::own_result($id))&&workspace($id)===[],'No results for non-target');
echo "PASS: $checks typing rubric, ranking, freeze, sharing, eligibility and disclosure checks.\n";
