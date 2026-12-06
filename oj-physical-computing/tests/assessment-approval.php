<?php
declare(strict_types=1);
// D-016: score approval, feedback approval and result release are separate steps with separate state.
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/lib/SqliteWpdb.php';
require_once __DIR__.'/lib/AssessmentActors.php';
use OjPhysicalComputing\Assessment\{Store,Service};
use OjPhysicalComputing\Storage\WpdbRepository;
use OjPhysicalComputing\Support\OperationError;

$db=new SqliteWpdb();$store=new Store($db);$records=new WpdbRepository($db);$runner=new PcRunner();
$teacher=new PcActor(10,true);$learner=new PcActor(20);$t=new Service($store,$teacher,$records,$runner);$s=new Service($store,$learner,$records,$runner);
$sheet=['exercise'=>fixtureExercise(),'rubric'=>[['id'=>'execution','label'=>'동작 검사','maxScore'=>60,'type'=>'execution'],['id'=>'reasoning','label'=>'원리 설명','maxScore'=>40,'type'=>'teacher']]];
$saved=$t->save(['sheet'=>$sheet]);$t->validate($saved['id'],['revision'=>1]);
$deployment=$t->distribute($saved['id'],['revision'=>2,'groupId'=>5,'confirmed'=>true]);
$submit=function(int $student,string $key)use($s,$learner,$deployment){$learner->id=$student;return $s->submit($deployment['id'],['project'=>fixtureProject(),'explanation'=>'학생 '.$student.' 설명','submissionKey'=>'approval-test-'.$key]);};
$a=$submit(20,'000001');$b=$submit(21,'000002');$c=$submit(22,'000003');
function code(callable $f): string { try { $f(); } catch (OperationError $e) { return $e->errorCode; } catch (Throwable $e) { return get_class($e); } return 'ok'; }
$bundle=['feedback'=>'조건 비교를 잘 설명했습니다.','strengths'=>'경계값을 직접 시험했습니다.','next'=>'센서 잡음을 줄여 보세요.','overall'=>'성실하게 완성했습니다.'];

// Feedback approval and release are refused before the score is approved.
verify(code(fn()=>$t->feedback($a['id'],['revision'=>1,'approve'=>true]+$bundle))==='score_required','Feedback cannot be approved before the score is approved');
verify(code(fn()=>$t->release($a['id'],['revision'=>1,'confirmed'=>true]))==='review_required','A result cannot be released before the score is approved');

// 점수 승인 only: the bundle is stored but not approved.
$scored=$t->review($a['id'],['revision'=>1,'scores'=>['reasoning'=>30],'approveFeedback'=>false]+$bundle);
verify($scored['state']==='confirmed'&&$scored['score']===90.0&&$scored['data']['review']['feedbackApproved']===false,'Score approval alone leaves the feedback unapproved');
verify($scored['data']['review']['strengths']===$bundle['strengths']&&$scored['data']['review']['next']===$bundle['next']&&$scored['data']['review']['overall']===$bundle['overall'],'Strengths, next steps and overall comment are stored additively in the review');
$empty=$t->review($b['id'],['revision'=>1,'scores'=>['reasoning'=>20],'approveFeedback'=>false]);
verify($empty['data']['review']['feedback']===''&&$empty['data']['review']['feedbackApproved']===false,'A score can be approved before any feedback is written');
verify(code(fn()=>$t->feedback($b['id'],['revision'=>2,'approve'=>true]))==='feedback_required','Empty feedback cannot be approved');
verify(code(fn()=>$t->review($c['id'],['revision'=>1,'scores'=>['reasoning'=>20],'feedback'=>'']))==='feedback_required','The single confirmation still requires feedback');

// 피드백 승인 without content changes keeps the score and state.
$approved=$t->feedback($a['id'],['revision'=>2,'approve'=>true]);
verify($approved['state']==='confirmed'&&$approved['score']===90.0&&$approved['data']['review']['feedbackApproved']===true&&$approved['data']['review']['totalScore']==90,'Feedback approval does not change the score or release state');
verify($t->feedback($a['id'],['revision'=>3,'approve'=>true])['revision']===3,'Approving an approved bundle again is a no-op');
verify($t->feedback($a['id'],['revision'=>3,'approve'=>false]+$bundle)['revision']===3,'Saving an unchanged bundle keeps the approval and revision');

// Editing the bundle clears the approval; re-scoring with the same bundle keeps it.
$edited=$t->feedback($a['id'],['revision'=>3,'next'=>'타이머로 시간을 재 보세요.']);
verify($edited['data']['review']['feedbackApproved']===false&&$edited['data']['review']['feedback']===$bundle['feedback']&&$edited['data']['review']['next']==='타이머로 시간을 재 보세요.','Editing one field keeps the others and clears the approval');
$t->feedback($a['id'],['revision'=>4,'approve'=>true]);
$rescored=$t->review($a['id'],['revision'=>5,'scores'=>['reasoning'=>35],'approveFeedback'=>false]);
verify($rescored['score']===95.0&&$rescored['data']['review']['feedbackApproved']===true&&$rescored['data']['review']['next']==='타이머로 시간을 재 보세요.','Re-approving scores keeps an unchanged approved bundle');

