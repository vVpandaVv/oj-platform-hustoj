<?php
declare(strict_types=1);

use OjCodeLab\Projects\Project_Repository as Projects;
use OjCodeLab\Projects\Sample_Projects;
use OjCodeLab\Projects\Submission_Repository as Submissions;
use OjCodeLab\Rest\Controllers\Project_Teacher_Controller as Teacher;
use OjCodeLabProjectsTest\FakeGateway;

if (PHP_SAPI !== 'cli') { exit(1); }
ob_start();
require __DIR__.'/projects.php';
ob_end_clean();
$wpdb = $GLOBALS['wpdb'] = new SqliteDB();
Sample_Projects::restore_missing();
$g = new FakeGateway();
$g->teachers = ['group|group:7'=>[1], 'group|8'=>[2]];
$g->learners = ['group|group:7'=>[10,11,12], 'group|8'=>[13]];
use_gateway($g);
as_user(1);
$template = Projects::find_sample('quiz-app-v1');
$assign = static fn(string $group) => data(Teacher::assign(req(['id'=>$template['id'],'contextType'=>'group','contextId'=>$group,'templateRevision'=>$template['revision']])));
$project = $assign('group:7');
$id = $project['id'];
$internal = Projects::find($id)['internalId'];
$stamp = '2026-11-29 11:00:00';
foreach ([[10,1,'FIRST_NOTEBOOK'],[10,2,'LATEST_NOTEBOOK'],[11,1,'SECOND_STUDENT'],[99,1,'FORMER_MEMBER']] as [$uid,$attempt,$text]) {
    $sid = Submissions::insert($internal,$uid,$attempt,[['id'=>'cell','type'=>'code','code'=>$text,'outputs'=>[]]],hash('sha256',$text),[],[],$stamp);
    if ($uid===10 && $attempt===1) $wpdb->update('wp_oj_code_lab_project_submissions',['score'=>83,'feedback'=>'PRIVATE_COMMENT','graded_at'=>$stamp],['id'=>$sid]);
}
$index = static fn() => data(Teacher::index(req(['view'=>'assignments'])));
$g->workspaceRosterCalls = $wpdb->reads = 0;
$list = $index();
$reads = $wpdb->reads;
check($g->workspaceRosterCalls===3,'Three roster pages for one group');
$counts = $list['items'][0]['counts'];
check($counts['attempts']===3 && $counts['submitted']===2 && empty($counts['graded']), 'Count distinct current students by latest attempt and all three actual receipts');
for($i=0;$i<12;$i++) $assign('group:7');
$g->workspaceRosterCalls = $wpdb->reads = 0;
$more = $index();
check(count($more['items'])===13 && $wpdb->reads===$reads && $g->workspaceRosterCalls===3,'Twelve more assignments add no SQL or roster reads');
$g->workspaceFault='roster_unavailable';
check(status(Teacher::index(req(['view'=>'assignments'])))===409,'Failed roster page is not treated as zero');
$g->workspaceFault='';
$q=['id'=>$id,'view'=>'submissions'];
$header=data(Teacher::show(req($q)));
$roster=data(Teacher::roster(req($q)));
$sources=[];
foreach([10,11] as $uid) $sources[$uid]=data(Teacher::learner(req($q+['user_id'=>$uid])));
check(count($sources[10]['submissions'])===2 && $sources[10]['submissions'][0]['snapshot'][0]['code']==='LATEST_NOTEBOOK','Originals preserve both real attempts, latest first');
check(!str_contains(json_encode([$sources,$header]),'PRIVATE_COMMENT') && !isset($sources[10]['work']),'No private feedback or unsubmitted work in the teacher source projection');
foreach($sources[10]['submissions'] as $source) check(array_keys($source)===['id','attemptNo','submittedAt','snapshot','checklist','reflection'],'Original fields only');
check(status(Teacher::learner(req($q+['user_id'=>99])))===403,'Former student original denied');
$overview=data(Teacher::show(req(['id'=>$id,'view'=>'overview'])));
check($overview['brief']['steps']===array_column($template['brief']['steps'],'title') && !array_intersect(['starter','solution','rubric'],array_keys($overview)) && !array_key_exists('verification',$overview['settings']),'Frozen task-specific overview only');
as_user(2);
$other=$assign('8');
$family=static fn(string $uuid)=>Teacher::show(req(['id'=>$uuid,'view'=>'deployments']));
check(array_column(data($family($template['id']))['items'],'id')===[$other['id']] && status($family($id))===403,'Hidden sibling groups and unauthorized anchors are not disclosed');
check(!in_array($id,array_column($index()['items'],'id'),true) && status(Teacher::show(req(['id'=>$id,'view'=>'overview'])))===403 && status(Teacher::learner(req($q+['user_id'=>10])))===403,'Other teacher cannot list, open overview or read receipt');
as_user(10);
check(status(Teacher::can_manage())===403,'Student cannot enter teacher API');
as_user(1);
check(status(Teacher::roster(req(['id'=>$other['id'],'view'=>'submissions'])))===403,'Cross-group receipt roster denied');
$g->teachers['group|8'][]=1;
$otherInternal=Projects::find($other['id'])['internalId'];
foreach([[$internal,13],[$otherInternal,10],[$otherInternal,13]] as [$pid,$uid]){
    Submissions::insert($pid,$uid,1,[],hash('sha256',"$pid:$uid"),[],[],$stamp);
}
$both=array_column($index()['items'],'counts','id');
check($both[$id]['attempts']===3 && $both[$other['id']]['attempts']===1,'Two authorized contexts keep their separate project/member pairs in one aggregate');
$g->workspaceFault='roster_unavailable';
check(status($family($id))===409,'An unavailable deployment roster is not reported as zero');
$g->workspaceFault='';
$copy=data(Teacher::create(req(['sourceId'=>$template['id']])));
$different=data(Teacher::assign(req(['id'=>$copy['id'],'contextType'=>'group','contextId'=>'8','templateRevision'=>$copy['revision']])));
$wpdb->update('wp_oj_code_lab_projects',['title'=>$project['title']],['uuid'=>$different['id']]);
data(Teacher::status(req(['id'=>$other['id'],'archived'=>true])));
$deployments=data($family($template['id']));
check(count($deployments['items'])===14 && $deployments===data($family($id)) && !in_array($different['id'],array_column($deployments['items'],'id'),true),'Template and assignment anchors show exactly their actual family, not another same-title deployment');
$grouped=array_column($deployments['items'],null,'id');
check($grouped[$other['id']]['status']==='archived' && $grouped[$other['id']]['counts']['attempts']===1 && $grouped[$id]['counts']['attempts']===3,'Archived group and multiple-attempt receipts stay scoped');
check(array_keys($grouped[$id])===['id','title','status','context','dueAt','publishedAt','revision','counts','legacyClassTarget'] && $grouped[$id]['legacyClassTarget']===false,'Only deployment identity, schedule, revision, counts and the explicit legacy-target flag accompany the inventory; no source identity, student record, or grading payload');
$storedDeployment=Projects::find($id);
check($grouped[$id]['dueAt']===($storedDeployment['settings']['dueAt']??null)
    && $grouped[$id]['publishedAt']===$storedDeployment['publishedAt']
    && $grouped[$id]['revision']===$storedDeployment['revision'] && $grouped[$id]['revision']>=1,
    'Deployment schedule and revision exactly match the stored assignment, without reconstructing a student or grading record');
