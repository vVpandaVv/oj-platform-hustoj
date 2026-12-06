<?php
declare(strict_types=1);
use OjPrimm\Application\ActivityManagement;
use OjPrimm\Application\PrimmService;
use OjPrimm\Storage\ReportJournal;
use OjPrimm\Storage\WpdbRepository;
use OjPrimm\Storage\WpdbManagementStore;
use OjPrimmTests\SqlWpdb;
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__,2).'/src/Core/Autoloader.php';
\OjPrimm\Core\Autoloader::register();
require __DIR__.'/SqlWpdb.php';
require __DIR__.'/ReleaseFixture.php';
define('ARRAY_A','ARRAY_A');
[, $file, $operation, $student] = $argv;
$create=!is_file($file);
$dsn='sqlite:'.$file;
$db=$create ? SqlWpdb::create($dsn) : new SqlWpdb(new PDO($dsn));
$repo=new WpdbRepository($db,true);
$platform=new \OjPrimmTests\Platform();
$platform->learners=[['user_id'=>20,'display_name'=>'테스트 가'],['user_id'=>21,'display_name'=>'테스트 나']];
if ($create) {
    $activity=\OjPrimmTests\activity(\OjPrimmTests\lesson());
    $activity['context_type']='group'; $activity['context_id']='group:7';
    $id=$repo->createActivity($activity)['id']; $platform->actor=20;
    $service=new PrimmService($repo,$platform);$version=0;
    foreach (['predict'=>'두 수를 더하므로 3이 출력된다.','run'=>'출력을 확인했다.','investigate'=>'변수의 값을 찾았다.','modify'=>'값을 바꿨다.','make'=>'경계값 0을 확인했다.'] as $stage=>$answer) {
        $service->progress($id,['stage'=>$stage,'expected_version'=>$version++,'responses'=>[$stage=>$answer],'advance'=>true]);
    }
}
$platform->actor=10;
$management=new WpdbManagementStore($db,$repo);
$manager=new ActivityManagement($repo,$management,$platform);
$store=new ReportJournal($db);
if (in_array($operation,['catalog','overview','receipts','original'],true)) {
    $input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $result=match($operation){
        'catalog'=>(new PrimmService($repo,$platform,$management))->teacherActivities($input['context_type'],$input['context_id'],'',25,true),
        'overview'=>$manager->overview(1,$input),
        'original'=>$manager->original(1,(int)$student,$input),
        'receipts'=>$manager->report($input),
    };
} elseif ($operation==='learner') {
    // D-016 fixture: a second learner records the first stage only.
    $platform->actor=(int)$student;
    $result=(new PrimmService($repo,$platform))->progress(1,['stage'=>'predict','expected_version'=>0,'responses'=>['predict'=>'잘 모르겠다.']]);
} elseif (in_array($operation,['states','sheets','bulk'],true)) {
    $input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $students=is_array($input['students']??null) ? array_map('intval',$input['students']) : array_map('intval',array_filter(explode(',',(string)($input['students']??'')),'strlen'));
    $bundle=$manager->reportScopes(1,$students,$store->settings(1));
    $result=match($operation){
        'states'=>['title'=>$bundle['title'],'group'=>$bundle['group'],'items'=>$store->summaries($bundle)],
        'sheets'=>$store->sheets($bundle),
        'bulk'=>['action'=>$input['action'],'results'=>$store->bulk($bundle,(string)$input['action'],array_intersect_key($input,['include_feedback'=>1,'include_note'=>1]))],
    };
} elseif ($operation==='released') {
    $result=$store->released(1,(int)$student,$repo->findAttempt(1,(int)$student));
} elseif ($operation==='roster') {
    $view=(json_decode((string)stream_get_contents(STDIN),true)?:[])['view']??'';
    $result=$manager->report(['context_type'=>'group','context_id'=>'group:7','activity_id'=>1]+(in_array($view,['assessment','report'],true)?['view'=>$view]:[]));
} elseif($operation==='settings' || $operation==='config'){
    $manager->authorizeReportSettings(1);
    $result=$operation==='settings' ? $store->settings(1) : $store->saveSettings(1,json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR));
} else {
    $scope=$manager->reportScope(1,(int)$student,$operation==='draft',$store->settings(1));
    $result=$operation==='save' ? $store->save($scope,json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR)) :
        $store->read($scope)+['draft'=>$scope['draft']??null,'suggested'=>$scope['suggested']??null];
}
echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
