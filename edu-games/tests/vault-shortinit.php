<?php
declare(strict_types=1);

// Deliberately omit bootstrap.php: SHORTINIT has no translations or plugin URL helpers.
define('SHORTINIT', true);
define('EDU_GAMES_PATH', dirname(__DIR__).'/');
require EDU_GAMES_PATH.'src/Core/Autoloader.php';
EduGames\Core\Autoloader::register();
require __DIR__.'/binary-team-support.php';

use EduGames\Arcade\Vault_Rules;
use EduGames\Multiplayer\{Service,Relay,Room_Rules,Socket_Relay,Ticket};
use EduGames\Tests\Binary_Memory_Repository;

$checks=0;
function relay_check(bool $ok,string $label): void {
    global $checks;
    if(!$ok)throw new RuntimeException($label);
    $checks++;
}
relay_check(!function_exists('__')&&!function_exists('plugins_url'),'fixture contains no full WordPress helpers');
$secret=str_repeat('relay-key-',5);$now=1800000000000;
$actor=['id'=>7,'name'=>'학생','manage'=>false,'admin'=>false];
foreach(['standard','challenge'] as $difficulty){
    $store=new Binary_Memory_Repository();$service=new Service($store,Room_Rules::VAULT);
    $room=$service->create($actor,['op'=>'create-'.$difficulty,'teams'=>2,'capacity'=>2,'duration'=>120,'difficulty'=>$difficulty,'participate'=>true,'mode'=>'practice'],$now);
    relay_check($room['status']==='lobby','room creation before start works');
    $ticket=Ticket::issue($actor,$secret,(int)($now/1000),Room_Rules::VAULT);
    $payload=['game'=>Room_Rules::VAULT,'ticket'=>$ticket,'code'=>$room['code'],'watch'=>0];
    $start=['type'=>'practice-start','round'=>1,'op'=>'start-'.$difficulty];
    $view=Relay::handle($store,$payload+['command'=>$start],$secret,$now+10);
    relay_check($view['status']==='playing'&&count($view['board']['vaults'])===24,'lightweight relay starts a complete vault board');
    relay_check(count($view['players'])===4&&$view['codebook']['A']==='01'&&$view['codebook'][' ']==='00','bots and unchanged codebook are available');
    relay_check(Relay::handle($store,$payload+['command'=>$start],$secret,$now+20)['status']==='playing','retry of the same start is idempotent');
    $view=Relay::handle($store,$payload+['command'=>['type'=>'open','vault'=>0,'round'=>1,'op'=>'open-'.$difficulty]],$secret,$now+4010);
    relay_check($view['board']['active']===0&&count($view['board']['problem']['packets'])>0,'opening a vault renders packets without translations');
    $raw=$store->rooms[$room['code']]['boards'][1]['vaults'][0];
    relay_check($view['board']['problem']['packets'][0]['value']===Vault_Rules::codes($raw)[0],'packet codes retain their original mapping');
    $released=Relay::handle($store,$payload+['command'=>['type'=>'release-vault','round'=>1,'op'=>'release-'.$difficulty]],$secret,$now+4011);
    relay_check($released['board']['active']===null&&isset($store->rooms[$room['code']]),'host releases a vault without deleting the practice room');
    Relay::handle($store,$payload+['command'=>['type'=>'open','vault'=>0,'round'=>1,'op'=>'reopen-'.$difficulty]],$secret,$now+4012);
    $client=str_repeat('a',24);
    $sync=['app'=>'edu-games','channel'=>'cipher-team','code'=>$room['code'],'sessions'=>[$client=>['ticket'=>$ticket,'watch'=>0]],
        'action'=>['client'=>$client,'command'=>['type'=>'answer','vault'=>0,'answer'=>$raw['text'],'round'=>1,'op'=>'answer-'.$difficulty]]];
    $reply=Socket_Relay::handle($store,$sync,$secret,$now+4020);
    relay_check($reply['reply']['ok']&&$reply['views'][$client]['data']['board']['correct']===1,'WebSocket callback accepts a correct answer in SHORTINIT');
    relay_check($reply['reply']['data']['board']['score']===100,'team scoring is unchanged');
    $copy=json_decode(json_encode($store->rooms[$room['code']],JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
    $store->rooms[$room['code']]=$copy;
    relay_check(Relay::handle($store,$payload,$secret,$now+4030)['board']['correct']===1,'stored room can be polled after a JSON round trip');
    $finish=Relay::handle($store,$payload+['command'=>['type'=>'stop','round'=>1,'op'=>'finish-'.$difficulty]],$secret,$now+4040);
    relay_check($finish['status']==='finished'&&$service->result($room['code'].'-1',$actor)['teams'][0]['score']===100,'completion and result records survive the lightweight path');

    $store=new Binary_Memory_Repository();$service=new Service($store,Room_Rules::VAULT);
    $teacher=['id'=>100,'name'=>'교사','manage'=>true,'admin'=>false];
    $room=$service->create($teacher,['op'=>'official-'.$difficulty,'teams'=>2,'capacity'=>2,'duration'=>120,'difficulty'=>$difficulty,'participate'=>false,'mode'=>'official','assignment'=>'auto'],$now);
    $students=[];
    foreach(range(7,10) as $id){
        $student=array_replace($actor,['id'=>$id]);
        $studentPayload=['game'=>Room_Rules::VAULT,'ticket'=>Ticket::issue($student,$secret,(int)($now/1000),Room_Rules::VAULT),'code'=>$room['code'],'watch'=>0];
        Relay::handle($store,$studentPayload+['command'=>['type'=>'join','op'=>'student-join-'.$id]],$secret,$now+10);
        $students[$id]=$studentPayload;
    }
    foreach($students as $id=>$studentPayload){
        Relay::handle($store,$studentPayload+['command'=>['type'=>'ready','ready'=>true,'round'=>1,'op'=>'student-ready-'.$id]],$secret,$now+20);
    }
    $control=$teacher+['scope'=>'control','room'=>$room['code']];
    $controlPayload=['game'=>Room_Rules::VAULT,'ticket'=>Ticket::issue($control,$secret,(int)($now/1000),Room_Rules::VAULT),'code'=>$room['code'],'watch'=>0];
    $overview=Relay::handle($store,$controlPayload+['command'=>['type'=>'start','round'=>1,'op'=>'teacher-start']],$secret,$now+30);
    relay_check($overview['status']==='playing'&&$overview['overview']&&count($overview['teams'])===2,'teacher starts an official match from the lobby without translations');
    foreach($store->rooms[$room['code']]['boards'] as $board)relay_check(count($board['vaults'])===24,'official match creates a complete board for each team');
    $studentView=$service->access($room['code'],$actor,null,$now+40);
    relay_check(count($studentView['board']['vaults'])===24&&$studentView['codebook']['Z']==='26','student receives the official board after the teacher starts');
    $studentPayload=$students[$actor['id']];
    Relay::handle($store,$studentPayload+['command'=>['type'=>'open','vault'=>0,'round'=>1,'op'=>'student-opens-vault']],$secret,$now+4010);
    $released=Relay::handle($store,$studentPayload+['command'=>['type'=>'release-vault','round'=>1,'op'=>'student-releases-vault']],$secret,$now+4020);
    relay_check($released['board']['active']===null&&$released['status']==='playing'&&count($released['players'])===4,'non-host student can release only the vault in an official match');
}
relay_check(!function_exists('__')&&!function_exists('plugins_url'),'no fake WordPress translation functions were introduced');
echo $checks." vault SHORTINIT relay, socket, scoring and result checks passed\n";