// Release with unapproved feedback shows the score only.
$released=$t->release($b['id'],['revision'=>2,'confirmed'=>true]);
$learner->id=21;$own=$s->submission($b['id'],false);
verify($released['state']==='released'&&$own['score']===80.0&&$own['data']['review']['feedbackApproved']===false&&!array_key_exists('feedback',$own['data']['review'])&&!array_key_exists('strengths',$own['data']['review']),'Unapproved feedback is never sent with a released score');
$learner->id=20;$t->release($a['id'],['revision'=>6,'confirmed'=>true]);$own=$s->submission($a['id'],false);
verify($own['data']['review']['feedbackApproved']===true&&$own['data']['review']['overall']===$bundle['overall']&&!isset($own['data']['review']['feedbackApprovedBy']),'Approved feedback bundle is released with the score');

// Changing a released bundle keeps the public copy until the next release.
$changed=$t->feedback($a['id'],['revision'=>7,'overall'=>'새 종합 의견']);
verify($changed['state']==='confirmed'&&$changed['data']['publishedReview']['overall']===$bundle['overall']&&$s->submission($a['id'],false)['data']['review']['overall']===$bundle['overall'],'Released feedback edits stay private until published again');
$learner->id=21;$t->feedback($b['id'],['revision'=>3,'approve'=>true]+$bundle);
verify(!isset($s->submission($b['id'],false)['data']['review']['feedback']),'Approving feedback after release does not publish it by itself');

// Legacy reviews stored before D-016 are read as score and feedback approved.
$legacy=$store->get($c['id'],'submission');$data=$legacy['data'];
$data['review']=['criteria'=>[['id'=>'execution','label'=>'동작 검사','maxScore'=>60,'type'=>'execution','score'=>60],['id'=>'reasoning','label'=>'원리 설명','maxScore'=>40,'type'=>'teacher','score'=>25]],'totalScore'=>85,'feedback'=>'이전 공개 피드백','reviewerId'=>10,'confirmedAt'=>'2026-11-01T00:00:00+00:00'];
$store->update($legacy,'released',$data,85.0);
$learner->id=22;$old=$s->submission($c['id'],false);
verify($old['data']['review']['feedback']==='이전 공개 피드백'&&$old['data']['review']['feedbackApproved']===true&&$t->submission($c['id'],true)['data']['review']['feedbackApproved']===true,'A confirmed legacy review keeps its published feedback');
$rescoredLegacy=$t->review($c['id'],['revision'=>2,'scores'=>['reasoning'=>30],'approveFeedback'=>false]);
verify($rescoredLegacy['data']['review']['feedbackApproved']===true&&$rescoredLegacy['data']['review']['feedback']==='이전 공개 피드백','Re-scoring a legacy review keeps its approved feedback');

// Permission: another teacher and a learner are refused for every new step.
$other=new Service($store,new PcActor(11,true),$records,$runner);
foreach(['feedback'=>fn()=>$other->feedback($a['id'],['revision'=>8,'approve'=>true]),'review'=>fn()=>$other->review($a['id'],['revision'=>8,'scores'=>['reasoning'=>1],'approveFeedback'=>false]),'results'=>fn()=>$other->results($deployment['id'],fn()=>throw new LogicException('roster must not load'))] as $name=>$call)
    verify(code($call)==='access_denied','Another teacher cannot use '.$name);
verify(code(fn()=>$s->feedback($a['id'],['revision'=>8,'approve'=>true]))==='DomainException','A learner cannot approve feedback');
$teacher->groupMember=false;verify(code(fn()=>$t->feedback($a['id'],['revision'=>8,'approve'=>true]))==='DomainException','Losing group management blocks feedback approval');$teacher->groupMember=true;

// Results: one bounded query for the page, review subset only.
$roster=fn($row,$limit)=>['items'=>[['userId'=>20,'displayName'=>'가학생'],['userId'=>21,'displayName'=>'나학생'],['userId'=>22,'displayName'=>'다학생'],['userId'=>23,'displayName'=>'라학생']],'nextCursor'=>null,'contextRevision'=>'c1','rosterRevision'=>'r1','groupTitle'=>'1학년 1반'];
$db->queries=[];$page=$t->results($deployment['id'],$roster);
$reads=array_values(array_filter($db->queries,static fn($q)=>str_contains($q,'kind=\'submission\'')));
verify(count($reads)===1&&!str_contains($reads[0],'project')&&!str_contains($reads[0],'explanation'),'Result rows come from one bounded query that never reads code or explanations');
verify(array_column($page['items'],'displayName')===['가학생','나학생','다학생','라학생']&&$page['items'][3]['submission']===null&&$page['target']==='1학년 1반','Results follow the roster and mark learners without a submission');
verify($page['items'][0]['submission']['state']==='reconfirmed'&&$page['items'][0]['submission']['review']['overall']==='새 종합 의견'&&$page['items'][0]['submission']['objectiveScore']===100.0,'Results carry the current teacher review and automatic score');
verify($page['items'][2]['submission']['review']['feedbackApproved']===true&&$page['items'][2]['submission']['review']['strengths']==='','Legacy rows are normalized as approved with empty new fields');
verify(array_column($page['criteria'],'id')===['execution','reasoning'],'Results include the deployed rubric for report tables');
echo '[assessment-approval] '.$testChecks." checks passed (score, feedback and release approvals stay separate).\n";
