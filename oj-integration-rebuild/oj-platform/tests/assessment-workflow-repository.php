<?php
declare(strict_types=1);
/** Real repository + two PHP processes + SQLite ApplicationDatabase contract fixture. */
$base=dirname(__DIR__);
require $base.'/modules/PlatformDb/Contract/ApplicationDatabase.php';
require $base.'/modules/AssessmentWorkflow/Contract/WorkflowRepository.php';
require $base.'/modules/AssessmentWorkflow/Contract/CommandLeaseRepository.php';
require $base.'/modules/AssessmentWorkflow/Contract/BatchWorkflowRepository.php';
require $base.'/modules/AssessmentWorkflow/Infrastructure/WordPress/WordPressWorkflowRepository.php';
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress\WordPressWorkflowRepository;

final class WorkflowSqliteDatabase implements ApplicationDatabase {
    private PDO $pdo;private bool $transaction=false;
    public function __construct(string $path){$this->pdo=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$this->pdo->exec('PRAGMA busy_timeout=5000');}
    private function query(string $sql,array $values=[]):PDOStatement{$sql=str_replace(' FOR UPDATE','',$sql);$sql=preg_replace('/%[dsf]/','?',$sql);$q=$this->pdo->prepare($sql);$q->execute($values);return $q;}
    public function row(string $sql,array $values=[]):?array{$row=$this->query($sql,$values)->fetch(PDO::FETCH_ASSOC);return $row===false?null:$row;}
    public function rows(string $sql,array $values=[]):array{return $this->query($sql,$values)->fetchAll(PDO::FETCH_ASSOC);}
    public function value(string $sql,array $values=[]):mixed{return $this->query($sql,$values)->fetchColumn();}
    public function insert(string $table,array $data,array $formats=[]):int{$keys=array_keys($data);$this->query('INSERT INTO '.$table.' ('.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys),'?')).')',array_values($data));return(int)$this->pdo->lastInsertId();}
    public function update(string $table,array $data,array $where,array $formats=[],array $whereFormats=[]):int{return $this->query('UPDATE '.$table.' SET '.implode(',',array_map(static fn($k)=>$k.'=?',array_keys($data))).' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),[...array_values($data),...array_values($where)])->rowCount();}
    public function delete(string $table,array $where,array $whereFormats=[]):int{return $this->query('DELETE FROM '.$table.' WHERE '.implode(' AND ',array_map(static fn($k)=>$k.'=?',array_keys($where))),array_values($where))->rowCount();}
    public function beginTransaction():void{$this->pdo->exec('BEGIN IMMEDIATE');$this->transaction=true;}
    public function commit():void{if($this->transaction){$this->pdo->exec('COMMIT');$this->transaction=false;}}
    public function rollBack():void{if($this->transaction){$this->pdo->exec('ROLLBACK');$this->transaction=false;}}
    public function schema():void{
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS assessment_workflow_records(id INTEGER PRIMARY KEY AUTOINCREMENT,context_key TEXT NOT NULL UNIQUE,source_id TEXT,evaluation_id TEXT,assignment_id TEXT,student_id INTEGER,revision INTEGER,state_json TEXT,updated_at TEXT)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS assessment_workflow_history(id INTEGER PRIMARY KEY AUTOINCREMENT,context_key TEXT,revision INTEGER,actor_id INTEGER,event_json TEXT,state_json TEXT,created_at TEXT,UNIQUE(context_key,revision))');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS assessment_workflow_commands(id INTEGER PRIMARY KEY AUTOINCREMENT,context_key TEXT,actor_id INTEGER,command_id TEXT,request_hash TEXT,result_json TEXT,status TEXT DEFAULT "complete",lease_until TEXT,created_at TEXT,UNIQUE(context_key,actor_id,command_id))');
    }
}
if(($argv[1]??'')==='worker'){
    $db=new WorkflowSqliteDatabase($argv[2]);$repo=new WordPressWorkflowRepository($db);$key=str_repeat($argv[3]==='reserve'?'b':'a',64);
    try{if($argv[3]==='reserve'){$repo->acquire($key,10,'same-ai-command',str_repeat('c',64));file_put_contents($argv[2].'.invoked',"provider-call\n",FILE_APPEND|LOCK_EX);$result=['status'=>'acquired'];}
        else{$next=['context'=>['source'=>'fixture','evaluation'=>'1','assignment'=>'1','student'=>20],'revision'=>1,'marker'=>$argv[4]];$repo->commit($key,0,$next,['action'=>'grade.save'],10,'first-command-'.$argv[4],hash('sha256',$argv[4]));$result=['status'=>'saved'];}
    }catch(Throwable $error){$result=['status'=>'rejected','code'=>$error->getCode()];}echo json_encode($result);exit;
}
$workspace=$base;while(!is_dir($workspace.'/_release-kit')&&dirname($workspace)!==$workspace){$workspace=dirname($workspace);}
if(!is_dir($workspace.'/_release-kit')){throw new RuntimeException('Test workspace root unavailable.');}
$directory=$workspace.'/_notes/tmp/ui-rebuild-20261203';if(!is_dir($directory))mkdir($directory,0777,true);
$path=$directory.'/workflow-repository-'.bin2hex(random_bytes(6)).'.sqlite';$db=new WorkflowSqliteDatabase($path);$db->schema();$repo=new WordPressWorkflowRepository($db);$checks=0;
function expect(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);++$checks;}
function race(string $path,string $mode):array{
    $processes=[];foreach(['A','B'] as $marker){$pipes=[];$process=proc_open([PHP_BINARY,'-d','extension=pdo_sqlite',__FILE__,'worker',$path,$mode,$marker],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$processes[]=[$process,$pipes];}
    $results=[];foreach($processes as [$process,$pipes]){$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);if($exit!==0)throw new RuntimeException($stderr);$results[]=json_decode($stdout,true,32,JSON_THROW_ON_ERROR);}return $results;
}
$first=race($path,'first');expect(count(array_filter($first,static fn($r)=>$r['status']==='saved'))===1,'Only one concurrent first insert succeeds.');
expect((int)$db->value('SELECT COUNT(*) FROM assessment_workflow_records')===1,'One authoritative record.');
expect((int)$db->value('SELECT COUNT(*) FROM assessment_workflow_history')===1,'A rejected CAS appends no history.');
$key=str_repeat('a',64);$state=$repo->load($key);$next=$state;$next['revision']=2;$repo->commit($key,1,$next,['action'=>'grade.confirm'],10,'second-command',str_repeat('d',64));
expect($repo->replay($key,10,'second-command',str_repeat('d',64))===$next,'Idempotent replay returns the saved result.');
try{$repo->commit($key,1,$next,['action'=>'grade.confirm'],10,'stale-command',str_repeat('e',64));throw new RuntimeException('Missing CAS rejection.');}catch(DomainException $e){expect($e->getCode()===409,'Concurrent update rejects stale revision.');}
$reserved=race($path,'reserve');expect(count(array_filter($reserved,static fn($r)=>$r['status']==='acquired'))===1,'One of two identical AI invocations reserves the provider call.');
expect(count(file($path.'.invoked'))===1,'Provider invocation counter stays at one.');
$aiKey=str_repeat('b',64);$repo->fail($aiKey,10,'same-ai-command',str_repeat('c',64),true);
expect($db->value('SELECT status FROM assessment_workflow_commands WHERE command_id=%s',['same-ai-command'])==='uncertain','Uncertain transport state is durable.');
try{$repo->acquire($aiKey,10,'same-ai-command',str_repeat('c',64));throw new RuntimeException('Uncertain call repeated.');}catch(DomainException $e){expect($e->getCode()===409,'An uncertain provider call is not automatically repeated.');}
$repo->acquire($aiKey,10,'known-failure',str_repeat('f',64));$repo->fail($aiKey,10,'known-failure',str_repeat('f',64),false);expect($repo->acquire($aiKey,10,'known-failure',str_repeat('f',64))===null,'A failure before provider invocation can retry the same request.');
$record=['context'=>['source'=>'fixture','evaluation'=>'2','assignment'=>'2','student'=>21],'revision'=>1];$repo->commit($aiKey,0,$record,['action'=>'grade.ai'],10,'known-failure',str_repeat('f',64));
expect($repo->replay($aiKey,10,'known-failure',str_repeat('f',64))===$record,'Reservation, result and history complete together.');
expect((int)$db->value('SELECT COUNT(*) FROM assessment_workflow_history WHERE context_key=%s',[$aiKey])===1,'One completed AI history event.');
echo json_encode(['passed'=>true,'checks'=>$checks,'concurrentFirstInsert'=>$first,'concurrentReservation'=>$reserved,
    'limits'=>'Actual repository under a SQLite ApplicationDatabase fixture with serialized write transactions. MySQL/InnoDB execution and a real AI provider were not run.'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
