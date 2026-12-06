<?php
declare(strict_types=1);
use OjPrimm\Application\ActivityManagement;
use OjPrimm\Application\PrimmService;
use OjPrimm\Storage\ReportJournal;
use OjPrimm\Storage\WpdbRepository;
use OjPrimm\Storage\WpdbManagementStore;
use OjPrimmTests\SqlWpdb;
require dirname(__DIR__).'/src/Core/Autoloader.php';
\OjPrimm\Core\Autoloader::register();
require __DIR__.'/Support/SqlWpdb.php';
require __DIR__.'/Support/ReleaseFixture.php';
define('ARRAY_A','ARRAY_A');
$checks=0;
function checkD017(bool $ok, string $message): void { global $checks; ++$checks; if (!$ok) throw new RuntimeException($message); }
function first(array $results): array { return $results[0]; }

// D-017: 피드백 and 특기사항 are saved and approved separately; 특기사항 reaches the student only when a release includes it.
$db=SqlWpdb::create(); $repo=new WpdbRepository($db,true); $platform=new \OjPrimmTests\Platform();
$platform->learners=[['user_id'=>20,'display_name'=>'테스트 가'],['user_id'=>21,'display_name'=>'테스트 나']];
$store=new WpdbManagementStore($db,$repo); $manager=new ActivityManagement($repo,$store,$platform);
$activity=\OjPrimmTests\activity(\OjPrimmTests\lesson()); $activity['context_type']='group'; $activity['context_id']='group:7';
$id=$repo->createActivity($activity)['id'];
$service=new PrimmService($repo,$platform);
$platform->actor=20; $v=0;
foreach (['predict'=>'3이 출력된다.','run'=>'출력 확인.','investigate'=>'변수 추적.','modify'=>'값 변경.','make'=>'경계값 확인.'] as $stage=>$answer) {
    $service->progress($id,['stage'=>$stage,'expected_version'=>$v++,'responses'=>[$stage=>$answer],'advance'=>true]);
}
$platform->actor=10; $journal=new ReportJournal($db);
$bundle=fn(array $students)=>$manager->reportScopes($id,$students,$journal->settings($id));
$scope=fn()=>$manager->reportScope($id,20,false,$journal->settings($id));
$state=fn()=>$journal->summaries($bundle([20]))[0];
$seen=fn()=>$journal->released($id,20,$repo->findAttempt($id,20));

// Feedback part save leaves 특기사항 untouched and the other way round.
$view=$journal->read($scope());
$journal->save($scope(),['part'=>'feedback','revision'=>$view['revision'],'binding'=>$view['binding'],'next'=>'피드백 문장','strengths'=>'잘한 점','try_next'=>'다음','summary'=>'종합']);
$view=$journal->read($scope());
checkD017($view['current']['next']==='피드백 문장' && $view['current']['observation']==='' && $view['current']['basis']==='','Feedback part save keeps the empty 특기사항');
$journal->bulk($bundle([20]),'result'); $journal->bulk($bundle([20]),'feedback');
checkD017($state()['feedback_state']==='approved' && $state()['note_state']==='none','Feedback approved, no 특기사항');
$view=$journal->read($scope());
try {
    $journal->save($scope(),['part'=>'note','revision'=>$view['revision'],'binding'=>$view['binding'],'basis'=>'관찰 근거','observation'=>str_repeat('가',501),'evidence_token'=>$view['evidence_token']]);
    throw new RuntimeException('501 characters accepted');
} catch (DomainException $error) { checkD017(str_contains($error->getMessage(),'500자'),'특기사항 limit is 500 characters'); }
$journal->save($scope(),['part'=>'note','revision'=>$view['revision'],'binding'=>$view['binding'],'basis'=>'교사 관찰: 예측과 실행을 비교함','observation'=>'예측과 실행 결과를 비교하여 차이의 원인을 설명함.','evidence_token'=>$view['evidence_token']]);
$s=$state();
checkD017($s['note_state']==='draft' && $s['feedback_state']==='approved' && $s['result_approved'],'Note part save keeps feedback approval');
checkD017($journal->read($scope())['current']['next']==='피드백 문장','Note part save keeps the feedback text');

// Release without 특기사항 (default), then approve 특기사항: nothing changes for the student until a release includes it.
checkD017(first($journal->bulk($bundle([20]),'release'))['reason']==='완료 결과와 피드백 공개','Default release excludes 특기사항');
checkD017($seen()['note']===null && $seen()['feedback']['next']==='피드백 문장','Student sees feedback only');
checkD017(first($journal->bulk($bundle([20]),'note'))['outcome']==='done','특기사항 approved');
checkD017($seen()['note']===null && $state()['release_state']==='released','Approved 특기사항 stays hidden without 특기사항도 공개');
checkD017(first($journal->bulk($bundle([20]),'release'))['reason']==='이미 공개됨','Same release without 특기사항 is skipped');
$r=first($journal->bulk($bundle([20]),'release',['include_feedback'=>true,'include_note'=>true]));
checkD017($r['outcome']==='done' && str_contains($r['reason'],'특기사항 포함'),'Release with 특기사항도 공개');
checkD017($seen()['note']==='예측과 실행 결과를 비교하여 차이의 원인을 설명함.' && $state()['note_released'],'Student sees the released 특기사항');
checkD017(!str_contains(json_encode($seen(),JSON_UNESCAPED_UNICODE),'교사 관찰'),'근거 stays teacher-only');
$sheet=$journal->sheets($bundle([20]))['items'][0];
checkD017($sheet['note']==='예측과 실행 결과를 비교하여 차이의 원인을 설명함.' && $sheet['note_approved'] && $sheet['note_released'],'Teacher sheet carries 특기사항 and its states');

