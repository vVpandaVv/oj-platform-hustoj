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
function checkBulk(bool $ok, string $message): void { global $checks; ++$checks; if (!$ok) throw new RuntimeException($message); }
function outcome(array $results, int $uid): array { foreach ($results as $r) { if ($r['user_id']===$uid) return $r; } throw new RuntimeException('No result for '.$uid); }
$db=SqlWpdb::create(); $repo=new WpdbRepository($db,true); $platform=new \OjPrimmTests\Platform();
$platform->learners=[['user_id'=>20,'display_name'=>'테스트 가'],['user_id'=>21,'display_name'=>'테스트 나'],['user_id'=>22,'display_name'=>'테스트 다']];
$manager=new ActivityManagement($repo,new WpdbManagementStore($db,$repo),$platform);
$activity=\OjPrimmTests\activity(\OjPrimmTests\lesson()); $activity['context_type']='group'; $activity['context_id']='group:7';
$id=$repo->createActivity($activity)['id'];
$service=new PrimmService($repo,$platform); $versions=[];
foreach ([20,21] as $uid) {
    $platform->actor=$uid; $v=0;
    foreach (['predict'=>'3이 출력된다.','run'=>'출력 확인.','investigate'=>'변수 추적.','modify'=>'값 변경.','make'=>'경계값 확인.'] as $stage=>$answer) {
        $service->progress($id,['stage'=>$stage,'expected_version'=>$v++,'responses'=>[$stage=>$answer],'advance'=>true]);
    }
    $versions[$uid]=$v;
}
$platform->actor=10; $journal=new ReportJournal($db);
$bundle=fn(array $students=[])=>$manager->reportScopes($id,$students,$journal->settings($id));
$state=function(int $uid) use ($journal,$bundle): array { foreach ($journal->summaries($bundle([$uid])) as $i) { return $i; } throw new RuntimeException('missing'); };

// Separate actions: feedback and release are refused before the result (score) approval.
$r=$journal->bulk($bundle([20,21,22]),'feedback');
checkBulk(outcome($r,20)['outcome']==='skipped' && str_contains(outcome($r,20)['reason'],'미승인'),'Feedback approval requires result approval');
checkBulk(outcome($r,22)['reason']==='활동 기록 없음','Students without an attempt are skipped');
$r=$journal->bulk($bundle([20]),'release'); checkBulk(outcome($r,20)['outcome']==='skipped','Release requires result approval');
checkBulk((int)$db->get_var('SELECT COUNT(*) FROM test_oj_primm_reports WHERE student_id>0')===0,'Skipped actions write nothing');
try { $manager->reportScopes($id,range(1,101)); throw new RuntimeException('101 students accepted'); } catch (DomainException) { ++$checks; }

$r=$journal->bulk($bundle([20,21]),'result');
checkBulk(outcome($r,20)['outcome']==='done' && outcome($r,21)['outcome']==='done','Result approval for students with attempts');
$s=$state(20); checkBulk($s['result_approved'] && !$s['feedback_approved'] && !$s['released'],'Result approval changes no other state');
checkBulk(outcome($journal->bulk($bundle([20]),'result'),20)['reason']==='이미 승인됨','Idempotent result approval');
checkBulk(outcome($journal->bulk($bundle([20]),'feedback'),20)['reason']==='저장한 피드백 없음','Empty feedback is not approved');

// Teacher saves the four sections; save keeps the result approval.
$one=$manager->reportScope($id,20,false,$journal->settings($id)); $view=$journal->read($one);
$drafted=$manager->reportScope($id,20,true,$journal->settings($id))['suggested'];
checkBulk(str_contains($drafted['strengths'],'예측') && $drafted['try_next']!=='','Deterministic section drafts');
$input=['basis'=>'근거','observation'=>'특기사항 비공개','next'=>'피드백 문장','strengths'=>'잘한 점 문장','try_next'=>'다음 문장','summary'=>'종합 문장',
    'revision'=>$view['revision'],'binding'=>$view['binding'],'approved'=>false,'include'=>false];
