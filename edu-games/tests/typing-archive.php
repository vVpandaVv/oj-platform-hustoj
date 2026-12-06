<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use EduGames\Typing\{Rules,Service,Repository};
$checks=0;function archive_check(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
$wpdb=new Typing_Test_DB();typing_test_runtime();$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
$ids=array_column(array_filter(Service::catalog()['samples'],fn($s)=>$s['language']==='python'),'id');
$config=['title'=>'보관함 테스트','language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>2,'sampleIds'=>[$ids[0]],'contexts'=>[['type'=>'group','id'=>'g1','revision'=>'r1','label'=>'1반']]];
$a=Service::create_evaluation($config)['evaluation']['id'];$b=Service::create_evaluation(array_replace($config,['title'=>'진행 평가']))['evaluation']['id'];$draft=Service::create_evaluation(array_replace($config,['title'=>'작성 중']))['evaluation']['id'];Service::set_status($a,'open');Service::set_status($b,'open');
archive_check(Service::evaluations('active')['counts']===['active'=>3,'archive'=>0],'teacher active includes drafts and open evaluations');
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];$run=Service::start(['evaluationId'=>$a]);archive_check(!is_wp_error($run),'student starts before closure');
$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];Service::set_status($a,'closed');
$active=Service::evaluations('active');$archive=Service::evaluations('archive');archive_check(!in_array($a,array_column($active['evaluations'],'id'))&&array_column($archive['evaluations'],'id')===[$a],'closed evaluation only appears in archive');
archive_check($archive['counts']===['active'=>2,'archive'=>1],'teacher shelf counts');archive_check(Service::evaluations('active',99,20)['pagination']['page']===1,'teacher page requests clamp to available pages');
archive_check(Service::results($a)['summary']['running']===1,'archived teacher report keeps active attendance');archive_check(count(Service::results($a,1,20,true)['rows'])===30,'archived export includes full assigned roster');
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];archive_check(array_column(Service::assigned('active')['evaluations'],'id')===[$b],'student active list excludes closed and draft');
$own=Service::assigned('archive');archive_check(array_column($own['evaluations'],'id')===[$a]&&$own['evaluations'][0]['participation']['status']==='running','ongoing closed attempt stays resumable in archive');
archive_check(is_wp_error(Service::start(['evaluationId'=>$a])),'archived evaluation rejects new attempt');archive_check(Service::update(['token'=>$run['token']],true)['status']==='running','closure never cuts an active attempt short');
$row=Repository::run($run['token'],7);$s=Repository::state($row);$s['deadline']=microtime(true)-31;$s['startedAt']=$s['deadline']-60;$s['completedCode']=20;$s['attempted']=20;$s['correctAttempts']=20;
$wpdb->db->prepare('UPDATE wp_edu_games_typing_runs SET state_json=?,deadline_at=? WHERE id=?')->execute([wp_json_encode($s),gmdate('Y-m-d H:i:s',time()-31),$row['id']]);
$result=Service::own_result($a);archive_check(count($result['attempts'])===1&&$result['attempts'][0]['status']==='finished','own export settles overdue run');
archive_check((float)$result['attempts'][0]['effectiveCpm']===20.0&&(float)$result['attempts'][0]['inputAccuracy']===100.0,'download data is server-recalculated');
archive_check(!isset($result['attempts'][0]['token'],$result['attempts'][0]['input'],$result['attempts'][0]['journal']),'download rows expose no tokens or code journals');
archive_check($result['evaluation']['status']==='closed'&&$result['evaluation']['result']['id']===(int)$row['id'],'archive retains canonical representative result');
$GLOBALS['test_user_id']=8;archive_check(Service::own_result($a)['attempts']===[],'assigned nonparticipant never receives another student result');
$GLOBALS['test_user_id']=70;archive_check(Service::own_result($a)->data['status']===403,'nonparticipant cannot export result');
$GLOBALS['test_user_id']=2;$GLOBALS['caps']=['edu_games_manage'];archive_check(Service::evaluations('archive')['evaluations']===[],'other teacher cannot browse archive');archive_check(Service::results($a)->data['status']===403,'other teacher cannot export archive');
$GLOBALS['test_user_id']=1;Service::set_status($a,'open');archive_check(Service::evaluations('archive')['pagination']['total']===0&&in_array($a,array_column(Service::evaluations('active')['evaluations'],'id')),'reopening returns evaluation to active list');
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];archive_check((float)Service::own_result($a)['attempts'][0]['effectiveCpm']===20.0,'reopening never alters recorded grade');
archive_check(is_wp_error(Service::assigned('invalid')),'invalid student shelf rejected');$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];archive_check(is_wp_error(Service::evaluations('invalid')),'invalid teacher shelf rejected');
$copy=Repository::evaluation($a);unset($copy['id']);$copy['status']='closed';for($i=0;$i<21;$i++){$copy['title']='보관 평가 '.$i;$wpdb->insert(Repository::table('evaluations'),$copy);}
$second=Service::evaluations('archive',2,20);archive_check($second['pagination']['total']===21&&$second['pagination']['totalPages']===2&&count($second['evaluations'])===1,'archive pagination includes older evaluations without mixing active records');
$wpdb->fail=true;archive_check(is_wp_error(Service::assigned('archive'))&&is_wp_error(Service::evaluations('archive')),'archive query failures remain visible');
echo $checks." assessment archive, export privacy and in-flight continuation checks passed\n";