check(array_column(data(Teacher::index(req(['view'=>'assignments','archived'=>'only'])))['items'],'id')===[$other['id']],'Archive selects only actual archived deployments');
data(Teacher::status(req(['id'=>$copy['id'],'archived'=>true])));
check(array_column(data(Teacher::index(req(['view'=>'templates','archived'=>'only'])))['items'],'id')===[$copy['id']],'Archive selects only real archived templates');
as_user(2);
check(data(Teacher::index(req(['view'=>'templates','archived'=>'only'])))['items']===[],'Archiving does not expose a private template');
as_user(1);
$wpdb->update('wp_oj_code_lab_projects',['source_id'=>null],['uuid'=>$different['id']]);
check(array_column(data($family($different['id']))['items'],'id')===[$different['id']],'Unlinked deployment stands alone');
if (($argv[1]??'')==='json') {
    $g->workspacePageSize=50;
    $templates=data(Teacher::index(req(['view'=>'templates'])));
    $templates['items']=array_values(array_filter($templates['items'],static fn($t)=>$t['id']===$template['id']));
    $templateOverview=data(Teacher::show(req(['id'=>$template['id'],'view'=>'overview'])));
    echo json_encode(compact('list','overview','header','sources','templates','templateOverview','deployments')+['roster'=>data(Teacher::roster(req($q)))], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} else {
    $g->workspaceRosterCalls=0;
    data($family($id));
    $baselinePages=$g->workspaceRosterCalls;
    for ($i=0;$i<300;$i++) $assign('group:7');
    $g->workspaceRosterCalls=0;
    $large=data($family($id))['items'];
    check(count($large)===314 && isset(array_column($large,null,'id')[$id]),'Source family remains complete beyond the global 300-project window');
    check($baselinePages>0 && $g->workspaceRosterCalls===$baselinePages,'Adding 300 same-group deployments did not add any roster paging');
    echo "PASS: 314 actual sibling deployments, archives, denied and unrelated scopes, fail-closed roster, and scoped receipts; $reads SQL reads for both 1 and 13 projects.\n";
}
