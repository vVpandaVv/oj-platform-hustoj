<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require __DIR__.'/binary-team-support.php';
use EduGames\Multiplayer\{Service,Room_Rules,Vault_State,Failure,Relay,Ticket,Socket_Relay};
use EduGames\Arcade\Vault_Rules;
use EduGames\Tests\Binary_Memory_Repository;
$checks=0;$serial=0;
function race_check(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function race_actor(int $id): array {return ['id'=>$id,'name'=>'참가자 '.$id,'manage'=>$id===100,'admin'=>false];}
function race_move(Service $service,string $code,int $uid,array $move,int $at): array {global $serial;return $service->access($code,race_actor($uid),$move+['op'=>'race-action-'.++$serial,'round'=>1],$at);}
foreach(['items','speed'] as $mode)foreach(['standard','challenge'] as $difficulty){
 $store=new Binary_Memory_Repository();$svc=new Service($store,Room_Rules::VAULT);$now=1800000000000;
 $r=$svc->create(race_actor(100),['op'=>'race-create-'.$mode.'-'.$difficulty,'vaultFormat'=>'race','itemMode'=>$mode,'mode'=>'official','teams'=>2,'capacity'=>1,'duration'=>300,'difficulty'=>$difficulty],$now);$code=$r['code'];
 foreach([7,8] as $id)race_move($svc,$code,$id,['type'=>'join'],$now);
 foreach([7,8] as $id)race_move($svc,$code,$id,['type'=>'ready','ready'=>true],$now);
 race_move($svc,$code,100,['type'=>'start'],$now);
 $a=$svc->access($code,race_actor(7),null,$now+4000);$b=$svc->access($code,race_actor(8),null,$now+4000);
 race_check($a['myTeam']!==$b['myTeam']&&count($a['board']['vaults'])===24,'individual boards and two-player start');
 $packed=$store->rooms[$code];$full=Vault_State::expand($packed);
 race_check(!empty($packed['vaultPacked'])&&$full['boards'][1]['vaults']===$full['boards'][2]['vaults'],'same problem catalog, independently stored boards');
 race_check(Vault_State::expand(json_decode(json_encode($packed,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR))==$full,'compact state survives persisted JSON');
 if($mode==='items'){
  race_move($svc,$code,7,['type'=>'item','item'=>'shuffle','targetTeam'=>2,'targetVault'=>0],$now+4010);
  $b=race_move($svc,$code,8,['type'=>'open','vault'=>0],$now+4020);
  race_check($b['board']['problem']['shuffled']&&$svc->access($code,race_actor(7),null,$now+4020)['board']['problem']===null,'opponent attack affects only its private board');
  race_move($svc,$code,8,['type'=>'item','item'=>'wrench'],$now+4030);
  race_move($svc,$code,8,['type'=>'release-vault'],$now+4040);
 }else{
  foreach([['type'=>'item','item'=>'key'],['type'=>'buy','item'=>'shield']] as $move){try{race_move($svc,$code,7,$move,$now+4010);throw new RuntimeException('speed mode accepted an item');}catch(Failure $e){race_check($e->status===403,'speed mode rejects forged item commands');}}
  race_check(array_sum($a['board']['items'])===0,'speed starts without items');
 }
 for($i=0;$i<24;$i++){
  $at=$now+5000+$i*100;$v=race_move($svc,$code,7,['type'=>'open','vault'=>$i],$at);$raw=Vault_State::expand($store->rooms[$code])['boards'][1]['vaults'][$i];
  if($v['board']['problem']['masked'])race_move($svc,$code,7,['type'=>'repair','vault'=>$i,'code'=>Vault_Rules::codes($raw)[$raw['repairIndex']]],$at+10);
  race_move($svc,$code,7,['type'=>'answer','vault'=>$i,'answer'=>$raw['mode']==='encode'?implode(' ',Vault_Rules::codes($raw)):$raw['text']],$at+20);
 }
 $result=$svc->result($code.'-1',race_actor(7));race_check($result['teams'][0]['completed']&&$result['teams'][0]['name']==='참가자 7'&&$result['teams'][0]['rank']===1,'first private-board completion wins and records the player');
 race_check($result['teams'][1]['opened']===0&&$result['config']['itemMode']===$mode,'opponent progress and game mode stay separate');
 $room=race_move($svc,$code,100,['type'=>'rematch'],$now+9000);race_check($room['status']==='lobby'&&$room['config']['teams']===2&&$room['config']['capacity']===1,'rematch restores lobby teams and capacity');
}
$store=new Binary_Memory_Repository();$svc=new Service($store,Room_Rules::VAULT);$now=1800000000000;
$r=$svc->create(race_actor(100),['op'=>'thirty-racers','vaultFormat'=>'race','mode'=>'official','teams'=>6,'capacity'=>5,'duration'=>300],$now);$code=$r['code'];
foreach(range(1,30) as $id)race_move($svc,$code,$id,['type'=>'join'],$now);
foreach(range(1,30) as $id)race_move($svc,$code,$id,['type'=>'ready','ready'=>true],$now);
race_move($svc,$code,100,['type'=>'start'],$now);$packed=$store->rooms[$code];$full=Vault_State::expand($packed);
race_check(count($full['boards'])===30,'class of 30 has 30 private boards');
$ratio=strlen(json_encode($packed))/strlen(json_encode($full));race_check($ratio<0.4,'sparse storage is less than 40 percent of expanded state');
$secret=str_repeat('race-secret-',4);$sessions=[];foreach([1,7,30] as $id)$sessions[str_pad((string)$id,24,'a')]=['ticket'=>Ticket::issue(race_actor($id),$secret,(int)($now/1000),Room_Rules::VAULT),'watch'=>0];
$sync=Socket_Relay::handle($store,['app'=>'edu-games','channel'=>'cipher-team','code'=>$code,'sessions'=>$sessions],$secret,$now+4000);
race_check(count($sync['views'])===3&&!str_contains(json_encode($sync),'vaultTemplate'),'WebSocket batch reads compact storage without exposing the template');
$shared=Room_Rules::create('XYZ234',race_actor(7),['mode'=>'practice','participate'=>true,'itemMode'=>'speed','vaultFormat'=>'shared'],$now,'shared-speed-seed',Room_Rules::VAULT);
$shared=Room_Rules::command($shared,race_actor(7),['type'=>'practice-start'],$now);
race_check(count($shared['players'])===4&&count($shared['boards'])===2&&array_sum($shared['boards'][1]['items'])===0,'shared-board speed mode keeps the cooperative roster without items');
try{Room_Rules::command($shared,race_actor(7),['type'=>'buy','item'=>'shield'],$now+4000);throw new RuntimeException('shared speed accepted buy');}catch(Failure $e){race_check($e->status===403,'shared speed also rejects purchases');}
$shared=Room_Rules::command($shared,race_actor(7),['type'=>'stop'],$now+5000);race_check($shared['summary']['ruleset']==='vault-team-speed-v1','shared speed results are distinguishable from historical item matches');
echo $checks.' vault race, fairness, attacks, speed restrictions, rematch and storage checks passed; 30-player storage ratio '.round($ratio*100)."%\n";
