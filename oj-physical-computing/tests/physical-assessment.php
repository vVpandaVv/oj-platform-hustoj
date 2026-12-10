<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/lib/SqliteWpdb.php';
use OjPhysicalComputing\Assessment\{Store,Service,Schema};
require_once __DIR__.'/lib/AssessmentActors.php';
use OjPhysicalComputing\Storage\WpdbRepository;
$db=new SqliteWpdb();$store=new Store($db);$records=new WpdbRepository($db);$runner=new PcRunner();$teacher=new PcActor(10,true);$student=new PcActor(20);$t=new Service($store,$teacher,$records,$runner);$s=new Service($store,$student,$records,$runner);
$sheet=['exercise'=>fixtureExercise(),'rubric'=>[['id'=>'execution','label'=>'동작 검사','description'=>'실제 실행','maxScore'=>60,'type'=>'execution'],['id'=>'reasoning','label'=>'원리 설명','maxScore'=>40,'type'=>'teacher']]];
$incomplete=$sheet;$incomplete['exercise']['scenarios']=[];$draft=$t->save(['sheet'=>$incomplete]);verify($draft['state']==='draft','Incomplete task can be saved as a private draft');throws(fn()=>$t->validate($draft['id'],['revision'=>1]),InvalidArgumentException::class,'Strict validation rejects a draft without grading conditions');
$saved=$t->save(['sheet'=>$sheet]);verify($saved['state']==='draft','New sheet is private draft');
throws(fn()=>$s->save(['sheet'=>$sheet]),DomainException::class,'Student cannot create assessment');
throws(fn()=>$t->distribute($saved['id'],['revision'=>1,'groupId'=>5,'confirmed'=>true]),DomainException::class,'Cannot distribute unvalidated sheet');
$validated=$t->validate($saved['id'],['revision'=>1]);verify($validated['state']==='validated','Structural validation persists a content-bound state');
throws(fn()=>$t->distribute($saved['id'],['revision'=>1,'groupId'=>5,'confirmed'=>true]),DomainException::class,'Stale validation revision rejected');
try{$t->distribute($saved['id'],['revision'=>2,'classId'=>7,'confirmed'=>true]);throw new RuntimeException('Expected class target rejection');}catch(\OjPhysicalComputing\Support\OperationError $e){verify($e->errorCode==='group_required'&&$e->httpStatus===422&&str_contains($e->getMessage(),'그룹에만 배포'),'Server rejects a class (수업) target with a clear Korean message');}
throws(fn()=>$t->distribute($saved['id'],['revision'=>2,'classId'=>7,'groupId'=>5,'confirmed'=>true]),DomainException::class,'A class target cannot ride along with a group target');
throws(fn()=>$t->distribute($saved['id'],['revision'=>2,'groupId'=>6,'confirmed'=>true]),DomainException::class,'Teacher cannot distribute to a group they do not manage');
$intent=['revision'=>2,'groupId'=>5,'confirmed'=>true,'confirmationKey'=>str_repeat('a',32)];
$deployment=$t->distribute($saved['id'],$intent);verify($deployment['group_id']===5&&$deployment['class_id']===0,'New deployment targets the selected group only');
verify($t->distribute($saved['id'],$intent)['id']===$deployment['id'],'Retry reopens the same confirmed delivery');
$public=$s->deployment($deployment['id']);verify(count($public['data']['sheet']['exercise']['scenarios'])===1&&!isset($public['data']['sheet']['referenceProject']),'Private tests and reference never reach student deployment');
$edited=$sheet;$edited['exercise']['description']='원본 수정';$changed=$t->save(['id'=>$saved['id'],'revision'=>2,'sheet'=>$edited]);verify($changed['state']==='draft','Edit invalidates validation');verify($s->deployment($deployment['id'])['data']['sheet']['exercise']['description']!==$changed['data']['exercise']['description'],'Distributed sheet is immutable snapshot');
$input=['project'=>fixtureProject(),'explanation'=>'센서 입력을 비교해서 LED를 제어했습니다.','submissionKey'=>'test-submission-0001'];$submitted=$s->submit($deployment['id'],$input);verify($submitted['score']===null&&!isset($submitted['data']['objective'],$submitted['data']['review']),'No score or feedback before release');
$again=$s->submit($deployment['id'],$input);verify($again['id']===$submitted['id']&&$runner->runs===1,'Network retry is idempotent and does not regrade');
throws(fn()=>$s->submit($deployment['id'],array_replace($input,['explanation'=>'다른 내용'])),DomainException::class,'Idempotency key cannot replace content');
$id=$submitted['id'];$private=$t->submission($id,true);verify($private['data']['objective']['scenarios']===[['name'=>'공개 예제','passed'=>true]],'Grading UI receives only public scenario labels and outcomes');
throws(fn()=>$t->release($id,['revision'=>1,'confirmed'=>true]),DomainException::class,'AI/automatic result cannot be released without teacher confirmation');
$confirmed=$t->review($id,['revision'=>1,'scores'=>['execution'=>0,'reasoning'=>35],'feedback'=>'조건 비교를 잘 설명했습니다. 경계값도 테스트해 보세요.']);verify($confirmed['score']===95.0,'Objective criterion cannot be overwritten by client or AI score');
$list=$s->submissions($deployment['id'],false);verify($list['items'][0]['score']===null&&$list['items'][0]['state']==='submitted','Unreleased list summaries are redacted');
$released=$t->release($id,['revision'=>2,'confirmed'=>true]);$visible=$s->submission($id,false);verify($visible['score']===95.0&&isset($visible['data']['review'])&&!isset($visible['data']['objective']['scenarios'][1]['assertions']),'Explicit release exposes feedback, redacts private test details');
throws(fn()=>$t->review($id,['revision'=>1,'scores'=>['reasoning'=>1],'feedback'=>'stale']),DomainException::class,'Concurrent stale feedback cannot overwrite released revision');
$corrected=$t->review($id,['revision'=>3,'scores'=>['reasoning'=>30],'feedback'=>'수정한 피드백']);verify($corrected['score']===90.0&&$s->submission($id,false)['score']===95.0&&$s->submissions($deployment['id'],false)['items'][0]['score']===95.0,'Re-review preserves previous public detail and indexed score');
$scope=$t->owned($deployment['id'],'deployment',false);$db->queries=[];
$receipts=$store->receipts($scope,0,20);$receipt=$store->receipt($scope,$id);$latest=$store->latestForRoster($deployment['id'],[20],$scope);
verify(array_keys($receipts['items'][0])===['id','owner_id','created_at'] && array_keys($latest[20])===['id','owner_id','created_at'],'Status lists project timestamps and identities only');
verify(array_keys($receipt)===['id','board','created_at','data'] && array_keys($receipt['data'])===['project','explanation','objective']
    && $receipt['data']['objective']===['scenarios'=>[['name'=>'공개 예제','passed'=>true]]]
    && $receipt['data']['explanation']===$input['explanation'] && $receipt['data']['project']['files']===$input['project']['files'],'Read-only detail returns the real explanation, code and public checks');
