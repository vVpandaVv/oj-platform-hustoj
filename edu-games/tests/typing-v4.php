<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use EduGames\Typing\{Rules,Service,Repository,Evaluation_Editor,Comparison};
$checks=0;function check(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function event(int $start,int $delete,string $text,int $at,string $kind='type'): array {return compact('start','delete','text','at','kind');}
function get_transient($key){return $GLOBALS['comparison_cache'][$key]??false;}
function set_transient($key,$value,$ttl){$GLOBALS['comparison_cache'][$key]=$value;return true;}
$samples=[['id'=>'tiny','title'=>'Tiny','language'=>'python','content'=>'a b']];
foreach([Rules::VERSION,Rules::SPACE_VERSION,Rules::PREVIOUS_VERSION,Rules::LEGACY_VERSION] as $version){
    $s=Rules::create($samples,60,95,1000,$version);$s=Rules::apply($s,[event(0,0,'axb',0)],1001);$bad=Rules::metrics($s,1001);
    check($bad['inputAccuracy']<100,'A wrong space position lowers accuracy: '.$version);
    $s=Rules::apply($s,[event(1,1,' ',100)],1001);$m=Rules::metrics($s,1060);
    check($m['validCharacters']===(Rules::corrected($version)?3:2),'Whitespace speed is versioned: '.$version);
    check($m['inputAccuracy']===(Rules::corrected($version)?100.0:75.0),'Corrected accuracy is versioned: '.$version);
    check($m['historicalMistakes']===1&&$m['mistakes']===(Rules::corrected($version)?0:1),'Original typo remains diagnostic, not a new-rule penalty');
}
$s=Rules::create([['content'=>'a b c']],60,95,1000,Rules::SPACE_VERSION);$s=Rules::apply($s,[event(0,0,'a x',0),event(2,1,'b',100)],1001);
for($i=0;$i<20;$i++){$s=Rules::apply($s,[event(2,1,'x',200+$i*2),event(2,1,'b',201+$i*2)],1001);$m=Rules::metrics($s,1005);check($m['inputAccuracy']===100.0&&$m['validCharacters']===3&&$m['mistakes']===0,'Repeated corrections never lower corrected accuracy or multiply CPM');}
$s=Rules::apply($s,[event(3,0,'z',500),event(3,1,'',600,'delete')],1001);check(Rules::metrics($s,1005)['inputAccuracy']===100.0,'Deleting an extra typo restores 100 percent');
$s=Rules::apply($s,[event(2,1,'',700,'delete')],1001);check(Rules::metrics($s,1005)['validCharacters']===2,'Deleting a correct character removes its speed credit');
$blank=Rules::apply(Rules::create($samples,60,95,1000,Rules::SPACE_VERSION),[event(0,0,'             ',0)],1001);$m=Rules::metrics($blank,1060);
check($m['validCharacters']===1&&!$m['qualified']&&$m['score']===0,'Space spam earns only the one matching space and never qualifies');
$line=[['content'=>"ab\ncd"]];
foreach(['enter','space-enter'] as $mode){$s=Rules::create($line,60,95,1000,Rules::VERSION,$mode);$s=Rules::apply($s,[event(0,0,'ab',0),event(2,0,"\n",100,$mode==='enter'?'type':'linebreak')],1001);check(Rules::metrics($s,1005)['validCharacters']===3&&Rules::metrics($s,1005)['inputAccuracy']===100.0,'Both accepted line-ending modes count one character');}

$wpdb=new Typing_Test_DB();typing_test_runtime();$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
$ids=array_column(array_filter(Service::catalog()['samples'],fn($s)=>$s['language']==='python'),'id');
$form=['title'=>'Scoring policy','language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>3,'sampleIds'=>[$ids[0]],'contexts'=>[['type'=>'group','id'=>'g1','label'=>'1반','revision'=>'r1']]];
$evaluation=Service::create_evaluation($form)['evaluation'];check($evaluation['version']===Rules::VERSION,'New evaluations default to v5');
$id=$evaluation['id'];$old=Evaluation_Editor::form($id);$saved=Evaluation_Editor::save($id,array_replace($old['evaluation'],['revision'=>$old['revision'],'version'=>Rules::PREVIOUS_VERSION]));check($saved['evaluation']['version']===Rules::PREVIOUS_VERSION,'A no-attempt draft can explicitly select the old standard');
$old=Evaluation_Editor::form($id);$saved=Evaluation_Editor::save($id,array_replace($old['evaluation'],['revision'=>$old['revision'],'version'=>Rules::VERSION]));check($saved['evaluation']['version']===Rules::VERSION,'Existing unused evaluations can be upgraded to v5');
Service::set_status($id,'open');$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];
$denied=Service::start(['evaluationId'=>$id,'clientVersion'=>Rules::PREVIOUS_VERSION,'settingsRevision'=>$saved['evaluation']['settingsRevision']]);check(is_wp_error($denied)&&$denied->data['status']===426,'An outdated client cannot consume a v5 attempt');
check((int)$wpdb->db->query('SELECT COUNT(*) FROM wp_edu_games_typing_runs')->fetchColumn()===0,'Rejected old client consumes no attempt');
$run=Service::start(['evaluationId'=>$id,'clientVersion'=>Rules::VERSION,'settingsRevision'=>$saved['evaluation']['settingsRevision']]);check($run['version']===Rules::VERSION,'Current client starts the new policy');
$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];$old=Evaluation_Editor::form($id);$change=Evaluation_Editor::save($id,array_replace($old['evaluation'],['revision'=>$old['revision'],'version'=>Rules::PREVIOUS_VERSION]));check(is_wp_error($change)&&$change->data['status']===409,'Started assessments keep their frozen criterion');

