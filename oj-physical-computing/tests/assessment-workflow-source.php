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
$commonWorkflow=labsWorkflowJourney($ctx,10,20,$actor,WorkflowSource::load(...),'verify');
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