// Editing 특기사항 revokes only its approval and hides it; feedback stays visible. Re-approval needs a new release.
$view=$journal->read($scope());
$journal->save($scope(),['part'=>'note','revision'=>$view['revision'],'binding'=>$view['binding'],'basis'=>'교사 관찰: 예측과 실행을 비교함','observation'=>'고친 특기사항 문장임.','evidence_token'=>$view['evidence_token']]);
$s=$state();
checkD017($s['note_state']==='draft' && $s['feedback_approved'] && $s['released'] && $s['release_state']==='changed','Edit revokes the 특기사항 approval only');
checkD017($seen()['note']===null && $seen()['feedback']['next']==='피드백 문장','Edited 특기사항 is hidden');
$view=$journal->read($scope());
$journal->save($scope(),['part'=>'note','revision'=>$view['revision'],'binding'=>$view['binding'],'basis'=>'교사 관찰: 예측과 실행을 비교함','observation'=>'고친 특기사항 문장임.','approved'=>true,'evidence_token'=>$view['evidence_token']]);
checkD017($state()['note_approved'] && $seen()['note']===null,'Single 특기사항 approval still waits for a release');
$journal->bulk($bundle([20]),'release',['include_feedback'=>true,'include_note'=>true]);
checkD017($seen()['note']==='고친 특기사항 문장임.','Re-released 특기사항 is visible');

// Release with feedback unchecked: result only.
$view=$journal->read($scope());
$journal->save($scope(),['part'=>'feedback','revision'=>$view['revision'],'binding'=>$view['binding'],'next'=>'새 피드백','strengths'=>'잘한 점','try_next'=>'다음','summary'=>'종합']);
$journal->bulk($bundle([20]),'feedback');
checkD017(first($journal->bulk($bundle([20]),'release',['include_feedback'=>false,'include_note'=>false]))['reason']==='완료 결과만 공개(피드백 제외)','Feedback can be left out of a release');
checkD017($seen()['feedback']===null && $seen()['note']===null,'Student sees the result only');

// Note approval needs the score approval; a student without a result approval is skipped.
$platform->actor=21; $v=0;
foreach (['predict'=>'예측.','run'=>'실행.','investigate'=>'탐구.','modify'=>'수정.','make'=>'제작.'] as $stage=>$answer) { $service->progress($id,['stage'=>$stage,'expected_version'=>$v++,'responses'=>[$stage=>$answer],'advance'=>true]); }
$platform->actor=10; $scope21=$manager->reportScope($id,21,false,$journal->settings($id)); $v21=$journal->read($scope21);
try { $journal->save($scope21,['part'=>'note','revision'=>$v21['revision'],'binding'=>$v21['binding'],'basis'=>'근거','observation'=>'설명함.','approved'=>true,'evidence_token'=>$v21['evidence_token']]); throw new RuntimeException('Note approved without score'); }
catch (DomainException $error) { checkD017(str_contains($error->getMessage(),'점수'),'Single 특기사항 approval needs the score approval'); }
try { $journal->bulk($bundle([20]),'release',['include_note'=>'yes']); throw new RuntimeException('Bad option accepted'); } catch (DomainException) { ++$checks; }
try { $journal->save($manager->reportScope($id,0,false,$journal->settings($id)),['part'=>'note']); throw new RuntimeException('Group part save accepted'); } catch (DomainException) { ++$checks; }

// Releases saved before 1.6.0 (no snapshot) read as "특기사항 not included".
$legacy=$journal->read($scope21);
$body=['basis'=>'b','observation'=>'예전 특기사항','next'=>'예전 피드백','strengths'=>'','try_next'=>'','summary'=>'','approved'=>true,'include'=>false,
    'sources'=>array_intersect_key($scope21['sources'][21],array_flip($scope21['policy']['stages'])),'result_approved'=>true,'result'=>$scope21['results'][21]['result'],
    'result_token'=>$scope21['results'][21]['token'],'feedback_approved'=>true,'released'=>true,'released_at'=>'2026-11-30 00:00:00'];
$db->insert($db->prefix.'oj_primm_reports',['activity_id'=>$id,'teacher_id'=>10,'student_id'=>21,'revision'=>$legacy['revision']+1,'members'=>',21,','body'=>json_encode($body,JSON_UNESCAPED_UNICODE),'saved_at'=>'2026-11-30 00:00:00']);
$old=$journal->released($id,21,$repo->findAttempt($id,21));
checkD017($old['feedback']['next']==='예전 피드백' && $old['note']===null,'Legacy release keeps feedback and never shows 특기사항');
checkD017($journal->summaries($bundle([21]))[0]['release_state']==='released','Legacy release reads as released');
echo "PRIMM D-017 report checks passed: $checks\n";
