<?php
declare(strict_types=1);
// Real core service/repository/gateway with a private SQLite database and explicit
// deterministic AI boundary. No live AI, WordPress HTTP, or production student data.
$core=dirname(__DIR__,3).'/oj-integration-rebuild/oj-platform';
require_once $core.'/src/Kernel/Autoloader.php';
CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
foreach(['src/Shared/Assessment/RubricGrading.php','modules/PlatformDb/Contract/ApplicationDatabase.php',
'modules/AssessmentWorkflow/Contract/WorkflowRepository.php','modules/AssessmentWorkflow/Contract/CommandLeaseRepository.php',
'modules/AssessmentWorkflow/Contract/BatchWorkflowRepository.php','modules/AssessmentWorkflow/Application/SourceRegistry.php',
'modules/AssessmentWorkflow/Application/WorkflowService.php','modules/AssessmentWorkflow/Infrastructure/WordPress/WordPressWorkflowRepository.php',
'src/AddonApi/V1/AddonAssessmentWorkflowGatewayV1.php','src/Kernel/Addon/AddonAssessmentWorkflowGateway.php'] as $file)require_once $core.'/'.$file;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\{SourceRegistry,WorkflowService};
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Infrastructure\WordPress\WordPressWorkflowRepository;
use CodingPanda\OjPlatform\Kernel\Addon\AddonAssessmentWorkflowGateway;
final class EssayWorkflowSqliteDatabase implements ApplicationDatabase {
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

function essayWorkflowJourney(array $ctx,int $teacher,int $student,callable $actor,callable $loader,callable $check,bool $aiAllowed=true): array {
    $sql=new EssayWorkflowSqliteDatabase(':memory:');$sql->schema();
    $repo=new WordPressWorkflowRepository($sql);$registry=new SourceRegistry();$batchCalls=0;
    $registry->register($ctx['source'],function($a,$c,$op)use($loader,&$batchCalls){if($op==='publication.read.batch')++$batchCalls;return $loader($a,$c,$op);});
    $ai=new class {
        public function destination(string $task):array{return ['task_key'=>$task,'provider_key'=>'local-test','model_key'=>'fixture','profile_fingerprint'=>str_repeat('a',64),'profile_key'=>'test-only','routing_revision'=>1,'role'=>'primary'];}
        public function routing(string $task,array $context):array{return $this->destination($task);}
        public function generate(string $task,array $source,?callable $authorize=null):array{if($authorize&&$authorize($this->destination($task))!==true)throw new DomainException('Test destination rejected',403);return ['output'=>$task==='assessment_feedback'?['feedback'=>'제출 근거 피드백','strengths'=>'확인한 강점','next'=>'다음 학습','overall'=>'종합']:['body'=>'확정된 원본 근거에 따른 문서 초안','basis'=>'원본 제출과 확정 루브릭'],'engine'=>'deterministic-test-boundary','approved'=>false];}
    };
    $workflow=new WorkflowService($repo,$registry,$ai,static fn()=>'2026-12-03T10:00:00Z');$gateway=new AddonAssessmentWorkflowGateway($ctx['source'],$workflow,['script'=>'/workflow.js','style'=>'/workflow.css','pdfScript'=>'/report-pdf.js']);$n=0;
    $actor($teacher);$initial=$workflow->read($teacher,$ctx);$native=$initial['confirmedGrade'];
    $check($initial['source']['gradingMode']==='native' && is_numeric($native['grade']['total']??null),'Native official grade is present without a common regrade');
    $send=function($action,$payload=[])use($workflow,$teacher,$ctx,$ai,$aiAllowed,&$n){if($action==='output.generate'&&!$aiAllowed){$action='output.save';$payload['body']='교사가 원래 확정 점수와 수업 관찰로 직접 작성한 문서';}if($action==='output.generate')$payload['aiConsent']=['approved'=>true,'contexts'=>[$ctx],'destinations'=>[$ai->destination('assessment_'.$payload['kind'])]];$v=$workflow->read($teacher,$ctx);return $workflow->execute($teacher,['action'=>$action,'context'=>$ctx,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision'],'commandId'=>'labs-native-command-'.(++$n),'payload'=>$payload]);};
    foreach(['grade.confirm','rubric.save'] as $action){$denied=false;try{$send($action);}catch(DomainException $e){$denied=$e->getCode()===409;}$check($denied,'Common '.$action.' cannot overwrite native grade');}
    $destination=$ai->destination('assessment_report');$consent=['approved'=>true,'destinations'=>[$destination],'contexts'=>[$ctx]];
    $trusted=$loader($teacher,$ctx+['aiConsent'=>$consent],'read');
    if($aiAllowed){$check(($trusted['authorizeAi'])($destination)===true,'Native send-time authorizer accepts the exact consented destination and current source');}else{$blocked=false;try{($trusted['authorizeAi'])($destination);}catch(DomainException){$blocked=true;}$check($blocked,'ML source rechecks verified-submission eligibility even after consent');}
    $changed=$destination;$changed['model_key']='other';$denied=false;try{($trusted['authorizeAi'])($changed);}catch(DomainException){$denied=true;}$check($denied,'Changed provider/model destination requires new consent');
    $trusted=$loader($teacher,$ctx,'read');$denied=false;try{($trusted['authorizeAi'])($destination);}catch(DomainException){$denied=true;}$check($denied,'Native send-time authorizer rejects missing consent');
    $nativeDraft=$send('grade.save',['mode'=>'teacher','items'=>[]]);
    $check(isset($nativeDraft['gradeDraft']) && $nativeDraft['confirmedGrade']==$native && empty($nativeDraft['outputs']),'Native common grade.save stores only a draft without confirming scores or approving documents');
    // Report and note precede feedback: there is no forced generation chain.
    foreach(['report','note'] as $kind){$v=$send('output.generate',['kind'=>$kind]);$check(isset($v['outputs'][$kind]['draft'])&&!isset($v['outputs'][$kind]['approved']),$kind.' generation is an unapproved independent draft');$v=$send('output.approve',['kind'=>$kind,'outputRevision'=>$v['outputs'][$kind]['draft']['revision']]);$check(isset($v['outputs'][$kind]['approved']),$kind.' approves its exact draft revision');}
    $v=$workflow->read($teacher,$ctx);$item=['context'=>$ctx,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision']];
    if($aiAllowed){
        $item['payload']=['aiConsent'=>['approved'=>true,'contexts'=>[$ctx],'destinations'=>[$ai->destination('assessment_feedback')]]];$other=$item;$other['context']['student']=999999;
        $bulk=$workflow->execute($teacher,['action'=>'bulk','commandId'=>'labs-feedback-bulk-1','payload'=>['action'=>'output.generate','kind'=>'feedback','items'=>[$item,$other,$item]]]);
        $check($bulk['success']===1 && $bulk['failed']===1 && $bulk['skipped']===1,'Bulk generation preserves partial success, failure and duplicate skip');
    }else{
        $blocked=false;try{$v=$workflow->read($teacher,$ctx);$workflow->execute($teacher,['action'=>'output.generate','context'=>$ctx,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision'],'commandId'=>'manual-no-artifact-ai','payload'=>['kind'=>'feedback']]);}catch(DomainException $error){$blocked=true;}$check($blocked,'Native ML eligibility rejects AI when there is no verified submission');
        $send('output.save',['kind'=>'feedback','body'=>'교사가 실제 확정 점수와 수업 관찰로 작성한 피드백']);
    }
    $v=$workflow->read($teacher,$ctx);$item['expectedRevision']=$v['revision'];$item['payload']=['outputRevision'=>$v['outputs']['feedback']['draft']['revision']];
    $bulk=$workflow->execute($teacher,['action'=>'bulk','commandId'=>'labs-feedback-bulk-approve','payload'=>['action'=>'output.approve','kind'=>'feedback','items'=>[$item]]]);$check($bulk['success']===1,'Bulk approval uses the same exact per-student revision checks');
    $send('publication.save',['fields'=>['report']]);$actor($student);$own=$gateway->publishedResult($student,$ctx);
    $check($own['publicationManaged'] && isset($own['publication']['report'])&&!isset($own['publication']['score']) && !isset($own['source']) && !isset($own['confirmedGrade']),'Student report-only publication omits private score and source');
    $before=$batchCalls;$batch=$gateway->publishedResults($student,array_fill(0,40,$ctx));$check(count($batch)===40 && $batchCalls===$before+1,'Forty same-scope contexts authorize through one batch callback');
    $actor($teacher);$send('publication.save',['fields'=>['score','rubric','feedback','note','report']]);$actor($student);$published=$gateway->publishedResult($student,$ctx);
    $check((float)$published['publication']['score']['total']===(float)$native['grade']['total'],'Published total is the exact native official total');
    $publicPdf=$gateway->reportSnapshot($student,$ctx+['reportRevision'=>$published['publication']['report']['revision']],'published');
    $check($publicPdf['version']==='published' && $publicPdf['report']['body']===$published['publication']['report']['body'],'Student PDF uses the exact selected published document');
    $badRevision=false;try{$gateway->reportSnapshot($student,$ctx+['reportRevision'=>-1],'published');}catch(DomainException $error){$badRevision=$error->getCode()===409;}$check($badRevision,'Student PDF rejects a changed report revision');

    $actor($teacher);$send('publication.save',['revoke'=>true]);$actor($student);$revoked=$gateway->publishedResult($student,$ctx);$batch=$gateway->publishedResults($student,[$ctx]);
    $check($revoked['publicationManaged'] && $revoked['publication']===null && !$revoked['published'] && $batch[0]['publicationManaged'] && $batch[0]['publication']===null,'Managed revocation is authoritative in detail and batch');
    $blockedPdf=false;try{$gateway->reportSnapshot($student,$ctx,'published');}catch(DomainException $error){$blockedPdf=in_array($error->getCode(),[403,404,409],true);}$check($blockedPdf,'Revocation immediately rejects direct student PDF download');
    $foreign=false;try{$gateway->publishedResults($student,[array_replace($ctx,['student'=>$student+1])]);}catch(DomainException){$foreign=true;}$check($foreign,'Batch rejects another student');
    $actor($teacher);$after=$workflow->read($teacher,$ctx);$check($after['confirmedGrade']==$native,'Document lifecycle does not alter the original native grade');
    return ['gateway'=>$gateway,'workflow'=>$workflow,'context'=>$ctx];
}
