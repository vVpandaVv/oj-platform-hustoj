<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Classes\Domain\{ClassProblemRubric,ClassReport,LearningClass};
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassAssessmentView;

require __DIR__.'/class-problem-assessment.php';

$pdo->exec('ALTER TABLE classes ADD COLUMN owner_user_id INTEGER');
$pdo->exec('ALTER TABLE classes ADD COLUMN name TEXT');
$pdo->exec("UPDATE classes SET owner_user_id=10, name='내 문제 풀이' WHERE id=1");
$pdo->exec("UPDATE classes SET owner_user_id=11, name='다른 교사의 비공개 수업' WHERE id=2");
$plan=['mode'=>'whole','maximum'=>5,'criteria'=>[['name'=>'문제해결','maximum'=>5,'problems'=>[101,102],
    'levels'=>[['min'=>0,'max'=>1,'score'=>2,'label'=>'일부 수행'],['min'=>2,'max'=>2,'score'=>5,'label'=>'독립 수행']]]],'practice'=>[]];
$old=$plan;
unset($old['maximum'],$old['criteria'][0]['maximum']);
foreach ([$plan,$old] as $definition) {
    $normalized=ClassProblemRubric::validate($definition,[101,102]);
    learningAccessAssert(ClassProblemRubric::score($normalized,[101=>500])['total']===2,'Original integer level score accepted for one solution');
}
foreach (['total','criterion','fraction','missing_range'] as $scenario) {
    $wrong=$plan;
    if ($scenario==='total') { $wrong['maximum']=30; }
    if ($scenario==='criterion') { $wrong['criteria'][0]['maximum']=3; }
    if ($scenario==='fraction') { $wrong['maximum']=5.1; }
    if ($scenario==='missing_range') { unset($wrong['criteria'][0]['levels'][0]['min']); }
    learningAccessThrows(fn()=>ClassProblemRubric::validate($wrong,[101,102]),'Reject '.$scenario);
}
$mapped=ClassProblemRubric::remap($plan,[101=>601,102=>602]);
learningAccessAssert($mapped['maximum']===5 && $mapped['criteria'][0]['maximum']===5,'Declared integer maxima travel with the class');
$insert=$pdo->prepare('INSERT INTO classes (id,name,owner_user_id,assessment_config) VALUES (?,?,?,?)');
foreach (range(3,15) as $number) {
    $insert->execute([$number,'내 활동 '.$number,10,json_encode(['definition'=>$plan],JSON_THROW_ON_ERROR)]);
}
$page1=$assessment->rubricPage(10,1);
$page2=$assessment->rubricPage(10,1,$page1['next']);
learningAccessAssert(count($page1['items'])===10 && count($page2['items'])===4 && $page2['next']===null,'Owned rubric paging follows real source IDs with no gaps');
$titles=array_column(array_merge($page1['items'],$page2['items']),'title');
learningAccessAssert(count(array_unique($titles))===14 && !in_array('다른 교사의 비공개 수업',$titles,true),'Other teachers excluded');
learningAccessAssert($page1['items'][0]['criteria']===[['name'=>'문제해결','levels'=>[['score'=>2,'label'=>'일부 수행'],['score'=>5,'label'=>'독립 수행']]]],'Scores and descriptions only; new ranges must be authored');
learningAccessThrows(fn()=>$assessment->rubricPage(30,1),'Learner cannot read teacher rubrics');
$oldPublished=$assessment->student(30,1)['published'];
$rawBefore=$assessment->exportDefinition(10,1);
$repository->problemItems[1][] = new \CodingPanda\OjPlatform\Modules\Classes\Domain\ClassProblem(111,11,false,null,null);
$repository->problemItems[1][] = new \CodingPanda\OjPlatform\Modules\Classes\Domain\ClassProblem(112,12,true,'2030-12-01 00:00:00',null);
$fresh=$assessment->editorInventory(10,1);
learningAccessAssert($fresh['courseCount']===12 && $fresh['visibleCount']===11 && !isset($fresh['editorWindows'][111]),'Refreshing sees added and hidden work as separate counts');
learningAccessAssert($assessment->exportDefinition(10,1)===$rawBefore && $assessment->student(30,1)['published']===$oldPublished,'Refreshing the editor makes no writes to existing marks or deployed rules');
learningAccessThrows(fn()=>$assessment->editorInventory(30,1),'Only an authorized teacher can refresh the problem catalogue');
if (in_array('--browser', $argv, true)) {
    $blocks=[['type'=>'problems','title'=>'알고리즘 묶음','items'=>[['problem'=>101],['problem'=>102]]]];
    $course=LearningClass::fromRow(['id'=>1,'name'=>'정보','workspace_sections'=>json_encode($blocks)]);
    $state=['editorWindows'=>array_fill_keys([101,102,103],['from'=>null,'until'=>null]),'courseCount'=>3,'visibleCount'=>3,
        'bundles'=>method_exists($course,'workspaceSections') ? [['title'=>'알고리즘 묶음','problems'=>[101,102]]] : [],
        'revision'=>0,'rows'=>[],'history'=>[],'historyPage'=>0,'historyMore'=>false,'rubricSources'=>['classes'=>'내 수업 루브릭']];
    $html=ClassAssessmentView::teacher(new ClassReport($course,[],[],[]),$state,'/save','','/editor.js');
    echo json_encode(['html'=>$html,'page'=>$page1,'bundles'=>method_exists($course,'workspaceSections')],JSON_THROW_ON_ERROR)."\n";
} else {
    echo "Class rubric library: private pages, exact integer levels, published count boundaries and declared maxima passed.\n";
}
