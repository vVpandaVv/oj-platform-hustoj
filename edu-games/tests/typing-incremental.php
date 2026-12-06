<?php
declare(strict_types=1);
require __DIR__.'/typing-support.php';
use EduGames\Typing\{Rules,Repository,Service};
$checks=0;
function expect(bool $ok,string $message): void {global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
function stored(int $id): array {global $wpdb;return $wpdb->db->query('SELECT * FROM wp_edu_games_typing_runs WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);}
function batches(int $id): array {global $wpdb;return $wpdb->db->query('SELECT * FROM wp_edu_games_typing_batches WHERE run_id='.$id.' ORDER BY revision')->fetchAll(PDO::FETCH_ASSOC);}
function seed_run(int $user,array $s): array {
    global $wpdb;$token=bin2hex(random_bytes(24));$m=Rules::metrics($s,microtime(true));
    $wpdb->insert(Repository::table('runs'),['token'=>$token,'user_id'=>$user,'evaluation_id'=>1,'attempt_no'=>1,'challenge'=>'evaluation-1','version'=>$s['version'],'status'=>$s['status'],'revision'=>0,'last_request'=>'','state_json'=>wp_json_encode(Repository::checkpoint($s)),'metrics_json'=>wp_json_encode($m),'deadline_at'=>gmdate('Y-m-d H:i:s',(int)ceil($s['deadline'])),'effective_cpm'=>$m['effectiveCpm'],'input_accuracy'=>$m['inputAccuracy'],'qualified'=>$m['qualified']?1:0,'started_at'=>gmdate('Y-m-d H:i:s',(int)$s['startedAt']),'completed_at'=>null]);
    $id=$wpdb->insert_id;if(Rules::incremental($s))$wpdb->insert(Repository::table('seeds'),['run_id'=>$id,'samples_json'=>wp_json_encode($s['samples'])]);
    return Repository::run($token,$user);
}
$wpdb=new Typing_Test_DB();$GLOBALS['caps']=['edu_games_play','edu_games_manage'];
$samples=[['id'=>'tiny-one','language'=>'python','title'=>'One','content'=>"ab\n cd"],['id'=>'tiny-two','language'=>'python','title'=>'Two','content'=>'xy']];
$config=['language'=>'python','durationSeconds'=>60,'minAccuracy'=>95,'maxAttempts'=>2,'version'=>Rules::VERSION,'lineEnding'=>'enter','samples'=>$samples,'sampleIds'=>array_column($samples,'id'),'contexts'=>[],'targetCount'=>30];
$wpdb->insert(Repository::table('evaluations'),['owner_id'=>1,'title'=>'Original evaluation','status'=>'open','config_json'=>wp_json_encode($config),'audit_json'=>'[]','created_at'=>'2026-11-25 00:00:00']);
foreach(range(7,36) as $user)$wpdb->insert(Repository::table('targets'),['evaluation_id'=>1,'user_id'=>$user,'groups_json'=>'["1반"]']);
$evaluation=Repository::evaluation(1);
$old=Rules::create($samples,60,95,microtime(true)-2,Rules::PREVIOUS_VERSION);$old=Rules::apply($old,[['kind'=>'type','start'=>0,'delete'=>0,'text'=>'a','at'=>0]],microtime(true));
$oldRow=seed_run(7,$old);$oldBytes=stored((int)$oldRow['id']);$GLOBALS['test_user_id']=7;
expect(Service::start(['evaluationId'=>1])['token']===$oldRow['token'],'Existing active attempt is reused');
expect(stored((int)$oldRow['id'])===$oldBytes,'Resuming an old attempt does not migrate or rewrite it');
$oldView=Service::update(['token'=>$oldRow['token'],'revision'=>0,'requestId'=>'old-active-0001','events'=>[['kind'=>'type','start'=>1,'delete'=>0,'text'=>'b','at'=>100]]]);
$oldState=json_decode(stored((int)$oldRow['id'])['state_json'],true);
expect(!Rules::incremental($oldState)&&count($oldState['journal'])===2&&isset($oldState['samples']),'Pre-update active attempt retains inline history and frozen samples');
expect(batches((int)$oldRow['id'])===[],'Old attempts create no incremental batches');
$finished=$old;$finished['status']='finished';$finishedRow=seed_run(99,$finished);$finishedBytes=stored((int)$finishedRow['id']);

$GLOBALS['test_user_id']=9;$run=Service::start(['evaluationId'=>1]);expect(!is_wp_error($run),'New attempt starts');$row=Repository::run($run['token'],9);$id=(int)$row['id'];
$s=json_decode($row['state_json'],true);
expect(Rules::incremental($s)&&!isset($s['samples'],$s['journal'])&&$s['journalCount']===0,'New checkpoint contains neither history nor frozen sample bank');
$frozen=$wpdb->db->query('SELECT samples_json FROM wp_edu_games_typing_seeds WHERE run_id='.$id)->fetchColumn();
expect(json_decode($frozen,true)===$samples,'Frozen samples are saved once');
$request=['token'=>$run['token'],'revision'=>0,'requestId'=>'delta-00000001','compact'=>true,'events'=>[['kind'=>'type','start'=>0,'delete'=>0,'text'=>'xb','at'=>0]]];
$view=Service::update($request);expect(!is_wp_error($view)&&$view['metrics']['mistakes']===1&&$view['metrics']['validCharacters']===1,'New storage preserves original typo and valid CPM rules');
$first=batches($id);expect(count($first)===1&&json_decode($first[0]['events_json'],true)===$request['events'],'Only the newly accepted edit is appended');
expect(json_decode(stored($id)['state_json'],true)['journalCount']===1,'Total event counter is persisted');
$retry=Service::update($request);expect($retry['revision']===1&&$retry['metrics']['attempted']===$view['metrics']['attempted']&&batches($id)===$first,'Lost response retry is idempotent');
$second=['token'=>$run['token'],'revision'=>1,'requestId'=>'delta-00000002','compact'=>true,'events'=>[
    ['kind'=>'delete','start'=>0,'delete'=>1,'text'=>'','at'=>100],['kind'=>'type','start'=>0,'delete'=>0,'text'=>'a','at'=>200],
    ['kind'=>'type','start'=>2,'delete'=>0,'text'=>"\n",'at'=>300],['kind'=>'type','start'=>3,'delete'=>0,'text'=>' ','at'=>400],['kind'=>'type','start'=>4,'delete'=>0,'text'=>'cd','at'=>500]]];
$before=stored($id);$wpdb->failInsertTable=Repository::table('batches');$failure=Service::update($second);
expect(is_wp_error($failure)&&$failure->data['status']===500,'Batch insert failure is reported as a storage error');
expect(stored($id)===$before&&batches($id)===$first,'Failed batch insert rolls checkpoint and metrics back');
$wpdb->failInsertTable='';$wpdb->failQuery='COMMIT';$failure=Service::update($second);$wpdb->failQuery='';
expect(is_wp_error($failure)&&stored($id)===$before&&batches($id)===$first,'Commit failure leaves no partial checkpoint or batch');
$view=Service::update($second);expect(!is_wp_error($view)&&$view['sampleIndex']===1&&$view['input']==='','Corrected code advances normally');
expect($view['metrics']['mistakes']===0&&$view['metrics']['historicalMistakes']===1&&$view['metrics']['inputAccuracy']===100.0&&$view['metrics']['attempted']===7&&$view['metrics']['validCharacters']===6,'Corrected v4 input recovers accuracy, counts whitespace and preserves diagnostic history');
$all=batches($id);expect(count($all)===2&&$all[0]===$first[0]&&count(json_decode($all[1]['events_json'],true))===5,'Earlier batch is immutable and next batch contains only its five edits');
expect(json_decode(stored($id)['state_json'],true)['journalCount']===6,'Total journal limit counts all batches');
expect($wpdb->db->query('SELECT samples_json FROM wp_edu_games_typing_seeds WHERE run_id='.$id)->fetchColumn()===$frozen,'Updates never rewrite the seed');
$conflict=Service::update(array_replace($second,['requestId'=>'delta-conflict-0001']));
expect(is_wp_error($conflict)&&$conflict->data['status']===409&&batches($id)===$all,'Stale concurrent edits cannot append or overwrite state');
$conflict=Service::update($request);expect(is_wp_error($conflict)&&$conflict->data['status']===409&&batches($id)===$all,'An older retransmission cannot duplicate an already committed batch');
$stale=Repository::run($run['token'],9);$stale['revision']=0;
expect(!Repository::save($stale,Repository::state($stale),'cas-failure-0001',true)&&batches($id)===$all,'Checkpoint CAS failure rolls the transaction back');
$resume=Service::update(['token'=>$run['token']],true);
expect($resume['samples']===$samples&&$resume['sampleIndex']===1&&$resume['metrics']['mistakes']===0&&$resume['metrics']['historicalMistakes']===1,'Resume hydrates fixed samples without replaying or exposing the journal');
expect(!isset($resume['journal'],$resume['journalCount'],$resume['storageVersion']),'Internal storage data is not exposed to the client');
$next=['token'=>$run['token'],'revision'=>2,'requestId'=>'delta-00000003','events'=>[['kind'=>'type','start'=>0,'delete'=>0,'text'=>'x','at'=>600]],'compact'=>true];
$before=stored($id);$wpdb->failQuery='SELECT samples_json';$failure=Service::update($next);
expect(is_wp_error($failure)&&$failure->data['status']===500&&stored($id)===$before,'Missing/unreadable fixed sample data fails closed without changing a grade');
expect(is_wp_error(Service::update(['token'=>$run['token']],true)),'Unavailable fixed data also gives a resumable API error');$wpdb->failQuery='';
$GLOBALS['test_user_id']=10;expect(Service::update($next)->data['status']===404,'Another student cannot submit to this run');
$GLOBALS['test_user_id']=9;$view=Service::update($next);expect($view['metrics']['validCharacters']===7,'Input continues after a transient storage failure');
expect(Repository::evaluation(1)===$evaluation&&$wpdb->db->query('SELECT COUNT(*) FROM wp_edu_games_typing_targets')->fetchColumn()===30,'Original evaluation settings and all students are preserved');
expect(stored((int)$finishedRow['id'])===$finishedBytes,'Existing finished record remains byte-for-byte unchanged');

$GLOBALS['test_user_id']=11;$wpdb->failInsertTable=Repository::table('seeds');$count=$wpdb->db->query('SELECT COUNT(*) FROM wp_edu_games_typing_runs')->fetchColumn();$failedStart=Service::start(['evaluationId'=>1]);$wpdb->failInsertTable='';
expect(is_wp_error($failedStart)&&$wpdb->db->query('SELECT COUNT(*) FROM wp_edu_games_typing_runs')->fetchColumn()===$count,'Failed seed creation consumes no attempt and creates no orphan run');
$wpdb->engine='MyISAM';expect(Service::start(['evaluationId'=>1])->data['status']===503,'New incremental attempts require transactional storage');$wpdb->engine='InnoDB';
$wpdb->db->exec('ALTER TABLE wp_edu_games_typing_batches RENAME TO wp_saved_batches');
expect(Service::start(['evaluationId'=>1])->data['status']===503,'Incomplete schema blocks only new attempts');
$GLOBALS['test_user_id']=7;expect(Service::update(['token'=>$oldRow['token']],true)['input']==='ab','Old inline attempt resumes even when new tables are unavailable');
$oldMore=Service::update(['token'=>$oldRow['token'],'revision'=>1,'requestId'=>'old-active-0002','events'=>[['kind'=>'type','start'=>2,'delete'=>0,'text'=>"\n",'at'=>600]]]);
expect(!is_wp_error($oldMore),'Old inline updates do not depend on the incremental tables');
$wpdb->db->exec('ALTER TABLE wp_saved_batches RENAME TO wp_edu_games_typing_batches');
$limit=Rules::create($samples,60,95,1000);$limit['storageVersion']=2;$limit['journalCount']=29999;
try{Rules::apply($limit,[['kind'=>'type','start'=>0,'delete'=>0,'text'=>'a','at'=>0],['kind'=>'type','start'=>1,'delete'=>0,'text'=>'b','at'=>100]],1001);expect(false,'Global journal limit must apply');}catch(InvalidArgumentException){expect(true,'Global journal limit is enforced across batches');}

$end=Rules::create($samples,60,95,microtime(true)-60.1);$end['storageVersion']=2;$end['journalCount']=0;$endRow=seed_run(12,$end);$GLOBALS['test_user_id']=12;
$result=Service::update(['token'=>$endRow['token'],'revision'=>0,'requestId'=>'finish-delta-0001','finish'=>true,'events'=>[['kind'=>'type','start'=>0,'delete'=>0,'text'=>'ab','at'=>59000]]]);
expect(!is_wp_error($result)&&$result['status']==='finished'&&$result['metrics']['effectiveCpm']===2.0,'Final result remains server-calculated with the original time limit');
$endBatches=batches((int)$endRow['id']);$replay=Rules::create($samples,60,95,$end['startedAt']);
foreach($endBatches as $batch)$replay=Rules::apply($replay,json_decode($batch['events_json'],true),(float)$batch['received_at'],(bool)$batch['finished']);
expect(Rules::metrics($replay,microtime(true))===$result['metrics'],'Append-only batches can reproduce the exact server-confirmed result');
$report=Service::own_result(1);expect((float)$report['attempts'][0]['effectiveCpm']===2.0,'Student result download still uses the final verified metric');
$GLOBALS['test_user_id']=1;$GLOBALS['caps']=['edu_games_manage'];
expect(Service::results(1)['summary']['assigned']===30,'Teacher results retain the full existing roster');
$wpdb->db->exec('UPDATE wp_edu_games_typing_runs SET evaluation_id=0 WHERE id='.(int)$endRow['id']);
$wpdb->failQuery='DELETE FROM wp_edu_games_typing_seeds';expect(Repository::delete_solo((int)$endRow['id'])===false&&batches((int)$endRow['id'])===$endBatches,'Failed moderation cleanup rolls back all child deletion');$wpdb->failQuery='';
expect(Repository::delete_solo((int)$endRow['id'])===1&&batches((int)$endRow['id'])===[],'Explicit solo ranking deletion removes associated new logs');
expect(Repository::delete_solo($id)===0&&count(batches($id))===3,'Public ranking deletion never removes a formal assessment or its logs');
echo "{$checks} incremental typing storage, rollback, replay and compatibility checks passed\n";