$saved=$journal->save($one,$input);
checkBulk($saved['current']['states']['result_approved'] && $saved['current']['summary']==='종합 문장','Save carries the result approval and new fields');
$r=$journal->bulk($bundle([20,21]),'feedback');
checkBulk(outcome($r,20)['outcome']==='done' && outcome($r,21)['reason']==='저장한 피드백 없음','Feedback approval per student');
$s=$state(20); checkBulk($s['feedback_approved'] && !$s['released'],'Feedback approval does not release');

// Release: student 21 gets the result only, student 20 also the approved feedback.
$r=$journal->bulk($bundle([20,21]),'release');
checkBulk(outcome($r,20)['reason']==='완료 결과와 피드백 공개' && outcome($r,21)['reason']==='완료 결과만 공개(피드백 미승인)','Release reports feedback inclusion');
$s=$state(20); checkBulk($s['result_approved'] && $s['feedback_approved'] && $s['released'],'Release keeps approvals');
$seen=$journal->released($id,20,$repo->findAttempt($id,20));
checkBulk($seen['feedback']['next']==='피드백 문장' && $seen['feedback']['summary']==='종합 문장' && !str_contains(json_encode($seen,JSON_UNESCAPED_UNICODE),'특기사항 비공개') && !str_contains(json_encode($seen,JSON_UNESCAPED_UNICODE),'근거'),'Student sees approved feedback only');
checkBulk($journal->released($id,21,$repo->findAttempt($id,21))['feedback']===null,'Unapproved feedback stays hidden');
checkBulk($journal->releaseCandidates(20,[$id,999])===[$id],'Release candidates for task cards');

// Editing feedback revokes only the feedback approval; the student then sees the result alone.
$view=$journal->read($one); $input['revision']=$view['revision']; $input['next']='고친 피드백';
$saved=$journal->save($one,$input); $s=$saved['current']['states'];
checkBulk(!$s['feedback_approved'] && $s['result_approved'] && $s['released'],'Feedback edit revokes feedback approval only');
checkBulk($journal->released($id,20,$repo->findAttempt($id,20))['feedback']===null,'Edited feedback is hidden until re-approved');
$view=$journal->read($one); $input['revision']=$view['revision']; $journal->save($one,$input);
checkBulk(!$state(20)['feedback_approved'],'Unchanged re-save does not restore approval');
$journal->bulk($bundle([20]),'feedback');
// D-017: approving after a release changes nothing for the student until the next release.
checkBulk($journal->released($id,20,$repo->findAttempt($id,20))['feedback']===null && $state(20)['release_state']==='changed','Re-approved feedback waits for a new release');
checkBulk(outcome($journal->bulk($bundle([20]),'release'),20)['outcome']==='done','Changed release can be released again');
checkBulk($journal->released($id,20,$repo->findAttempt($id,20))['feedback']['next']==='고친 피드백' && $state(20)['release_state']==='released','Re-released feedback is visible');
checkBulk(outcome($journal->bulk($bundle([20]),'release'),20)['reason']==='이미 공개됨','Unchanged release is skipped');

