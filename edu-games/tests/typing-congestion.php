<?php
declare(strict_types=1);
require __DIR__ . '/typing-support.php';
use EduGames\Typing\{Rules,Repository,Service};
$checks=0;
function check(bool $ok,string $message): void {global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
$wpdb=new Typing_Test_DB();$GLOBALS['caps']=array('edu_games_play','edu_games_manage');
$samples=array(array('id'=>'one','language'=>'python','title'=>'One','content'=>'ab'),array('id'=>'two','language'=>'python','title'=>'Two','content'=>'cd'));
$insert=static function(int $user,array $state,string $token): void {
    global $wpdb;$m=Rules::metrics($state,microtime(true));
    $wpdb->insert(Repository::table('runs'),array('token'=>$token,'user_id'=>$user,'evaluation_id'=>1,'attempt_no'=>1,'challenge'=>'evaluation-1','version'=>$state['version'],'status'=>$state['status'],'revision'=>0,'last_request'=>'','state_json'=>wp_json_encode($state),'metrics_json'=>wp_json_encode($m),'deadline_at'=>gmdate('Y-m-d H:i:s',(int)ceil($state['deadline'])),'effective_cpm'=>$m['effectiveCpm'],'input_accuracy'=>$m['inputAccuracy'],'qualified'=>$m['qualified']?1:0,'started_at'=>gmdate('Y-m-d H:i:s',(int)$state['startedAt']),'completed_at'=>null));
};
$old=Rules::create($samples,60,95,microtime(true)-100);unset($old['transportGraceSeconds']);$old['status']='finished';$old['input']='a';$oldToken=str_repeat('f',48);$insert(99,$old,$oldToken);
$before=$wpdb->get_row('SELECT * FROM '.Repository::table('runs').' WHERE user_id=99',ARRAY_A);
foreach(range(7,36) as $user){
    $GLOBALS['test_user_id']=$user;$s=Rules::create($samples,60,95,microtime(true)-2);$token=str_pad(dechex($user),48,'0',STR_PAD_LEFT);$insert($user,$s,$token);
    $events=array(array('kind'=>'type','start'=>0,'delete'=>0,'text'=>'xb','at'=>0),array('kind'=>'advance','start'=>2,'delete'=>0,'text'=>'','at'=>100),array('kind'=>'type','start'=>0,'delete'=>0,'text'=>'c','at'=>200));
    $request=array('token'=>$token,'revision'=>0,'requestId'=>'typing-hotfix-'.$user,'events'=>$events,'compact'=>true);
    $view=Service::update($request);check(!is_wp_error($view),'Update succeeds');
    check(!isset($view['samples']),'Compact update omits repeated code bank');
    check($view['input']==='c'&&$view['sampleIndex']===1,'Next sample is server verified');
    check($view['metrics']['validCharacters']===2&&$view['metrics']['mistakes']===1,'Only matching code earns CPM; typo remains');
    check($view['metrics']['attempted']===3,'Enter command is not an extra mistake');
    $retry=Service::update($request);check($retry['revision']===1&&$retry['metrics']===$view['metrics'],'Lost-response retries are idempotent');
    $full=Service::update(array('token'=>$token),true);check(isset($full['samples'])&&count($full['samples'])===2,'Resume still includes the frozen code bank');
    $GLOBALS['test_user_id']=1000;check(is_wp_error(Service::update(array('token'=>$token),true)),'Another student cannot read this run');
}
check($wpdb->get_row('SELECT * FROM '.Repository::table('runs').' WHERE user_id=99',ARRAY_A)===$before,'Existing finished record remains byte-for-byte unchanged');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM '.Repository::table('runs'))===31,'No attempt is deleted or duplicated');
$event=array('kind'=>'type','start'=>0,'delete'=>0,'text'=>'a','at'=>59000);
$new=Rules::apply(Rules::create($samples,60,95,1000),array($event),1070,true);
check($new['input']==='a'&&$new['status']==='finished','A delayed final batch is preserved inside the new bounded transport grace');
check(($new['verificationIssue']??null)==='stale_batch'&&!Rules::metrics($new,1070)['qualified'],'Stale transport is flagged for review, never granted an unchecked ranking');
$legacy=Rules::create($samples,60,95,1000);unset($legacy['transportGraceSeconds']);$legacy=Rules::apply($legacy,array($event),1070,true);
check($legacy['input']===''&&$legacy['lateBatch'],'Pre-patch runs retain their original finalization policy');
try{$bad=$event;$bad['at']=61000;Rules::apply(Rules::create($samples,60,95,1000),array($bad),1070,true);check(false,'Must reject after-clock input');}catch(InvalidArgumentException){check(true,'After-clock timestamps remain rejected');}
echo "Typing congestion: {$checks} server checks passed\n";