// A real old evaluation with old inline and incremental attempts, not rewritten scores.
$config=['language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>3,'version'=>Rules::PREVIOUS_VERSION,'lineEnding'=>'enter','sampleIds'=>['tiny'],'samples'=>$samples,'contexts'=>[],'targetCount'=>30];
$wpdb->insert(Repository::table('evaluations'),['owner_id'=>1,'title'=>'Past class','status'=>'closed','config_json'=>wp_json_encode($config),'audit_json'=>'[]','created_at'=>'2026-11-25 00:00:00']);$past=$wpdb->insert_id;
foreach(range(7,36) as $user)$wpdb->insert(Repository::table('targets'),['evaluation_id'=>$past,'user_id'=>$user,'groups_json'=>'["1반"]']);
function old_attempt(int $evaluation,int $user,int $attempt,array $samples,array $events,bool $incremental=false,string $version=Rules::PREVIOUS_VERSION,bool $flag=false): array {
    global $wpdb;$s=Rules::create($samples,60,95,1000,$version);if($incremental){$s['storageVersion']=2;$s['journalCount']=0;}
    $chunks=array_chunk($events,2);foreach($chunks as $chunk)$s=Rules::apply($s,$chunk,1001+end($chunk)['at']/1000);$s=Rules::apply($s,[],1060,true);if($flag)$s['verificationIssue']='stale_batch';$m=Rules::metrics($s,1060);unset($m['historicalMistakes']);
    $token=bin2hex(random_bytes(24));$wpdb->insert(Repository::table('runs'),['token'=>$token,'user_id'=>$user,'evaluation_id'=>$evaluation,'attempt_no'=>$attempt,'challenge'=>'evaluation-'.$evaluation,'version'=>$version,'status'=>'finished','revision'=>count($chunks)+1,'last_request'=>'past-final-'.$user.'-'.$attempt,'state_json'=>wp_json_encode(Repository::checkpoint($s)),'metrics_json'=>wp_json_encode($m),'deadline_at'=>'1970-01-01 00:17:40','effective_cpm'=>$m['effectiveCpm'],'input_accuracy'=>$m['inputAccuracy'],'qualified'=>$m['qualified']?1:0,'started_at'=>'1970-01-01 00:16:40','completed_at'=>'1970-01-01 00:17:40']);$id=$wpdb->insert_id;
    if($incremental){$wpdb->insert(Repository::table('seeds'),['run_id'=>$id,'samples_json'=>wp_json_encode($samples)]);foreach($chunks as $i=>$chunk)$wpdb->insert(Repository::table('batches'),['run_id'=>$id,'revision'=>$i+1,'request_id'=>'past-batch-'.$i,'events_json'=>wp_json_encode($chunk),'event_count'=>count($chunk),'received_at'=>1001+end($chunk)['at']/1000,'finished'=>0]);}
    return Repository::run($token,$user);
}
$v4=old_attempt($past,12,1,$samples,[event(0,0,'   ',0)],true,Rules::SPACE_VERSION);
$converted=Comparison::recalculate($v4);check($converted['available']&&$converted['metrics']['validCharacters']===0&&json_decode($v4['metrics_json'],true)['validCharacters']===1,'v4 space-only credit is removed in the comparison, not the original');
$one=old_attempt($past,7,1,$samples,[event(0,0,'a b',0)]);
$two=old_attempt($past,7,2,$samples,[event(0,0,'x',0),event(0,1,'',100,'delete'),event(0,0,'a b',200),event(0,0,'a b',300)],true);
$legacy=old_attempt($past,8,1,$samples,[event(0,0,'x b',0)],false,Rules::LEGACY_VERSION);
$flagged=old_attempt($past,9,1,$samples,[event(0,0,'a b',0)],true,Rules::PREVIOUS_VERSION,true);
$missing=old_attempt($past,10,1,$samples,[event(0,0,'a b',0)]);$data=json_decode($missing['state_json'],true);unset($data['journal']);$wpdb->db->prepare('UPDATE wp_edu_games_typing_runs SET state_json=? WHERE id=?')->execute([json_encode($data),$missing['id']]);
$before=[];foreach(['evaluations','targets','runs','seeds','batches'] as $table)$before[$table]=$wpdb->db->query('SELECT * FROM '.Repository::table($table))->fetchAll(PDO::FETCH_ASSOC);
$compare=Comparison::student($past,7);check($compare['recorded']['attemptNo']===1&&$compare['recalculated']['attemptNo']===2,'Comparison independently selects old and new representative attempts');
check($compare['recorded']['effectiveCpm']==2&&$compare['recalculated']['effectiveCpm']==6&&$compare['recalculated']['inputAccuracy']===100.0,'Past corrected input includes spaces and recovers accuracy');
check(count($compare['attempts'])===2&&!$compare['incomplete'],'Every completed attempt is available, not just the old representative');
$wpdb->queries=[];check(Comparison::recalculate($two)['available']&&count($wpdb->queries)===0,'Finished recalculation cache avoids repeated history queries');
$oldV2=Comparison::student($past,8);check($oldV2['recorded']['effectiveCpm']==0&&$oldV2['recalculated']['effectiveCpm']==1,'Old prefix-only records can be compared without rewriting them');
$review=Comparison::student($past,9);check($review['recalculated']['verificationIssue']==='stale_batch'&&!$review['recalculated']['qualified'],'Comparison never clears original transport review flags');
$unavailable=Comparison::student($past,10);check(!$unavailable['recalculated']&&$unavailable['incomplete'],'Missing history is unavailable, never a fabricated estimate');
check(Comparison::student($past,11)['attempts']===[],'Nonparticipants have no fabricated zero or 100 percent result');
foreach($before as $table=>$rows)check($wpdb->db->query('SELECT * FROM '.Repository::table($table))->fetchAll(PDO::FETCH_ASSOC)===$rows,'Comparison preserves original '.$table.' rows byte-for-byte');
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];check(Comparison::student($past,7)->data['status']===403,'Students cannot retrieve class comparison');
$GLOBALS['test_user_id']=2;$GLOBALS['caps']=['edu_games_manage'];check(Comparison::student($past,7)->data['status']===403,'Another teacher cannot retrieve this comparison');
$GLOBALS['test_user_id']=1;check(Comparison::student($past,99)->data['status']===404,'An unrelated student cannot be queried');
$GLOBALS['comparison_cache']=[];$wpdb->db->exec('DELETE FROM wp_edu_games_typing_batches WHERE run_id='.(int)$two['id'].' AND revision=1');check(!Comparison::recalculate($two)['available'],'Incomplete incremental history is detected');
echo "{$checks} v4 whitespace, corrected accuracy, frozen standards and historical comparison checks passed\n";