// 1.5.1 특기사항 일괄 승인: only a 특기사항 saved against the current evidence, never touching the other three states.
$noteState=fn(int $uid)=>array_intersect_key($state($uid),array_flip(['result_approved','feedback_approved','released','note_approved','note_reason']));
$rows=fn()=>(int)$db->get_var('SELECT COUNT(*) FROM test_oj_primm_reports WHERE student_id>0');
$before=$rows(); $r=$journal->bulk($bundle([20,21,22]),'note');
checkBulk(str_contains(outcome($r,20)['reason'],'최신 근거로 저장한 기록 없음') && outcome($r,21)['reason']==='저장한 특기사항 없음' && outcome($r,22)['reason']==='활동 기록 없음','Note bulk skips unchecked, empty and missing records');
checkBulk($rows()===$before,'Skipped note approvals write nothing');
$view=$journal->read($one); $input['revision']=$view['revision']; $input['evidence_token']=$view['evidence_token']; $journal->save($one,$input);
$s=$noteState(20); checkBulk($s['note_reason']==='' && !$s['note_approved'],'Draft saved against current evidence is approvable');
$r=$journal->bulk($bundle([20]),'note'); $after=$noteState(20);
checkBulk(outcome($r,20)['outcome']==='done' && $after['note_approved'] && $after['result_approved']===$s['result_approved'] && $after['feedback_approved']===$s['feedback_approved'] && $after['released']===$s['released'],'Note approval changes no other state');
$view=$journal->read($one); checkBulk($view['current']['approved']===true && $view['current']['include']===false && $journal->read($manager->reportScope($id,0,false,$journal->settings($id)))['included_notes']===[],'Note approval does not include in the group report');
checkBulk(!str_contains(json_encode($journal->released($id,20,$repo->findAttempt($id,20)),JSON_UNESCAPED_UNICODE),'특기사항 비공개'),'Approved 특기사항 stays teacher-only');
checkBulk(outcome($journal->bulk($bundle([20]),'note'),20)['reason']==='이미 승인됨','Idempotent note approval');
try { $journal->bulk($bundle([20]),'notes'); throw new RuntimeException('Unknown action accepted'); } catch (DomainException) { ++$checks; }
$scope21=$manager->reportScope($id,21,false,$journal->settings($id)); $v21=$journal->read($scope21);
$journal->save($scope21,['basis'=>'','observation'=>'나 특기사항','next'=>'','revision'=>$v21['revision'],'binding'=>$v21['binding'],'approved'=>false,'include'=>false,'evidence_token'=>$v21['evidence_token']]);

// Changed attempt makes the result stale and hides the release.
$platform->actor=21; $service->progress($id,['stage'=>'make','expected_version'=>$versions[21],'responses'=>['make'=>'새 제작 기록']]); $platform->actor=10;
$s=$state(21); checkBulk(!$s['result_approved'] && $s['result_stale'] && !$s['released'],'Changed source invalidates result');
checkBulk($journal->released($id,21,$repo->findAttempt($id,21))===null,'Stale result is not shown to the student');
checkBulk(str_contains(outcome($journal->bulk($bundle([21]),'release'),21)['reason'],'재승인'),'Stale result blocks release');
checkBulk(outcome($journal->bulk($bundle([21]),'note'),21)['reason']==='근거 변경으로 특기사항 재확인 필요','Changed evidence blocks a saved 특기사항 draft');

// Legacy (pre-D-016) approved record reads as result + feedback approved, never released.
$platform->learners[]=['user_id'=>23,'display_name'=>'테스트 라']; $platform->actor=23; $v=0;
foreach (['predict'=>'예측.','run'=>'실행.','investigate'=>'탐구.','modify'=>'수정.','make'=>'제작.'] as $stage=>$answer) { $service->progress($id,['stage'=>$stage,'expected_version'=>$v++,'responses'=>[$stage=>$answer],'advance'=>true]); }
$platform->actor=10; $legacyScope=$manager->reportScope($id,23,false,$journal->settings($id));
$legacy=['basis'=>'b','observation'=>'예전 특기사항','next'=>'예전 피드백','approved'=>true,'include'=>true,'sources'=>array_intersect_key($legacyScope['sources'][23],array_flip($legacyScope['policy']['stages']))];
$db->insert($db->prefix.'oj_primm_reports',['activity_id'=>$id,'teacher_id'=>10,'student_id'=>23,'revision'=>1,'members'=>',23,','body'=>json_encode($legacy,JSON_UNESCAPED_UNICODE),'saved_at'=>'2026-11-01 00:00:00']);
$s=$state(23); checkBulk($s['result_approved'] && $s['feedback_approved'] && !$s['released'],'Legacy approval interpretation');
checkBulk($journal->released($id,23,$repo->findAttempt($id,23))===null,'Legacy records are not released implicitly');
$journal->bulk($bundle([23]),'release'); $seen=$journal->released($id,23,$repo->findAttempt($id,23));
checkBulk($seen['feedback']['next']==='예전 피드백' && $journal->read($legacyScope)['current']['include']===true,'Legacy release pins result and keeps 특기사항 flags');

