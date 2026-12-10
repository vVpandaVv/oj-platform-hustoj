<?php
declare(strict_types=1);
// Actual source service/store and public API value objects; only WP/context boundaries are fixture-owned.
function user_can(int $actor,string $cap): bool { return $actor===get_current_user_id() && current_user_can($cap); }
function get_userdata(int $id): object { return (object)['display_name'=>'학생 '.$id]; }
require __DIR__.'/workspace-gradebook.php';

use OjPhysicalComputing\Assessment\{WorkflowSource, Module, Schema};
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

$testUserId=10; $testCapabilities=[$teach=>true];
$deployment=$original;
$sheet=$deployment['data']['sheet'];
$objective=['score'=>50,'passed'=>false,'status'=>'completed'];
$review=Schema::review(['scores'=>['reasoning'=>20]],$sheet,$objective)+['confirmedAt'=>'2026-12-03T10:00:00Z','reviewerId'=>10];
$record=$store->insert('submission',['parent_id'=>$deployment['id'],'group_id'=>7,'teacher_id'=>10,'owner_id'=>20,'state'=>'confirmed'],
    ['project'=>['files'=>['main.ts'=>'basic.showNumber(1)']],'explanation'=>'입력과 출력을 비교했다.','objective'=>$objective,'review'=>$review,'submissionHash'=>Schema::hash(['project'=>['files'=>['main.ts'=>'basic.showNumber(1)']],'explanation'=>'입력과 출력을 비교했다.'])]);