verify(!preg_match('/review|score|SELECT \*/i',implode(' ',$db->queries)) && !str_contains(json_encode($receipt,JSON_UNESCAPED_UNICODE),'수정한 피드백'),'Neither current nor previously public grades are fetched by the submissions projection');
throws(fn()=>$store->receipt(array_replace($scope,['id'=>$scope['id']+1]),$id),DomainException::class,'Cannot open evidence through another deployment');
verify($s->submission($id,false)['data']['review']['feedback']===$confirmed['data']['review']['feedback'],'Revised feedback stays private');
$republished=$t->release($id,['revision'=>4,'confirmed'=>true]);verify($s->submission($id,false)['score']===90.0&&$republished['data']['review']['feedback']==='수정한 피드백','Explicit republication replaces public score and feedback');
$student->groupMember=false;throws(fn()=>$s->submission($id,false),DomainException::class,'Revoked group membership denies existing results');$student->groupMember=true;
$student->member=false;verify($s->submission($id,false)['id']===$id,'Group-targeted results do not depend on class (수업) membership');$student->member=true;
$other=new Service($store,new PcActor(11,true),$records,$runner);throws(fn()=>$other->submission($id,true),DomainException::class,'Other teacher cannot read code or feedback');
$runner->after=function()use($t,$deployment){$t->close($deployment['id'],['revision'=>1]);};throws(fn()=>$s->submit($deployment['id'],array_replace($input,['submissionKey'=>'test-submission-0002'])),DomainException::class,'Concurrent close blocks submission persistence after execution');$runner->after=null;
verify(count($s->deployments(false)['items'])===1,'Closed assessments remain available for released feedback');
$beforeArchive=$store->get($deployment['id'],'deployment');$submissionBeforeArchive=$store->get($id,'submission');
$archived=$t->archiveDeployment($deployment['id'],['revision'=>$beforeArchive['revision'],'archived'=>true,'_lifecycleRevisionOffset'=>-100]);
verify($archived['state']==='archived'&&$archived['revision']===$beforeArchive['revision']+1&&Service::contentRevision($store->get($deployment['id'],'deployment'))===$beforeArchive['revision'],'Archiving advances CAS without changing the original content revision');
verify(!isset($archived['data']['_lifecycleRevisionOffset'])&&!in_array($deployment['id'],array_column($s->deployments(false)['items'],'id'),true),'Protected lifecycle metadata is not projected and archived assessment leaves the learner list');
foreach([fn()=>$s->deployment($deployment['id']),fn()=>$s->submissions($deployment['id'],false),fn()=>$s->submission($id,false),fn()=>$s->compile($deployment['id'],['project'=>fixtureProject()]),fn()=>$s->submit($deployment['id'],$input),fn()=>$s->startParticipation($deployment['id'])] as $attempt) throws($attempt,DomainException::class,'Archived assessment denies every direct learner evidence and work entry');
verify($t->submission($id,true)['id']===$id&&$store->get($id,'submission')===$submissionBeforeArchive,'Teacher keeps original evidence, review and publication while archived');
throws(fn()=>$t->close($deployment['id'],['revision'=>$archived['revision']]),DomainException::class,'Closing cannot restore an archived deployment');
throws(fn()=>$t->archiveDeployment($deployment['id'],['revision'=>$beforeArchive['revision'],'archived'=>false]),DomainException::class,'Stale restore is rejected');
throws(fn()=>$other->archiveDeployment($deployment['id'],['revision'=>$archived['revision'],'archived'=>false]),DomainException::class,'Foreign teacher cannot restore the deployment');
throws(fn()=>$s->archiveDeployment($deployment['id'],['revision'=>$archived['revision'],'archived'=>false]),DomainException::class,'Student cannot restore the deployment');
throws(fn()=>$t->archiveDeployment($deployment['id'],['revision'=>$archived['revision'],'archived'=>'false']),InvalidArgumentException::class,'Restore requires an actual boolean');
$restored=$t->archiveDeployment($deployment['id'],['revision'=>$archived['revision'],'archived'=>false,'_archivePreviousState'=>'open','_lifecycleRevisionOffset'=>0]);
verify($restored['id']===$deployment['id']&&$restored['state']==='closed'&&Service::contentRevision($store->get($deployment['id'],'deployment'))===$beforeArchive['revision'],'Same-ID restore keeps the original closed deadline and cannot forge the protected basis');
verify($s->submission($id,false)['score']===90.0&&$store->get($id,'submission')===$submissionBeforeArchive,'Restore exposes exactly the original released score and leaves submission storage untouched');
$idempotent=$t->archiveDeployment($deployment['id'],['revision'=>$restored['revision'],'archived'=>false]);verify($idempotent['revision']===$restored['revision'],'Repeated same-state restore does not advance CAS');
foreach([-1,$restored['revision'],PHP_INT_MAX] as $invalidOffset) throws(fn()=>Service::contentRevision(array_replace($store->get($deployment['id'],'deployment'),['data'=>['_lifecycleRevisionOffset'=>$invalidOffset]])),DomainException::class,'Forged lifecycle offset fails closed');
$t->archive($changed['id'],['revision'=>$changed['revision'],'archived'=>true]);verify($s->deployment($deployment['id'])['state']==='closed','Archiving the independent source sheet never hides an existing deployment copy');
$legacy=$store->insert('deployment',['owner_id'=>10,'teacher_id'=>10,'parent_id'=>$saved['id'],'class_id'=>7,'title'=>'이전 수업 평가','board'=>'microbit','state'=>'open'],['sheet'=>$deployment['data']['sheet'],'sheetRevision'=>2]);
verify($legacy['group_id']===0&&$legacy['class_id']===7,'A deployment made before groups keeps its class target');
verify(array_column($s->deployments(false)['items'],'id')===[$legacy['id'],$deployment['id']],'Student list merges group deployments with old class-targeted deployments');
$student->groupMember=false;verify(array_column($s->deployments(false)['items'],'id')===[$legacy['id']],'Old class-targeted deployment stays visible through class membership');$student->groupMember=true;
$legacySubmitted=$s->submit($legacy['id'],array_replace($input,['submissionKey'=>'test-submission-legacy1']));verify($legacySubmitted['id']>0&&$t->submission($legacySubmitted['id'],true)['class_id']===7,'Students keep submitting to an old class-targeted deployment and teachers keep reviewing it');
verify($t->deployment($legacy['id'],true)['class_id']===7&&count($t->submissions($legacy['id'],true)['items'])===1,'Teacher keeps viewing old class-targeted deployments and their results');
$student->member=false;throws(fn()=>$s->deployment($legacy['id']),DomainException::class,'Old class-targeted deployment still checks class membership');$student->member=true;
$teacher->member=false;throws(fn()=>$t->deployment($legacy['id'],true),DomainException::class,'Old class-targeted deployment still checks class management');verify($t->deployment($deployment['id'],true)['id']===$deployment['id'],'Group deployment management does not depend on class management');$teacher->member=true;
$db->queries=[];$page=$t->submissions($deployment['id'],true);verify(count($db->queries)===2&&!preg_grep('/SELECT .*data_json|COUNT\(\*\)|OFFSET/i',[$db->queries[1]]),'Results list is one bounded summary query after one authorized deployment detail');
$uno=\OjPhysicalComputing\Domain\ArduinoProject::blank('Uno');$e=fixtureExercise();$e['board']='arduino-uno';$e['starterProject']=$uno;$e['connections'][0]['pin']=14;$e['connections'][1]['pin']=13;foreach($e['scenarios'] as &$scenario){$scenario['inputs'][0]['pin']=14;$scenario['assertions'][0]['pin']=13;}unset($scenario);
$normal=\OjPhysicalComputing\Domain\ExerciseSchema::normalize($e);verify($normal['board']==='arduino-uno','Uno analog pin and project accepted');throws(fn()=>\OjPhysicalComputing\Domain\BoardProfile::assertProject(fixtureProject(),'arduino-uno'),InvalidArgumentException::class,'Cross-board project rejected');
$pcTeacherAllowed=true;function user_can(int $id,string $cap):bool{return $id===10&&$GLOBALS['pcTeacherAllowed'];}
$runtime=new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1 {
    use \PcCompatiblePublicationRuntime;
 public bool $allowed=true;public array $types=[];
 public function snapshot():\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1{return new \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1('oj-physical-computing',OJ_PHYSICAL_COMPUTING_VERSION,'>=2.17','2.17.1','^1.16','1.16.0','accepted','','catalog',[],str_repeat('a',32));}
 public function aiTasks():\CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1{throw new RuntimeException('unused');}
 public function contexts():\CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1{return new class($this) implements \CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1 {
  public function __construct(private object $runtime){}
  public function listTeachingContexts(\CodingPanda\OjPlatform\AddonApi\V1\AddonTeachingContextQueryV1 $query):\CodingPanda\OjPlatform\AddonApi\V1\AddonContextPageV1{throw new RuntimeException('unused');}
  public function snapshot(\CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotRequestV1 $query):\CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotResultV1{throw new RuntimeException('unused');}
  public function authorize(\CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1 $request):\CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessDecisionV1{$this->runtime->types[]=$request->contextId();$snapshot=$this->runtime->allowed?new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotV1($request->contextType(),$request->contextId(),'대상','active','rev','owner',['enabled'=>true]):null;return new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessDecisionV1($this->runtime->allowed,'',$snapshot,str_repeat('a',32));}
 };}
};
\OjPhysicalComputing\Core\Plugin::connect($runtime);$source=new \OjPhysicalComputing\Assessment\AiSource($store);
require_once dirname(__DIR__,2).'/oj-ai-dashboard/src/ExternalAssessment/Assessment_Profile.php';require_once dirname(__DIR__,2).'/oj-ai-dashboard/src/ExternalAssessment/Common_Assessment_Profile.php';
$sheetId='sheet:'.$changed['id'].':'.$changed['revision'];
throws(fn()=>$source->snapshot($sheetId,10),DomainException::class,'Legacy student assessment gateway must not expose teacher sheet snapshots, even at the current revision.');
$answerId='submission:'.$id.':1';$answerEvidence=$source->snapshot($answerId,10);
verify(\OJAI\Dashboard\ExternalAssessment\Common_Assessment_Profile::snapshot($answerEvidence,$answerId)['source_sha256']===$answerEvidence['source_sha256'],'Real common AI gateway contract accepts code, explanation and actual execution evidence');
verify($answerEvidence['source_id']===$answerId,'Student evidence remains bound to the submission.');
verify(!str_contains(json_encode($answerEvidence),'test-submission-0001')&&!str_contains(json_encode($answerEvidence),'비밀 입력 901'),'AI student evidence excludes retry keys and hidden test conditions');
$pcTeacherAllowed=false;throws(fn()=>$source->snapshot($answerId,10),DomainException::class,'Asynchronous AI rechecks teacher capability');$pcTeacherAllowed=true;
verify(in_array('group:5',$runtime->types,true)&&!in_array('class:7',$runtime->types,true),'AI evidence for a group deployment rechecks group management, not a class');
$runtime->allowed=false;throws(fn()=>$source->snapshot($answerId,10),DomainException::class,'Asynchronous AI rechecks original group management authority');$runtime->allowed=true;
$runtime->types=[];$legacyAnswer=$source->snapshot('submission:'.$legacySubmitted['id'].':1',10);verify($legacyAnswer['source_id']==='submission:'.$legacySubmitted['id'].':1'&&in_array('class:7',$runtime->types,true),'AI evidence for an old class-targeted submission still rechecks its class');
throws(fn()=>$source->snapshot('sheet:'.$changed['id'].':1',10),DomainException::class,'AI cannot evaluate an edited stale worksheet revision');
$GLOBALS['wpdb'] = $db;
$GLOBALS['testUserId'] = 10;
$GLOBALS['testCapabilities'][\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach')] = true;
$providers = \OjPhysicalComputing\Assessment\AssessmentShare::register([]);
$exercise = $records->saveExercise(\OjPhysicalComputing\Domain\ExerciseSchema::normalize(fixtureExercise()), 10, null, 0);
foreach (['oj-physical-sheet'=>$saved['id'], 'oj-physical-exercise'=>$exercise['id']] as $kind=>$source) {
    $GLOBALS['testUserId'] = 10;
    $provider = $providers[$kind];
    $package = $provider['export'](10, (string)$source);
    $GLOBALS['testUserId'] = 11;
    $db->query('START TRANSACTION');
    $new = $provider['import'](11, $package['definition'], $package['files']);
    $root = '/oj-console/addons/oj-physical-computing';
    verify($new['url'] === ($kind === 'oj-physical-exercise' ? $root : $root.'/assessments?sheet_id='.$new['ref']), 'Import returns the canonical destination and preserves the sheet reference');
    verify($provider['export'](11, $new['ref']) === $package && $new['ref'] !== (string)$source, 'Complete private '.$kind.' round trip preserves the authored payload');
    $db->query('ROLLBACK');
    throws(fn() => $provider['export'](11, $new['ref']), Throwable::class, 'Outer rollback removes the copied assessment');
}
echo '[physical-assessment] '.$testChecks." checks passed (real SQLite SQL and common AI input contract; execution boundary fixture, real AVR tests separate).\n";