// Legacy 특기사항 approval is already approved; a legacy unapproved draft must be re-saved, and approving it never approves the result.
checkBulk(outcome($journal->bulk($bundle([23]),'note'),23)['reason']==='이미 승인됨','Legacy note approval is kept');
$platform->learners[]=['user_id'=>24,'display_name'=>'테스트 마']; $platform->actor=24; $v=0;
foreach (['predict'=>'예측.','run'=>'실행.','investigate'=>'탐구.','modify'=>'수정.','make'=>'제작.'] as $stage=>$answer) { $service->progress($id,['stage'=>$stage,'expected_version'=>$v++,'responses'=>[$stage=>$answer],'advance'=>true]); }
$platform->actor=10;
$db->insert($db->prefix.'oj_primm_reports',['activity_id'=>$id,'teacher_id'=>10,'student_id'=>24,'revision'=>1,'members'=>',24,','body'=>json_encode(['basis'=>'b','observation'=>'예전 초안','next'=>'예전 피드백','approved'=>false,'include'=>false,'sources'=>[]],JSON_UNESCAPED_UNICODE),'saved_at'=>'2026-11-01 00:00:00']);
checkBulk(str_contains(outcome($journal->bulk($bundle([24]),'note'),24)['reason'],'최신 근거로 저장한 기록 없음'),'Legacy draft needs a check before bulk approval');
$scope24=$manager->reportScope($id,24,false,$journal->settings($id)); $v24=$journal->read($scope24);
$journal->save($scope24,['basis'=>'b','observation'=>'예전 초안','next'=>'예전 피드백','revision'=>$v24['revision'],'binding'=>$v24['binding'],'approved'=>false,'include'=>false,'evidence_token'=>$v24['evidence_token']]);
checkBulk(outcome($journal->bulk($bundle([24]),'note'),24)['reason']==='점수(완료 결과) 미승인','D-017: 특기사항 approval needs the score approval first');
$journal->bulk($bundle([24]),'result');
checkBulk(outcome($journal->bulk($bundle([24]),'note'),24)['outcome']==='done','Re-saved legacy draft is approvable');
$s=$state(24); checkBulk($s['note_approved'] && $s['result_approved'] && !$s['feedback_approved'] && !$s['released'],'Note approval on a former legacy record does not approve feedback or release');

// Print data covers students with records, with states and unreleased text for the teacher.
$sheets=$journal->sheets($bundle([20,21,22,23]));
checkBulk(count($sheets['items'])===3 && $sheets['items'][0]['sections']['next']==='고친 피드백' && $sheets['items'][1]['released']===false,'Teacher sheets with states');

// Another teacher's journal is separate; a student cannot run teacher bulk scopes.
$platform->actor=$platform->teacher=11; $before=$rows();
checkBulk(outcome($journal->bulk($bundle([20,24]),'note'),20)['reason']==='저장한 특기사항 없음' && $rows()===$before,'Another teacher cannot approve the first teacher 특기사항');
$platform->teacher=10;
try { $bundle([20]); throw new RuntimeException('Non-owner teacher ran bulk'); } catch (DomainException) { ++$checks; }
$platform->actor=20;
try { $manager->reportScopes($id,[20]); throw new RuntimeException('Student ran bulk'); } catch (DomainException) { ++$checks; }
echo "PRIMM D-016 bulk approval checks passed: $checks\n";