$ctx=['source'=>'oj-physical-computing','evaluation'=>(string)$deployment['id'],'assignment'=>(string)$deployment['id'],'student'=>20];
$reportProject=(new ReflectionMethod(WorkflowSource::class,'reportProject'))->invoke(null,['files'=>['main.ts'=>'basic.showNumber(1)','main.blocks'=>'<xml>exact-blocks</xml>','icons.jres'=>'{"icon":"encoded-media"}']]);
verify($reportProject['files'][0]['text']==='basic.showNumber(1)'&&$reportProject['files'][1]['sha256']===hash('sha256','<xml>exact-blocks</xml>')&&!str_contains(json_encode($reportProject),'encoded-media'),'Report includes code and actual stored-file fingerprints, not encoded resource payloads');
$nativeBefore=$store->get($record['id'],'submission');
$result=WorkflowSource::load(10,$ctx,'read');
verify($result['teacher'] && $result['gradingMode']==='native' && (float)$result['confirmedGrade']['grade']['total']===50.0,'Common documents use exact native 30 execution + 20 teacher points');
verify($result['fixedScores']['execution']['score']===30.0 && $result['fixedScores']['execution']['source']==='engine','Objective engine mapping remains fixed');
verify($result['evidence']['project']===$nativeBefore['data']['project'] && strlen($result['sourceRevision'])===64,'Frozen code and source revision are real');
verify(count($result['metadata']['students'])===50 && $result['metadata']['nextRosterCursor']==='50','Bounded roster carries next cursor');
$next=WorkflowSource::load(10,$ctx+['rosterCursor'=>'50','rosterRevision'=>'r1'],'read');
verify(count($next['metadata']['students'])===11 && $next['metadata']['nextRosterCursor']==='','Next roster page plus selected student');
$zero=WorkflowSource::load(10,array_replace($ctx,['student'=>0]),'read');
verify($zero['confirmedGrade']===null,'Evaluation context never invents a student score');
verify($store->get($record['id'],'submission')===$nativeBefore,'Workflow reads do not write native grades or data');
$testUserId=20; $testCapabilities=[$learn=>true];
$own=WorkflowSource::load(20,$ctx,'read');
verify(!$own['teacher'] && $own['evidence']===[] && $own['confirmedGrade']===null,'Own-publication loader reveals no private teacher score/evidence');
throws(fn()=>WorkflowSource::load(20,array_replace($ctx,['student'=>21]),'read'),DomainException::class,'Other student read denied');
throws(fn()=>WorkflowSource::load(20,$ctx,'output.approve'),DomainException::class,'Student approval denied');
require_once dirname(__DIR__,2).'/_notes/verification/assessment-native-rollout-20261203/labs/workflow-fixture.php';
$actor=static function(int $id)use($teach,$learn):void{$GLOBALS['testUserId']=$id;$GLOBALS['testCapabilities']=[$id===10?$teach:$learn=>true];};
$actor(10);$zeroData=$nativeBefore['data'];$zeroData['objective']['score']=0;$zeroData['review']=Schema::review(['scores'=>['reasoning'=>0]],$sheet,$zeroData['objective'])+['confirmedAt'=>'2026-12-03T10:00:00Z','reviewerId'=>10];
$zeroRecord=$store->update($nativeBefore,'confirmed',$zeroData,0.0);
verify((float)WorkflowSource::load(10,$ctx,'read')['confirmedGrade']['grade']['total']===0.0,'A real native zero remains an official grade for common publication');
$commonWorkflow=labsWorkflowJourney($ctx,10,20,$actor,WorkflowSource::load(...),'verify');
$workflow=$commonWorkflow['workflow'];$gateway=$commonWorkflow['gateway'];$actor(10);$v=$workflow->read(10,$ctx);
$workflow->execute(10,['action'=>'publication.save','context'=>$ctx,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision'],'commandId'=>'archive-roundtrip-publication','payload'=>['fields'=>['score','rubric','feedback','note','report']]]);
$repo=(new ReflectionProperty($workflow,'repository'))->getValue($workflow);$ledger=(new ReflectionProperty($repo,'database'))->getValue($repo);
$ledgerSnapshot=static fn()=>array_map(static fn($table)=>$ledger->rows('SELECT * FROM '.$table.' ORDER BY id'),['assessment_workflow_records','assessment_workflow_history','assessment_workflow_commands']);
$ledgerBefore=$ledgerSnapshot();$sourceBefore=WorkflowSource::load(10,$ctx,'read');$nativeZeroBefore=$store->get($record['id'],'submission');
$actor(20);$publicBefore=$gateway->publishedResult(20,$ctx);$pdfContext=$ctx+['reportRevision'=>$publicBefore['publication']['report']['revision']];$pdfBefore=$gateway->reportSnapshot(20,$pdfContext,'published');
verify((float)$publicBefore['publication']['score']['total']===0.0,'Common published score retains zero rather than treating it as missing');
$resolved=\OjPhysicalComputing\Addon\LearningWorkspace::query(['scope'=>'resolve','actor_id'=>20,'teacher'=>false,'group_ids'=>[7],'ref'=>'physical.deployment:'.$deployment['id'],'limit'=>1,'offset'=>0]);verify(count($resolved)===1,'Active learner resolve works independently of native publication state');
$actor(10);$current=Module::service()->owned($deployment['id'],'deployment');$archived=Module::service()->archiveDeployment($deployment['id'],['revision'=>$current['revision'],'archived'=>true]);
verify(WorkflowSource::load(10,$ctx,'read')['sourceRevision']===$sourceBefore['sourceRevision'],'Archive leaves the common frozen source basis unchanged for teachers');
$actor(20);foreach([fn()=>$gateway->publishedResult(20,$ctx),fn()=>$gateway->publishedResults(20,[$ctx]),fn()=>$gateway->reportSnapshot(20,$pdfContext,'published'),fn()=>WorkflowSource::load(20,$ctx,'read')] as $read) throws($read,Throwable::class,'Archive immediately denies learner common detail, batch and published PDF');
verify(\OjPhysicalComputing\Addon\LearningWorkspace::query(['scope'=>'resolve','actor_id'=>20,'teacher'=>false,'group_ids'=>[7],'ref'=>'physical.deployment:'.$deployment['id'],'limit'=>1,'offset'=>0])===[],'Archived native reference cannot reopen a stored integrated report');
$actor(10);verify($workflow->read(10,$ctx)['outputs']['report']['approved']['body']===$pdfBefore['report']['body'],'Teacher can still read the original approved report while archived');
Module::service()->archiveDeployment($deployment['id'],['revision'=>$archived['revision'],'archived'=>false]);
verify(WorkflowSource::load(10,$ctx,'read')['sourceRevision']===$sourceBefore['sourceRevision']&&$store->get($record['id'],'submission')===$nativeZeroBefore&&$ledgerSnapshot()===$ledgerBefore,'Restore preserves source hash, original zero evidence, and every common ledger/history/command byte');
$actor(20);verify($gateway->publishedResult(20,$ctx)===$publicBefore&&$gateway->reportSnapshot(20,$pdfContext,'published')===$pdfBefore,'Same-ID restore revives exactly the original public zero and published PDF without reapproval');
$actor(10);$v=$workflow->read(10,$ctx);$workflow->execute(10,['action'=>'publication.save','context'=>$ctx,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision'],'commandId'=>'archive-roundtrip-revoke','payload'=>['revoke'=>true]]);
$current=Module::service()->owned($deployment['id'],'deployment');$archived=Module::service()->archiveDeployment($deployment['id'],['revision'=>$current['revision'],'archived'=>true]);Module::service()->archiveDeployment($deployment['id'],['revision'=>$archived['revision'],'archived'=>false]);$actor(20);verify($gateway->publishedResult(20,$ctx)['publication']===null,'Restoring an unpublished assessment never publishes its documents');
$actor(20);$callsBefore=count($school->calls);
$commonWorkflow['gateway']->publishedResults(20,array_fill(0,40,$ctx));
$deltaCalls=array_slice($school->calls,$callsBefore);
verify(count(array_filter($deltaCalls,static fn($c)=>$c==='participate group:7'))===1,'Forty assessments in one group recheck live participation once');
$school->denied=['participate group:7'];
throws(fn()=>$commonWorkflow['gateway']->publishedResults(20,[$ctx]),Throwable::class,'Stale learning list cannot bypass live participation revocation');
$school->denied=[];$actor(10);
$testUserId=10;$testCapabilities=[$teach=>true];$school->denied=['evaluate group:7'];
throws(fn()=>WorkflowSource::load(10,$ctx,'read'),DomainException::class,'Current context revocation closes common documents');
echo "Physical assessment workflow source passed.\n";
