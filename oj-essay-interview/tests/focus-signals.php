<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/FocusSignals.php';
use OJ\EssayInterview\FocusSignals;
$checks=0;$base=1764930000;
$assert=static function(bool $value,string $message)use(&$checks):void{if(!$value)throw new RuntimeException($message);++$checks;};
$event=static function(int $id,string $name,int $ms,?int $received=null,?string $key=null,int $detail=0)use($base):array{
    return ['id'=>$id,'event_name'=>$name,'event_key'=>$key??('f2_'.($base*1000+$ms).'_test'.$id),
        'occurred_at'=>gmdate('Y-m-d H:i:s',$base+intdiv($ms,1000)),
        'recorded_at'=>gmdate('Y-m-d H:i:s',$base+($received??intdiv($ms,1000))),'detail'=>$detail];
};
$summary=static fn(array $events,?array $presence=null,bool $ongoing=true):array=>FocusSignals::summary($events,$presence,$base+100,$ongoing);
$raw=[$event(1,'hidden',100),$event(2,'blur',200),$event(3,'fullscreen_exit',300)];
$v=$summary($raw);$assert($v['departures']===1&&$v['state']==='away','Three overlapping axes form one episode.');
$raw[]=$event(4,'visible',400);$raw[]=$event(5,'focus',500);
$assert($summary($raw)['state']==='away','Recovering two axes does not clear the outstanding fullscreen exit.');
$raw[]=$event(6,'fullscreen_enter',600);$v=$summary($raw);
$assert($v['state']==='present'&&$v['lastReturnAt']!==null,'All relevant recovery axes close one episode.');
$raw[]=$event(7,'hidden',700);
$assert($summary($raw)['departures']===2,'A genuine new episode within the same second is not artificially merged.');
$ordered=[$event(1,'presence_return',800,null,'p2_'.($base*1000+800).'_abcdef'),$event(3,'hidden',200,60),$event(2,'blur',100,60)];
$v=$summary($ordered);$assert($v['departures']===1&&$v['state']==='present'&&$v['lastEventId']===3,'Late same-second raw observations precede the precise normalized return.');
$assert($v['delayedEvents']===2,'Late delivery is an independent observation, never an extra departure.');
$legacy=[$event(1,'hidden',0,null,'legacy-hidden'),$event(2,'visible',0,null,'legacy-visible')];
$assert($summary($legacy)['state']==='present','Legacy same-second observations have deterministic database-ID order.');
$legacy[0]['event_key']='f2_'.(($base+50)*1000+100).'_badclock';
$assert($summary($legacy)['state']==='present','An ID timestamp inconsistent with occurred_at is not used for ordering.');
$assert($summary([])['state']==='unknown'&&$summary([])['connection']==='unknown','No observations imply neither presence nor a disconnected student.');
$seen=['known'=>false,'mask'=>0,'observedAt'=>$base+99,'lastSeen'=>$base+99];
$assert($summary([],$seen)['state']==='unknown'&&$summary([],$seen)['connection']==='recent','Heartbeat without a state snapshot proves contact, not focus.');
$seen['known']=true;
$assert($summary([],$seen)['state']==='present','A complete present snapshot is a focus observation.');
$seen['lastSeen']=$base+54;
$assert($summary([],$seen)['connection']==='delayed','Contact older than 45 seconds is delayed, independent of focus.');
$assert($summary($raw,$seen,false)['state']==='unknown'&&$summary($raw,$seen,false)['connection']==='unknown','Finished attempts never retain a live away/disconnection warning.');
$v=$summary([$event(1,'paste',100,null,null,42)]);
$assert($v['departures']===0&&$v['state']==='unknown','Paste is not a focus transition.');
$good=['hidden'=>false,'focused'=>true,'fullscreen'=>false,'fullscreenRequired'=>false];
$assert(FocusSignals::validState($good),'Four exact boolean state fields are valid.');
$good['focused']=1;$assert(!FocusSignals::validState($good),'Integer truthiness is not a boolean observation.');
$paired=[$event(1,'blur',100),$event(2,'hidden',200),$event(3,'focus',250),$event(4,'visible',300)];
$parent=$paired[3]['event_key'];$paired[]=$event(5,'presence_away',300,null,'p2_'.($base*1000+300).'_'.substr(hash('sha256',$parent.':presence_away:4'),0,32),4);
$assert($summary($paired)['departures']===1&&$summary($paired)['state']==='away','A raw recovery and its exact snapshot correction are one atomic observation, not a phantom second departure.');
$windowed=[$event(1,'fullscreen_exit',100)];$parent=$windowed[0]['event_key'];
$windowed[]=$event(2,'presence_return',100,null,'p2_'.($base*1000+100).'_'.substr(hash('sha256',$parent.':presence_return:0'),0,32));
$assert($summary($windowed)['departures']===0&&$summary($windowed)['state']==='present','A non-required fullscreen exit and its exact normalization never create an intermediate departure.');
$sameMs=[$event(1,'hidden',100),$event(2,'visible',100),$event(3,'hidden',100)];
$assert($summary($sameMs)['departures']===2,'Independent observations in the exact same millisecond remain separate by stable ID.');
echo "Focus signal aggregation: {$checks} checks passed.\n";
