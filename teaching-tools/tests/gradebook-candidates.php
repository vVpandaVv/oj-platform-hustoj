<?php
declare(strict_types=1);
// Reuse the actual native creation/end/participation fixture and its SQLite tables.
require __DIR__.'/participation-native.php';
use TeachingTools\Addon\Workspace_Provider;
use TeachingTools\Database\Installer;
$GLOBALS['participationActor']=1;
$table=Installer::sessions_table();
foreach ([[900,'quiz','active','group','group:1',1],[901,'quickboard','ended','group','group:1',1],
    [902,'timer','active','group','group:1',1],[903,'quiz','active','group','group:2',1],
    [904,'quiz','active','group','group:1',2],[905,'quiz','active','class','class:1',1],
    [906,'quiz','deleted','group','group:1',1]] as [$sid,$tool,$state,$type,$context,$owner]) {
    $wpdb->insert($table,['id'=>$sid,'join_code'=>'TEST'.$sid,'owner_user_id'=>$owner,'tool_type'=>$tool,'mode'=>'live',
        'context_type'=>$type,'context_id'=>$context,'status'=>$state,'state'=>'{"responses":[]}',
        'created_at'=>'2020-01-01 00:00:00','updated_at'=>'2020-01-01 00:00:00','expires_at'=>'2020-01-02 00:00:00']);
}
$q=['scope'=>'assessments','view'=>'gradebook_candidates','actor_id'=>1,'teacher'=>true,'group_ids'=>[0,1,2],'offset'=>0,'limit'=>100,'ref'=>''];
$wpdb->insert($table,['id'=>907,'join_code'=>'TEST907','owner_user_id'=>1,'tool_type'=>'quiz','mode'=>'live','context_type'=>'group','context_id'=>'group:1',
    'status'=>'active','state'=>'{"responses":[]}','expires_at'=>'2099-01-01 00:00:00']);
$before=$wpdb->pdo->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$candidates=Workspace_Provider::query($q);$refs=array_column($candidates,'ref');
$check(in_array('session:900:g:1',$refs,true)&&in_array('session:901:g:1',$refs,true),'Unjoined and ended quiz/quickboard deployments are selectable');
$defaults=array_column($candidates,'gradebook_default','ref');
$check(!$defaults['session:900:g:1']&&!$defaults['session:901:g:1']&&$defaults['session:907:g:1'],'Automatic display preserves live unexpired scope; historical evaluations require explicit selection');
foreach ([902,903,904,905,906] as $sid) $check(!array_filter($refs,fn($ref)=>str_starts_with($ref,'session:'.$sid.':')),'Only actual own group evaluation: '.$sid);
$check(!array_intersect(['student_id','state','score','metrics','rubric'],array_keys($candidates[0])),'Candidate response contains no participant data');
$check(Workspace_Provider::query(array_replace($q,['offset'=>1,'limit'=>1]))===[$candidates[1]],'Candidate pagination counts sessions');
$wpdb->pdo->exec('DELETE FROM '.Installer::participants_table());
$check(Workspace_Provider::query($q)===$candidates,'No participant rows cannot hide assigned evaluations');
$wpdb->insert(Installer::participants_table(),['session_id'=>901,'user_id'=>2,'data'=>'{"autoEnrolled":true}']);
$selected=Workspace_Provider::query(array_replace($q,['view'=>'gradebook_selected']));
$check(in_array('session:901:g:1',array_column($selected,'ref'),true),'Explicit selected view retains ended evaluation response records');
$check(!Workspace_Provider::query(array_replace($q,['group_ids'=>[0,2]]))&&!Workspace_Provider::query(array_replace($q,['actor_id'=>2])),'Foreign group, zero and actor spoof rejected');
$GLOBALS['participationActor']=2;
$check(!Workspace_Provider::query(array_replace($q,['actor_id'=>2,'teacher'=>false])),'Learner cannot request teacher candidate metadata');
$GLOBALS['participationActor']=1;
$check($before===$wpdb->pdo->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),'Candidate and selected reads preserve session originals');
$runtimeProperty=new ReflectionProperty(TeachingTools\Addon\Seating\Runtime_Bridge::class,'runtime');
$savedRuntime=$runtimeProperty->getValue();$runtimeProperty->setValue(null,null);
try {
    $failure=null;try { Workspace_Provider::query($q); } catch (RuntimeException $error) { $failure=$error; }
    $check($failure&&$failure->getMessage()==='수업 평가 목록을 조회하지 못했습니다.'&&!$failure->getPrevious(),'Missing group gateway is a redacted incomplete source, never an empty complete list');
} finally { $runtimeProperty->setValue(null,$savedRuntime); }
echo "Teaching tools gradebook candidates: $checks native SQLite checks passed.\n";
