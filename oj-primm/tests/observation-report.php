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
function checkReport(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$db=SqlWpdb::create(); $repo=new WpdbRepository($db,true); $platform=new \OjPrimmTests\Platform();
$platform->learners=[['user_id'=>20,'display_name'=>'테스트 가'],['user_id'=>21,'display_name'=>'테스트 나']];
$manager=new ActivityManagement($repo,new WpdbManagementStore($db,$repo),$platform);
$activity=\OjPrimmTests\activity(\OjPrimmTests\lesson()); $activity['context_type']='group'; $activity['context_id']='group:7';
$id=$repo->createActivity($activity)['id']; $platform->actor=20;
$service=new PrimmService($repo,$platform);
$service->progress($id,['stage'=>'predict','expected_version'=>0,'responses'=>['predict'=>'두 수를 더하므로 3이 출력된다.']]);
$platform->actor=10;
$scope=$manager->reportScope($id,0,true); $journal=new ReportJournal($db);
checkReport(str_contains($scope['draft'],'두 수를 더하므로 3이 출력된다.') && str_contains($scope['draft'],'대상 2명 · 시작 1명 · 과정 완료 0명'), 'Real student progress must supply the evidence.');
$empty=$manager->reportScope($id,21,true); checkReport(!str_contains($empty['draft'],'두 수를') && str_contains($empty['draft'],'없습니다'), 'No fabricated individual evidence.');
checkReport($manager->reportScope($id,20,true)['suggested']['observation']==='' && $empty['suggested']['next']==='', 'Uncompleted work must not generate an achievement note.');
$old=$journal->read($scope); $input=['basis'=>$scope['draft'],'observation'=>'교사 전용 관찰','next'=>'변수 변화를 추적한다.','revision'=>0,'binding'=>$old['binding']];
$saved=$journal->save($scope,$input); checkReport($saved['current']['basis']===$scope['draft'] && $saved['revision']===1,'SQL round trip');
try {$journal->save($scope,$input);throw new RuntimeException('Stale writer accepted');}catch(DomainException){}
$input['revision']=1;$input['next']='수정한 계획';$journal->save($scope,$input);$reopened=(new ReportJournal($db))->read($manager->reportScope($id,0,false));
checkReport(count($reopened['versions'])===2 && $reopened['current']['next']==='수정한 계획','Persisted revisions');
$policy=$journal->saveSettings($id,['revision'=>0,'prepare'=>true,'direction'=>'citation','stages'=>['predict','make']]);
checkReport($journal->settings($id)===$policy,'Deployment settings reopen');
$platform->actor=20; $version=1;
foreach(['predict'=>'세 수를 예상한다.','run'=>'실행 기록.','investigate'=>'변수를 추적.','modify'=>'상수를 변경.','make'=>'경계값 검사.'] as $stage=>$answer){
    $service->progress($id,['stage'=>$stage,'expected_version'=>$version++,'responses'=>[$stage=>$answer],'advance'=>true]);
}
$platform->actor=10;
$one=$manager->reportScope($id,20,false,$policy);$view=$journal->read($one);
checkReport(str_contains($one['suggested']['observation'],'세 수를') && !str_contains($one['suggested']['observation'],'상수를 변경'),'Only selected completed process evidence fills the draft');
$disabled=$policy;$disabled['write_draft']=false;checkReport(!isset($manager->reportScope($id,20,true,$disabled)['suggested']),'Disabling sentence generation preserves raw evidence only');
// D-017: 특기사항 approval follows the score (stage-completion result) approval.
$journal->bulk($manager->reportScopes($id,[20],$policy),'result');$view=$journal->read($one);
$note=['basis'=>'과정 완료','observation'=>'교사 승인한 관찰','next'=>'다음 활동','binding'=>$view['binding'],'revision'=>$view['revision'],'evidence_token'=>$view['evidence_token'],'approved'=>true,'include'=>false];
$journal->save($one,$note);$group=$manager->reportScope($id,0,false,$policy);
checkReport($journal->read($group)['included_notes']===[],'Approved does not mean included');
$note['revision']=$view['revision']+1;$note['include']=true;$journal->save($one,$note);
checkReport($journal->read($group)['included_notes'][0]['note']==='교사 승인한 관찰','Separate inclusion takes effect');
$platform->actor=20;$service->progress($id,['stage'=>'make','expected_version'=>$version,'responses'=>['make'=>'새로운 제작 기록']]);$platform->actor=10;
$group=$manager->reportScope($id,0,false,$policy);checkReport($journal->read($group)['included_notes']===[],'Changed source removes old note from appendix');
checkReport($journal->read($manager->reportScope($id,20,false,$policy))['current']['stale']===true,'Old note marked stale');
$platform->learners=array_slice($platform->learners,1);
checkReport($journal->read($manager->reportScope($id,0,false))['current']===null,'Removed students cannot remain visible.');
$platform->actor=20;
try {$manager->authorizeReportSettings($id);throw new RuntimeException('Student changed teacher settings');}catch(DomainException){}
try {$manager->reportScope($id,0,true);throw new RuntimeException('Student read teacher report');}catch(DomainException){}
checkReport(!str_contains(json_encode($service->activity($id),JSON_UNESCAPED_UNICODE),'교사 전용 관찰'),'No student disclosure.');
$repo->eraseUser(20);checkReport((int)$db->get_var('SELECT COUNT(*) FROM test_oj_primm_reports WHERE teacher_id>0')===0,'Student erasure deletes dependent revisions.');
echo "PRIMM observation reports: real progress to private group and individual draft, revisions, membership, student denial and erasure passed.\n";
