<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use EduGames\Typing\{Service,Repository,Evaluation_Editor,Rules};
$wpdb=new Typing_Test_DB();typing_test_runtime();$checks=0;
function check(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function teacher(): void {$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];}
function student(int $id=7): void {$GLOBALS['test_user_id']=$id;$GLOBALS['caps']=['edu_games_play'];}
function body(array $form,array $overrides=[]): array {return array_replace($form['evaluation'],['revision'=>$form['revision']],$overrides);}
teacher();$catalog=Service::catalog()['samples'];$py=array_values(array_filter($catalog,fn($s)=>$s['language']==='python'));$c=array_values(array_filter($catalog,fn($s)=>$s['language']==='c'));
$g1=['type'=>'group','id'=>'g1','revision'=>'r1','label'=>'1반'];$g2=['type'=>'group','id'=>'g2','revision'=>'r1','label'=>'2반'];
$created=Service::create_evaluation(['title'=>'원래 평가','language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>1,'sampleIds'=>[$py[0]['id']],'contexts'=>[$g1,$g2]]);check(!is_wp_error($created),'create');$id=$created['evaluation']['id'];Service::set_status($id,'open');
$form=Evaluation_Editor::form($id);check(!$form['started']&&count($form['samples'])===1&&strlen($form['revision'])===64,'open evaluation has edit controls before attempts');
$class=array_replace($g1,['type'=>'class']);
$classBody=body($form,['contexts'=>[$g1,$class]]);
check(is_wp_error(Service::create_evaluation($classBody)) && is_wp_error(Evaluation_Editor::save($id,$classBody)), 'new, copied and edited evaluations reject additional classes');
$legacy=json_decode(Repository::evaluation($id)['config_json'],true);
$legacy['contexts']=[$class];$frozen=[7=>['1반']];
$retained=\EduGames\Typing\Evaluation_Config::build(body($form,['contexts'=>[$class]]),$legacy,false,$frozen);
check(!is_wp_error($retained)&&$retained['targets']===$frozen&&$retained['config']['contexts']===[$class],'legacy class metadata edits keep exactly the original audience');
$oldSettings=$form['evaluation']['settingsRevision'];
$saved=Evaluation_Editor::save($id,body($form,['title'=>'수정한 평가','language'=>'c','durationSeconds'=>180,'minAccuracy'=>90,'lineEnding'=>'space-enter','sampleIds'=>[$c[0]['id']],'contexts'=>[$g1]]));
check(!is_wp_error($saved)&&$saved['evaluation']['status']==='open'&&$saved['evaluation']['id']===$id,'edit keeps public status and participation URL');
check($saved['evaluation']['language']==='c'&&$saved['evaluation']['durationSeconds']===180&&$saved['evaluation']['lineEnding']==='space-enter'&&$saved['evaluation']['targetCount']===30,'all pre-attempt conditions and roster update');
check($saved['evaluation']['settingsRevision']!==$oldSettings,'changed exam has new preview revision');
check(is_wp_error(Evaluation_Editor::save($id,body($form))),'old editor cannot overwrite a saved update');
student();check(is_wp_error(Evaluation_Editor::form($id))&&is_wp_error(Evaluation_Editor::save($id,body($form))),'student cannot edit or read teacher form');
check(is_wp_error(Service::start(['evaluationId'=>$id,'settingsRevision'=>$oldSettings])),'outdated student preview cannot consume an attempt');
check(is_wp_error(Service::start(['evaluationId'=>$id])),'old client must refresh before starting an edited exam');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_edu_games_typing_runs WHERE evaluation_id={$id}")===0,'stale preview creates no run');
student(37);check(is_wp_error(Service::preview($id)),'removed pre-attempt target loses access');
teacher();$form=Evaluation_Editor::form($id);$before=Repository::evaluation($id);$wpdb->failQuery='INSERT INTO wp_edu_games_typing_targets';
$failed=Evaluation_Editor::save($id,body($form,['contexts'=>[$g2]]));$wpdb->failQuery='';
check(is_wp_error($failed)&&Repository::evaluation($id)===$before,'failed roster replacement rolls back evaluation and audit');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_edu_games_typing_targets WHERE evaluation_id={$id} AND user_id=7")===1,'failed roster replacement restores removed students');
student();$preview=Service::preview($id);$run=Service::start(['evaluationId'=>$id,'settingsRevision'=>$preview['evaluation']['settingsRevision']]);check(!is_wp_error($run)&&$run['metrics']['durationSeconds']===180&&$run['lineEnding']==='space-enter','new attempt uses edited frozen conditions');
$originalRun=Repository::run($run['token'],7);
teacher();$form=Evaluation_Editor::form($id);check($form['started'],'teacher sees record protection after first attempt');
foreach(['durationSeconds'=>60,'minAccuracy'=>95,'lineEnding'=>'enter','language'=>'python','sampleIds'=>[$c[1]['id']],'contexts'=>[$g2]] as $field=>$value){$result=Evaluation_Editor::save($id,body($form,[$field=>$value]));check(is_wp_error($result)&&($result->data['status']??0)===409,'protected field rejected: '.$field);}
$wpdb->queries=[];$edited=Evaluation_Editor::save($id,body($form,['title'=>'제목과 기회 수정','maxAttempts'=>2]));check(!is_wp_error($edited),'title and more attempts editable after first run');
check(!array_filter($wpdb->queries,fn($sql)=>preg_match('/^(DELETE FROM|INSERT INTO|UPDATE) wp_edu_games_typing_targets/',$sql)),'metadata edit does not rewrite roster');
check($edited['evaluation']['settingsRevision']===$preview['evaluation']['settingsRevision'],'metadata edit does not invalidate a prepared exam');
check(Repository::run($run['token'],7)===$originalRun,'existing deadline, code, errors and metric history unchanged');
$form=Evaluation_Editor::form($id);check(is_wp_error(Evaluation_Editor::save($id,body($form,['maxAttempts'=>1]))),'cannot reduce allowed attempts after students start');
$edited=Evaluation_Editor::save($id,body($form,['contexts'=>[$g1,$g2]]));check(!is_wp_error($edited)&&$edited['evaluation']['targetCount']===60,'teacher can add another class without removing existing students');
student(37);check(!is_wp_error(Service::preview($id)),'new class can participate after addition');
student();check(Service::start(['evaluationId'=>$id,'settingsRevision'=>$preview['evaluation']['settingsRevision']])['token']===$run['token'],'repeat start resumes original locked attempt');
teacher();$form=Evaluation_Editor::form($id);Service::set_status($id,'closed');check(is_wp_error(Evaluation_Editor::save($id,body($form))),'status changes invalidate stale editor');
$form=Evaluation_Editor::form($id);$edited=Evaluation_Editor::save($id,body($form,['title'=>'보관된 평가 수정']));check(!is_wp_error($edited)&&$edited['evaluation']['status']==='closed','archive edit does not silently reopen evaluation');
$audit=json_decode(Repository::evaluation($id)['audit_json'],true);check(end($audit)['action']==='updated'&&in_array('title',end($audit)['changes'],true),'edit changes audited');
$GLOBALS['test_user_id']=2;$GLOBALS['caps']=['edu_games_manage'];check(is_wp_error(Evaluation_Editor::form($id))&&is_wp_error(Evaluation_Editor::save($id,body($form))),'another teacher cannot modify owned evaluation');
check(count(array_filter($wpdb->queries,fn($sql)=>str_ends_with($sql,' FOR UPDATE')))>0,'attempt and edit operations acquire evaluation row lock');
echo "PASS: {$checks} evaluation editing, frozen records, ownership, stale preview and rollback checks.\n";
