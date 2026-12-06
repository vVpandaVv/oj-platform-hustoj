<?php
declare(strict_types=1);
require __DIR__.'/service.php';
use CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1;
use OjPhysicalComputing\Addon\ChatContextProvider;

$chatAllowed=true;$queriedActors=[];
function user_can(int $id,string $cap):bool { global $chatAllowed,$queriedActors; $queriedActors[]=$id;return $chatAllowed&&$id===20; }
$chatRecords=new MemoryRecords();
$savedChat=(new \OjPhysicalComputing\Application\PracticeService($chatRecords,new Actor(10,true),new InspectRunner()))->saveExercise(reviewedExercise(fixtureExercise()));
$chatRecords->records[1]['scenarios'][1]['visible']=false;
$chatRecords->records[1]['scenarios'][1]['name']='PRIVATE_HIDDEN_CASE';
$provider=new ChatContextProvider($chatRecords);
$query=new AddonChatContextQueryV1(20,'addon.oj_physical_computing.learn','exercise','1');
$beforeReads=count($chatRecords->reads);$answer=$provider->context($query);
verify($answer!==null&&$answer->resourceId()==='1','Chat exposes the selected published problem.');
verify(count($chatRecords->reads)===$beforeReads+1,'Chat evidence uses one bounded resource read, never a roster or history scan.');
$wire=json_encode($answer->sections(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$codeSections=array_values(array_filter($answer->sections(),static fn(array $s):bool=>$s['kind']==='code'));
verify($codeSections[0]['content']===$chatRecords->records[1]['starterProject']['files']['main.ts'],'Public starter code is preserved exactly, not as a claim of editor access.');
verify(!str_contains($wire,'PRIVATE_HIDDEN_CASE')&&!str_contains($wire,'ownerId'),'Hidden scenarios and teacher ownership data never enter the evidence.');
verify(array_unique($queriedActors)===[20],'Authorization uses the explicit job actor, not a logged-in worker session.');
$chatAllowed=false;$beforeReads=count($chatRecords->reads);
verify($provider->context($query)===null&&count($chatRecords->reads)===$beforeReads,'Denied accounts cannot cause resource reads.');$chatAllowed=true;
verify($provider->context(new AddonChatContextQueryV1(21,'addon.oj_physical_computing.learn','exercise','1'))===null,'Another actor does not inherit the learner permission.');
verify($provider->context(new AddonChatContextQueryV1(20,'addon.oj_physical_computing.lessons','assignment','1'))===null,'Class assessments are not implicitly approved by the initial adapter.');
$chatRecords->records[1]['status']='draft';verify($provider->context($query)===null,'Draft or unpublished problems remain unavailable.');
$chatRecords->records[1]['status']='published';$chatRecords->records[1]['audience']=['mode'=>'groups','groupIds'=>[1]];
verify($provider->context($query)===null,'The first adapter does not bypass group or class AI policy through the public-material path.');
$chatRecords->records[1]['audience']=['mode'=>'site'];
$wrapped=new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextCallbackV1($provider->context(...),[
    'code'=>['label'=>'본인 코드','kind'=>'code'],'inputs'=>['label'=>'본인 입력','kind'=>'text'],'outputs'=>['label'=>'브라우저 관찰 출력','kind'=>'text'],
]);
$snapshot=$wrapped->snapshot($query,['code'=>'basic.showNumber(2)','inputs'=>'{"P0":1}','outputs'=>'P1=1']);
verify($snapshot!==null&&count($snapshot->sections())<=8,'Selected code and input/output observations fit the bounded DTO without losing public source text.');
verify($snapshot->visibility()==='actor_owned'&&$snapshot->ownerUserId()===20,'Selected workspace state remains private to the explicit actor.');
verify(!str_contains(json_encode($snapshot->sections()),'PRIVATE_HIDDEN_CASE'),'A workspace snapshot cannot expose hidden test scenarios.');
echo "Physical chat context: {$testChecks} checks passed (includes service regressions).\n";
