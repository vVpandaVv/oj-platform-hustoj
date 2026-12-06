<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider,CurrentAccount,UserIdentity,AccessStatus};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Classes\Application\{ClassTeacherAssessment,ClassAssessmentWorkflowSource,ClassProblemAssessment};
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading as R;

require __DIR__.'/class-problem-assessment.php';
$accounts=new class implements CurrentAccountProvider {
    public int $id=10;
    public function current():CurrentAccount{return new CurrentAccount(new UserIdentity($this->id,'u'.$this->id,'','사용자'),new UserProfile($this->id,null,null,AccessStatus::Active,false));}
};
$direct=new ClassTeacherAssessment($db,$classes,$assessment,$accounts,$clock);
$adapter=new ClassAssessmentWorkflowSource($db,$classes,$assessment,$accounts);
$row=$assessment->teacher(10,1)['rows'][30];$items=[];
foreach($row['assessmentRubric']['criteria'] as $criterion){$items[$criterion['id']]=['level'=>$criterion['levels'][0]['id'],'evidence'=>'교사가 제출 원문을 확인한 근거','source'=>'ai-adopted'];}
$saved=$direct->save(10,1,30,$row['version'],$row['revision'],$row['sourceHash'],$items,'기존 점수와 구분한 직접 평가','native-grade-save-0001');
learningAccessAssert($saved['confirmed']===null&&$saved['draft']['grade']['items'][0]['source']==='teacher','Client source cannot forge AI adoption.');
$after=$assessment->teacher(10,1)['rows'][30];
learningAccessAssert($after['engineResult']===$row['engineResult']&&$after['sourceHash']===$row['sourceHash'],'Saving a draft preserves official evidence and source revision.');
learningAccessAssert($direct->save(10,1,30,$row['version'],$row['revision'],$row['sourceHash'],$items,'기존 점수와 구분한 직접 평가','native-grade-save-0001')===$saved,'Replay returns the prior native draft.');
learningAccessThrows(fn()=>$direct->save(10,1,30,$row['version'],$row['revision'],$row['sourceHash'],$items,'변경된 요청','native-grade-save-0001'),'Same request ID cannot change contents.');
learningAccessThrows(fn()=>$direct->save(10,1,30,$row['version'],$row['revision'],$row['sourceHash'],$items,'CAS 충돌','native-grade-save-0002'),'Older student row cannot overwrite the draft.');
$approved=$direct->save(10,1,30,$after['version'],$after['revision'],$after['sourceHash'],[],'','native-grade-confirm-0001',true,false,R::hash($saved['draft']));
$confirmed=$assessment->teacher(10,1)['rows'][30];
learningAccessAssert(ClassProblemAssessment::scoreApproved($confirmed)&&$confirmed['result']===$approved['confirmed']['result'],'Direct rubric confirmation becomes authoritative while official result remains separately available.');
$context=['source'=>'core-classes','evaluation'=>'1','assignment'=>(string)$confirmed['version'],'student'=>30];
$loaded=$adapter(10,$context,'read');
learningAccessAssert($loaded['gradingMode']==='native'&&$loaded['confirmedGrade']['grade']['total']===$confirmed['result']['total'],'The common document workflow uses the same confirmed score.');
learningAccessAssert($loaded['metadata']['canonicalRef']==='class-assessment:1'&&$loaded['metadata']['groupIds']===[7],'Native and integrated source identity is explicit.');
$accounts->id=30;$private=$adapter(30,$context,'read');
learningAccessAssert(!$private['teacher']&&$private['evidence']===[]&&!isset($private['confirmedGrade']),'Students receive no private grade or official teacher evidence.');
learningAccessThrows(fn()=>$adapter(30,$context,'output.generate'),'Students cannot generate teacher outputs.');$accounts->id=10;
$source->items[]=$submit(99001,101,6);
$changed=$assessment->teacher(10,1)['rows'][30];
learningAccessAssert($changed['teacherGradeStale']&&!ClassProblemAssessment::scoreApproved($changed),'Changed submission invalidates new confirmation eligibility.');
learningAccessThrows(fn()=>$assessment->record(10,1,30,$changed['version'],$changed['revision'],ClassProblemAssessment::fingerprint($changed['version'],$changed['result']),true),'Legacy publication cannot bypass the stale native grade gate.');
array_pop($source->items);
$managed=false;$snapshot=null;
$assessment->setPublicationReader(static function(int $actor,array $ctx) use (&$managed,&$snapshot):array{return ['publicationManaged'=>$managed,'publication'=>$snapshot];});
learningAccessAssert(!isset($assessment->student(30,1)['workflowManaged']),'An unrelated new document draft does not replace legacy publication.');
$managed=true;$snapshot=['score'=>['total'=>0,'maximum'=>30],'at'=>'2026-12-03'];
learningAccessAssert($assessment->student(30,1)['workflowPublication']['score']['total']===0,'Workflow publication preserves a real zero score.');
$snapshot=null;learningAccessAssert($assessment->student(30,1)['workflowManaged']&&$assessment->student(30,1)['workflowPublication']===null,'Explicit withdrawal cannot revive a legacy public result.');
echo "Class teacher grading: direct rubric, source authority, CAS, idempotency, independent publication and stale submission checks passed.\n";
