<?php
declare(strict_types=1);
// Run unchanged against an extracted 1.15.0 and the new tree in separate processes.
$root=$argv[1]??dirname(__DIR__);$incremental=($argv[2]??'legacy')==='incremental';
require $root.'/tests/typing-support.php';
use EduGames\Typing\{Rules,Repository,Service};
use EduGames\Games\Modules\Code_Typing\Code_Typing_Module;
$GLOBALS['test_user_id']=7;$GLOBALS['caps']=['edu_games_play'];
$catalog=array_values(array_filter(Code_Typing_Module::rules()['samples'],static fn($s)=>$s['mode']==='assessment'&&$s['language']==='python'));
$catalog=array_map(static fn($s)=>array_intersect_key($s,array_flip(['id','title','language','content','sourceKind','languageVersion','expectedOutput'])),$catalog);
function fresh_state(array $samples,int $seconds): array {global $incremental;$s=Rules::create($samples,$seconds,95,1000);if($incremental){$s['storageVersion']=2;$s['journalCount']=0;}return $s;}
function checkpoint(array $s): array {global $incremental;return $incremental?Repository::checkpoint($s):$s;}
function edits(array &$s,int $from,int $to,int $rate): array {
    $events=[];
    for($n=$from;$n<$to;$n++){
        $target=Rules::chars($s['samples'][$s['sampleIndex']%count($s['samples'])]['content']);$pos=count(Rules::chars($s['input']));
        $e=['kind'=>'type','start'=>$pos,'delete'=>0,'text'=>$target[$pos],'at'=>(int)round($n*1000/$rate)];
        $s=Rules::apply($s,[$e],1000+$e['at']/1000);$events[]=$e;
    }
    return $events;
}
function percentile(array $values,float $p): float {sort($values);return round($values[(int)ceil(count($values)*$p)-1],3);}
$checkpoints=[];
foreach([[3,3,60],[3,3,290],[3,3,590],[30,3,290],[3,6,290]] as [$count,$rate,$age]){
    $samples=array_slice($catalog,0,$count);$state=fresh_state($samples,600);edits($state,0,$age*$rate,$rate);$seed=$state;
    $events=edits($state,$age*$rate,$age*$rate+(int)floor(5.5*$rate),$rate);
    $wpdb=new Typing_Test_DB();$token=str_repeat('a',48);$request=['token'=>$token,'revision'=>0,'requestId'=>'benchmark-request-0001','events'=>$events,'compact'=>true];
    $wpdb->insert(Repository::table('runs'),['token'=>$token,'user_id'=>7,'evaluation_id'=>1,'attempt_no'=>1,'challenge'=>'evaluation-1','version'=>Rules::VERSION,'status'=>'running','revision'=>0,'last_request'=>'','state_json'=>'{}','metrics_json'=>'{}','deadline_at'=>'2100-01-01 00:00:00','effective_cpm'=>0,'input_accuracy'=>0,'qualified'=>0,'started_at'=>'2026-11-25 00:00:00','completed_at'=>null]);
    $id=$wpdb->insert_id;if($incremental)$wpdb->insert(Repository::table('seeds'),['run_id'=>$id,'samples_json'=>wp_json_encode($samples)]);
    $times=[];$queries=0;$stateBytes=0;$newBatchBytes=0;$responseBytes=0;
    for($i=0;$i<60;$i++){
        $seed['startedAt']=microtime(true)-$age-5.5;$seed['deadline']=$seed['startedAt']+600;
        $wpdb->db->prepare('UPDATE wp_edu_games_typing_runs SET state_json=?,revision=0,last_request="",status="running" WHERE user_id=7')->execute([wp_json_encode(checkpoint($seed))]);
        if($incremental)$wpdb->db->exec('DELETE FROM wp_edu_games_typing_batches');
        $wpdb->queries=[];$wpdb->inserts=[];$start=hrtime(true);$view=Service::update($request);
        if(is_wp_error($view))throw new RuntimeException($view->message);
        $responseBytes=strlen(wp_json_encode($view));$times[]=(hrtime(true)-$start)/1e6;
        // SELECT/UPDATE/transaction controls plus append INSERT (the double tracks inserts separately).
        $queries=count($wpdb->queries)+count($wpdb->inserts);
        $stateBytes=strlen($wpdb->db->query('SELECT state_json FROM wp_edu_games_typing_runs')->fetchColumn());
        if($incremental)$newBatchBytes=strlen($wpdb->db->query('SELECT events_json FROM wp_edu_games_typing_batches')->fetchColumn());
    }
    $checkpoints[]=['samples'=>$count,'rawKeystrokesPerMinute'=>$rate*60,'elapsedSeconds'=>$age,'checkpointBytes'=>$stateBytes,'newBatchBytes'=>$newBatchBytes,'compactResponseBytes'=>$responseBytes,'sqlStatementsPerSave'=>$queries,'p50Ms'=>percentile($times,.5),'p95Ms'=>percentile($times,.95)];
}
$sessions=[];
foreach([[3,3,300],[3,3,600],[30,3,300],[3,6,300]] as [$count,$rate,$duration]){
    $samples=array_slice($catalog,0,$count);$s=fresh_state($samples,$duration);$from=0;$writes=strlen(wp_json_encode(checkpoint($s)));$readBytes=0;$requests=0;$batchBytes=0;
    $seedBytes=$incremental?strlen(wp_json_encode($samples)):0;$writes+=$seedBytes;
    for($clock=5.5;$clock<$duration+5.5;$clock+=5.5){
        $to=min($duration*$rate,(int)floor(min($clock,$duration)*$rate));
        $readBytes+=strlen(wp_json_encode(checkpoint($s)))+$seedBytes;$events=edits($s,$from,$to,$rate);$from=$to;$requests++;
        // Apply once per saved batch so the new journal holds the full accepted delta.
        $deltaBytes=$incremental?strlen(wp_json_encode($events)):0;$batchBytes+=$deltaBytes;
        $writes+=strlen(wp_json_encode(checkpoint($s)))+$deltaBytes;
    }
    $sessions[]=['samples'=>$count,'rawKeystrokesPerMinute'=>$rate*60,'durationSeconds'=>$duration,'periodicSaves'=>$requests,'logicalJsonWriteBytes'=>$writes,'logicalJsonReadBytes'=>$readBytes,'appendOnlyEventsBytes'=>$batchBytes,'fixedSamplesBytes'=>$seedBytes,'finalCheckpointBytes'=>strlen(wp_json_encode(checkpoint($s))),'metrics'=>Rules::metrics($s,1000+$duration)];
}
echo json_encode(['storage'=>$incremental?'incremental':'1.15.0-inline','conditions'=>'Isolated local SQLite in memory; no WordPress, network, production MySQL, fsync, or 30-client live load. Includes normal input only, no corrections. 5.5-second cadence. Writes count JSON checkpoint+seed+batch payload, exclude SQL/metric/index/binlog overhead.','checkpoints'=>$checkpoints,'sessions'=>$sessions],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
