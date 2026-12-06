<?php
declare(strict_types=1);
require __DIR__.'/reader-wordpress.php';
use ReadContents\Library\Editor\Storage\ContentRepository;
use ReadContents\Library\Addon\ParticipationResources as Resources;
function get_current_user_id(): int { return $GLOBALS['participationReader'] ?? 7; }
$readerExtraCapabilities['oj_access_console']=true;
$repo=new ContentRepository(); $tree=[]; $parent=null;
foreach(['topic','chapter','section','lesson'] as $kind){
    $tree[$kind]=$repo->createNode(['type'=>$kind,'slug'=>'participation-'.$kind,'title'=>'참여 '.$kind,'status'=>'published','parentId'=>$parent]);
    $parent=$tree[$kind]->id;
}
$other=$repo->createNode(['type'=>'lesson','slug'=>'unselected-lesson','title'=>'선택 밖 원문','status'=>'published','parentId'=>$tree['section']->id]);
$repo->saveLessonDocument($tree['lesson']->id,['plateValue'=>[['type'=>'p','children'=>[['text'=>'학생 원문 그대로']]]],'revision'=>1]);
$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void{readerCheck($ok,$message);++$checks;echo "RESOURCE OK $message\n";};
$reject=static function(callable $fn,int $status)use($check):void{try{$fn();}catch(DomainException $e){$check($e->getCode()===$status,'Exact rejection '.$status);return;}throw new RuntimeException('Expected resource rejection');};
$choices=Resources::query(7,[],'choices',['query'=>['limit'=>2]]);
$check(count($choices['items'])===2&&$choices['nextCursor']==='2','Bounded teacher picker');
$next=Resources::query(7,[],'choices',['query'=>['cursor'=>'2','limit'=>2]]);
$check(!array_intersect(array_column($choices['items'],'id'),array_column($next['items'],'id')),'Cursor preserves distinct nodes');
$ref=Resources::query(7,['kind'=>'lesson','id'=>$tree['lesson']->id],'resolve')['resource'];
$check($ref['operations']===['view'],'Only read permission is exposed');
$request=['kind'=>'route','key'=>'addon.readcontents_library.topic','method'=>'GET','parameters'=>['topic_id'=>$tree['lesson']->slug],'query'=>['lesson_id'=>$tree['lesson']->id]];
$check(Resources::query(7,$ref,'request',['request'=>$request])['requestAllowed'],'Exact native lesson route');
$request['query']['lesson_id']=$other->id;$request['parameters']['topic_id']=$other->slug;
$check(!Resources::query(7,$ref,'request',['request'=>$request])['requestAllowed'],'Another lesson cannot borrow an exception');
$request=['kind'=>'route','key'=>'addon.readcontents_library.topic_overview','method'=>'GET','parameters'=>['topic_slug'=>$tree['topic']->slug],'query'=>['topic_id'=>$tree['topic']->id]];
$check(!Resources::query(7,$ref,'request',['request'=>$request])['requestAllowed'],'Lesson selection does not grant whole book');
$chapter=Resources::query(7,['kind'=>'chapter','id'=>$tree['chapter']->id],'resolve')['resource'];
$request['query']['unit_id']=$tree['chapter']->id;
$check(Resources::query(7,$chapter,'request',['request'=>$request])['requestAllowed'],'Chapter exact subtree remains available');
$request['query']['unit_id']=$tree['topic']->id;
$check(!Resources::query(7,$chapter,'request',['request'=>$request])['requestAllowed'],'Chapter cannot expand to its ancestor');
$request['method']='POST';$check(!Resources::query(7,$chapter,'request',['request'=>$request])['requestAllowed'],'Mutation cannot borrow viewing permission');
$reject(static fn()=>Resources::query(8,$ref,'open'),403);
$bad=$ref;$bad['operations']=['download'];$reject(static fn()=>Resources::query(7,$bad,'open'),403);
$repo->updateNode($tree['section']->id,['status'=>'draft']);$reject(static fn()=>Resources::query(7,$ref,'open'),403);
$repo->updateNode($tree['section']->id,['status'=>'published']);
$doc=$repo->getLessonDocument($tree['lesson']->id);$repo->saveLessonDocument($tree['lesson']->id,['plateValue'=>[['type'=>'p','children'=>[['text'=>'공개된 새 판']]]],'revision'=>$doc->revision]);
$reject(static fn()=>Resources::query(7,$ref,'open'),409);
$check(Resources::collector(7)==='','Ordinary reading never invents an assessment attempt');
echo "Participation reading resources: $checks checks passed.\n";
