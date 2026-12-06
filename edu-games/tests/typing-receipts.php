<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use EduGames\Typing\{Entry_Window,Evaluation_Editor,Receipts,Repository,Rules,Service};
function wp_timezone_string(){return 'Asia/Seoul';}
$checks=0;
function verify_receipt(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
$wpdb=new Typing_Test_DB();typing_test_runtime();$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
$sample=array_values(array_filter(Service::catalog()['samples'],fn($s)=>$s['language']==='python'))[0];
$config=['title'=>'타이핑 A','language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>3,'sampleIds'=>[$sample['id']],'contexts'=>[['type'=>'group','id'=>'g1','revision'=>'r1','label'=>'1반']]];
$a=Service::create_evaluation($config)['evaluation']['id'];$b=Service::create_evaluation(array_replace($config,['title'=>'타이핑 B']))['evaluation']['id'];
$state=Rules::create([['content'=>'abc']],60,95,100);
$events=[['start'=>0,'delete'=>0,'text'=>'a<c','kind'=>'type','at'=>2],['start'=>3,'delete'=>0,'text'=>'','kind'=>'advance','at'=>3],['start'=>0,'delete'=>0,'text'=>'abc','kind'=>'type','at'=>4],['start'=>0,'delete'=>0,'text'=>'초안','kind'=>'type','at'=>5]];
$state=Rules::apply($state,$events,160,true);
function receipt_run($e,$u,$attempt,$s,$status='finished'){
    global $wpdb;
    $ok=$wpdb->insert(Repository::table('runs'),['evaluation_id'=>$e,'user_id'=>$u,'attempt_no'=>$attempt,'version'=>Rules::VERSION,'token'=>uniqid('private-',true),'status'=>$status,'state_json'=>wp_json_encode($s),'metrics_json'=>'{"score":78}','completed_at'=>$status==='finished'?'2026-11-01 01:02:03':null]);
    if(!$ok)throw new RuntimeException('fixture insert');
    return $wpdb->insert_id;
}
$split=$state;$split['storageVersion']=2;$split['journalCount']=count($events);
$rid=receipt_run($a,7,1,Repository::checkpoint($split));$wpdb->insert(Repository::table('seeds'),['run_id'=>$rid,'samples_json'=>wp_json_encode($split['samples'])]);
$wpdb->insert(Repository::table('batches'),['run_id'=>$rid,'revision'=>1,'request_id'=>'not-public','events_json'=>wp_json_encode($events),'event_count'=>4,'received_at'=>160,'finished'=>1]);
$missing=$state;unset($missing['journal']);$missingId=receipt_run($a,7,2,$missing);receipt_run($a,8,1,$state,'running');receipt_run($a,999,1,$state);
$empty=Rules::create([['content'=>'abc']],60,95,100);$emptyId=receipt_run($b,8,1,$empty);receipt_run(0,9,1,$state);
$wpdb->queries=[];$list=Service::evaluations('active');$counts=array_column($list['evaluations'],'submittedCount','id');
verify_receipt($counts===[$b=>1,$a=>1],'unique assigned finished learners only');
verify_receipt(count($wpdb->queries)===3 && substr_count(implode("\n",$wpdb->queries),'typing_runs')===1,'single grouped receipt query for current list page');
verify_receipt($list['evaluations'][0]['sampleTitles']===[$sample['title']],'frozen passage names');
$page=Receipts::roster($a,1,20);verify_receipt(count($page['rows'])===20&&$page['pagination']['total']===30,'bounded roster');
verify_receipt($page['rows'][0]['attempts']===2&&$page['rows'][1]['attempts']===0,'retries versus running');
verify_receipt(array_keys($page['rows'][0])===['userId','name','groups','attempts','state','submittedAt'],'positive receipt field allowlist without scores or source');
verify_receipt($page['rows'][0]['groups']===['1반']&&$page['rows'][0]['state']==='submitted'&&$page['rows'][1]['state']==='running','D-017 deployment labels and submission states');
verify_receipt(count(Receipts::roster($a,2,20)['rows'])===10,'remainder page');
$original=Receipts::original($a,7);verify_receipt($original===['evaluationId'=>$a,'userId'=>7,'attempts'=>[['runId'=>$missingId,'attemptNo'=>2,'texts'=>null],['runId'=>$rid,'attemptNo'=>1,'texts'=>['a<c','abc','초안']]]],'originals bind evaluation, student and run; incomplete journal distinct; accepted typo and partial text, no grading fields');
verify_receipt(Receipts::original($b,8)===['evaluationId'=>$b,'userId'=>8,'attempts'=>[['runId'=>$emptyId,'attemptNo'=>1,'texts'=>['']]]],'empty input not lost');
foreach([[$a,999],[$a,8],[$b,7]] as [$id,$user])verify_receipt(Receipts::original($id,$user)->data['status']===404,'out of roster, unfinished or different assessment');
foreach([[2,['edu_games_manage']],[7,['edu_games_play']]] as [$uid,$caps]){
    $GLOBALS['test_user_id']=$uid;$GLOBALS['caps']=$caps;
    verify_receipt(Receipts::roster($a,1,20)->data['status']===403 && Receipts::original($a,7)->data['status']===403,'other teacher and student denied');
}
$GLOBALS['caps']=['edu_games_manage','edu_games_admin'];verify_receipt(Receipts::original($a,7)===$original,'existing administrator access preserved');
$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
$future=['opensLocal'=>'2099-06-01T10:00','closesLocal'=>'2099-06-01T11:00'];
$scheduled=Service::create_evaluation($config+$future)['evaluation'];$sid=$scheduled['id'];
verify_receipt($scheduled['opensAt']===strtotime('2099-06-01T01:00:00Z') && $scheduled['opensLocal']===$future['opensLocal'],'site-local input roundtrips independently of browser timezone');
foreach ([['opensLocal'=>'2099-02-30T10:00'],['opensLocal'=>'nonsense'],['opensLocal'=>'2099-06-01T11:00','closesLocal'=>'2099-06-01T10:59']] as $invalid)
    verify_receipt(is_wp_error(Service::create_evaluation($config+$invalid)),'invalid/inverted local schedule refused');
Service::set_status($sid,'open');Service::set_status($b,'closed');
$deployed=Service::evaluations('deployed');verify_receipt($deployed['shelfCounts']===['draft'=>1,'deployed'=>1,'archive'=>1]&&array_column($deployed['evaluations'],'id')===[$sid]&&array_column(Service::evaluations('draft')['evaluations'],'id')===[$a],'status shelves filter before pagination');
verify_receipt(Entry_Window::state($scheduled,$scheduled['opensAt']-1)==='upcoming'&&Entry_Window::state($scheduled,$scheduled['opensAt'])==='available'&&Entry_Window::state($scheduled,$scheduled['closesAt'])==='ended','inclusive start, exclusive entry deadline');
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];
verify_receipt(is_wp_error(Service::preview($sid))&&is_wp_error(Service::start(['evaluationId'=>$sid]))&&Service::own_result($sid)['evaluation']['participation']['canStart']===false,'direct and visible entry both blocked before start');
$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
$form=Evaluation_Editor::form($sid);
$save=Evaluation_Editor::save($sid,$config+['revision'=>$form['revision'],'opensLocal'=>'','closesLocal'=>'']);verify_receipt(!is_wp_error($save)&&!isset($save['evaluation']['opensAt']),'clearing schedule restores manual entry');
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];$started=Service::start(['evaluationId'=>$sid,'clientVersion'=>Rules::VERSION]);
verify_receipt(!is_wp_error($started),'new attempt succeeds inside window');
$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
$edited=Evaluation_Editor::save($sid,$config+['revision'=>Evaluation_Editor::form($sid)['revision'],'closesLocal'=>'2000-01-01T00:00']);
verify_receipt(!is_wp_error($edited),'teacher can close new entry without shortening running attempt');
$GLOBALS['test_user_id']=8;$GLOBALS['caps']=['edu_games_play'];verify_receipt(is_wp_error(Service::start(['evaluationId'=>$sid]))&&is_wp_error(Service::preview($sid)),'expired window refuses a new student');
$GLOBALS['test_user_id']=7;verify_receipt(Service::update(['token'=>$started['token']],true)['status']==='running','existing attempt still resumable after window ends');
$GLOBALS['test_user_id']=2;$GLOBALS['caps']=['edu_games_manage'];verify_receipt(Service::evaluations('deployed')['shelfCounts']===['draft'=>0,'deployed'=>0,'archive'=>0],'other teacher cannot count scoped shelves');
$GLOBALS['test_user_id']=1;
$wpdb->failQuery='COUNT(DISTINCT';verify_receipt(is_wp_error(Service::evaluations()),'failed counts are not reported as zero');
echo "$checks typing overview, receipt load, original and permission checks passed\n";
