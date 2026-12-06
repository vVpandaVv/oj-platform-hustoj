<?php
declare(strict_types=1);
if(!extension_loaded('pdo_sqlite')){$p=proc_open([PHP_BINARY,'-d','extension=pdo_sqlite',__FILE__],[STDIN,STDOUT,STDERR],$pipes);exit(proc_close($p));}
// Actual ClassService/SQL/ClassWorkspace. Only the child catalog protocol is substituted here.
require dirname(__DIR__).'/Fixtures/class-workspace-ui.php';
use CodingPanda\OjPlatform\Kernel\Addon\ParticipationParentResources;
$count=0;$assert=static function(bool $v,string $name)use(&$count):void{if(!$v){throw new RuntimeException('FAIL '.$name);}++$count;echo 'OK '.$name."\n";};
$deny=static function(callable $fn,string $name)use($assert):void{try{$fn();}catch(DomainException){$assert(true,$name);return;}throw new RuntimeException('Expected rejection '.$name);};
$url='/oj-addons/oj-concept-lab?design=8&lab_owner=3&lab_ticket=fixture-exact';
$catalog->labels=['oj-concept-lab'=>'개념 실습'];$catalog->overrides['r1']=['ref'=>'design:8','url'=>$url];
$sections=[['title'=>'배정한 설계','items'=>[['provider'=>'oj-concept-lab','ref'=>'design:8']]]];$q=$pdo->prepare('UPDATE classes SET workspace_sections=? WHERE id=205');$q->execute([json_encode($sections,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
$parent=new ParticipationParentResources($classes,$workspace);$context=['source'=>'core-classes','assignment'=>205,'deployment'=>1,'student'=>5,'attempt'=>'actual-generation'];
$resource=['source'=>'oj-concept-lab','kind'=>'design','id'=>'8','revision'=>hash('sha256','child-native-definition'),'operations'=>['view']];
$proof=$parent(5,$context,$resource,205);
$assert($proof['url']===$url&&$proof['ref']==='design:8'&&$proof['ownerId']===3&&$proof['classId']===205&&$proof['parentContext']===$context,'actual class assignment resolves exact original private child URL and actor context');
$query=end($catalog->queries);$assert($query['actor_id']===5&&$query['class_id']===205&&!$query['teacher']&&$query['scope']==='resolve'&&$query['ref']==='design:8'&&$query['limit']===1,'original child resolver receives authoritative class and learner, no arbitrary catalog scan');
$before=count($catalog->queries);$deny(fn()=>$parent(5,array_replace($context,['assignment'=>206]),$resource,205),'wrong native parent assignment cannot claim real class proof');$assert(count($catalog->queries)===$before,'parent mismatch is rejected before child resolver or ticket request');
$deny(fn()=>$parent(5,array_replace($context,['student'=>6]),$resource,205),'other learner cannot reuse parent context');
$deny(fn()=>$parent(6,array_replace($context,['student'=>6]),$resource,205),'nonmember cannot obtain assigned private child proof');
$unassigned=$resource;$unassigned['id']='9';$deny(fn()=>$parent(5,$context,$unassigned,205),'teacher-owned but unassigned design is not a class resource');
$catalog->on=false;$deny(fn()=>$parent(5,$context,$resource,205),'disabled original child provider remains denied');$catalog->on=true;
$catalog->overrides['r1']['url']='/oj-addons/oj-concept-lab?design=8&lab_ticket=fixture-exact';$deny(fn()=>$parent(5,$context,$resource,205),'missing original private owner provenance fails closed');
echo 'PASS '.$count." actual ClassWorkspace parent proof checks (child catalog protocol fixture)\n";
