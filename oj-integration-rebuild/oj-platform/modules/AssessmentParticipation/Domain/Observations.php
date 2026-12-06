<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain;
use DomainException;

/** A raw event and its complete snapshot are folded atomically before counting an episode. */
final class Observations
{
    private const AXES=['hidden'=>[1,true],'visible'=>[1,false],'blur'=>[2,true],'focus'=>[2,false],'fullscreen_exit'=>[4,true],'fullscreen_enter'=>[4,false]];
    public static function mask(array $state):int{return ($state['hidden']?1:0)|(!$state['focused']?2:0)|($state['fullscreenRequired']&&!$state['fullscreen']?4:0);}
    public static function snapshot(mixed $state):array
    {
        if(!is_array($state)||count($state)!==4){throw new DomainException('화면 관측 형식을 확인하세요.',400);}
        foreach(['hidden','focused','fullscreen','fullscreenRequired']as$key){if(!is_bool($state[$key]??null)){throw new DomainException('화면 관측 값은 boolean이어야 합니다.',400);}}
        return $state;
    }
    public static function event(array $value,string $collector,int $now):array
    {
        $kind=$value['kind']??$value['event']??null;$id=$value['id']??$value['eventId']??null;$at=$value['occurredAt']??null;
        if(!is_string($kind)||(!isset(self::AXES[$kind])&&$kind!=='snapshot')||!is_string($id)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,159}$/D',$id)
            ||!is_string($at)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D',$at)){throw new DomainException('관측 종류·시각·재전송 ID를 확인하세요.',400);}
        try{$micros=(int)round((float)(new \DateTimeImmutable($at))->format('U.u')*1000000);}catch(\Throwable){throw new DomainException('관측 시각이 유효하지 않습니다.',400);}
        if($micros<0||$micros>($now+300)*1000000){throw new DomainException('기기 시각을 확인하세요.',400);}
        $state=self::snapshot($value['state']??null);
        // Event fact wins its own axis if a pagehide/focus callback races the DOM snapshot.
        if($kind==='hidden'){$state['hidden']=true;}elseif($kind==='visible'){$state['hidden']=false;}
        elseif($kind==='blur'){$state['focused']=false;}elseif($kind==='focus'){$state['focused']=true;}
        elseif($kind==='fullscreen_enter'){$state['fullscreen']=true;}
        elseif($kind==='fullscreen_exit'){$state['fullscreen']=false;}
        $handoff=$value['handoff']??null;if($handoff!==null&&(!is_string($handoff)||!preg_match('/^[a-f0-9]{64}$/D',$handoff))){throw new DomainException('자료 연결 관측을 확인하세요.',400);}
        $event=['id'=>$id,'collector'=>$collector,'kind'=>$kind,'observedMicros'=>$micros,'state'=>$state,'handoff'=>$handoff];
        if(isset($value['order'])){if(!is_int($value['order'])||$value['order']<1||$value['order']>9007199254740991){throw new DomainException('관측 순서를 확인하세요.',400);}$event['observationOrder']=$value['order'];}
        $event['hash']=Context::key($event);$event['receivedMicros']=$now*1000000;return $event;
    }
    public static function summary(array $events,array $collectors,int $now,bool $active,bool $monitoring,array $allowedHandoffs=[]):array
    {
        if(!$monitoring){return ['state'=>'disabled','departures'=>null,'lastDepartureAt'=>null,'lastReturnAt'=>null,'lastSeenAt'=>null,'connection'=>'unknown','lastEventId'=>null,'delayedEvents'=>0,'collectors'=>[]];}
        usort($events,static fn($a,$b)=>strcmp($a['collector'],$b['collector'])?:($a['observedMicros']<=>$b['observedMicros'])?:((isset($a['observationOrder'],$b['observationOrder']))?($a['observationOrder']<=>$b['observationOrder']):(($a['sequence']??0)<=>($b['sequence']??0))));
        $tabs=[];$lastId=0;$delayed=0;
        foreach($events as$e){
            $key=$e['collector'];$t=$tabs[$key]??['collector'=>$key,'known'=>false,'mask'=>0,'departures'=>0,'lastDepartureAt'=>null,'lastReturnAt'=>null,'allowedEpisode'=>false,'lastObservationAt'=>null];
            $mask=self::mask($e['state']);$tool=($e['toolAuthorized']??false)&&!$e['state']['hidden'];if($tool){$mask&=~2;}$t['toolPending']=$tool&&$mask===0;$lastId=max($lastId,(int)($e['sequence']??0));
            if($e['receivedMicros']-$e['observedMicros']>45000000){++$delayed;}
            if(!$t['mask']&&$mask){$t['allowedEpisode']=isset($allowedHandoffs[$e['handoff']??''])&&$allowedHandoffs[$e['handoff']]['sourceCollector']===$key;if(!$t['allowedEpisode']){++$t['departures'];$t['lastDepartureAt']=self::stamp($e['observedMicros']);}}
            if($t['mask']&&!$mask){if(!$t['allowedEpisode']){$t['lastReturnAt']=self::stamp($e['observedMicros']);}$t['allowedEpisode']=false;}
            $t['mask']=$mask;$t['known']=true;$t['lastObservationAt']=$e['observedMicros'];$t['lastObservationOrder']=$e['observationOrder']??0;$tabs[$key]=$t;
        }
        $seen=null;$departures=0;$lastDeparture=null;$lastReturn=null;$public=[];$states=[];
        foreach($collectors as$c){$key=$c['collector'];$t=$tabs[$key]??['collector'=>$key,'known'=>false,'mask'=>0,'departures'=>0,'lastDepartureAt'=>null,'lastReturnAt'=>null,'allowedEpisode'=>false,'lastObservationAt'=>null];$seen=max($seen??0,$c['seenAt']);$t['seenAt']=$c['seenAt'];
            if(isset($c['state'])&&($t['lastObservationAt']===null||[$t['lastObservationAt'],$t['lastObservationOrder']??0]<=[$c['observedMicros']??0,$c['observationOrder']??0]||$t['lastObservationAt']>($now+5)*1000000)){$t['mask']=self::mask($c['state']);$tool=($c['toolAuthorized']??false)&&!$c['state']['hidden'];if($tool){$t['mask']&=~2;}$t['toolPending']=$tool&&$t['mask']===0;$t['known']=true;if(!$t['mask']){$t['allowedEpisode']=false;}}
            $tabs[$key]=$t;}
        foreach($tabs as$t){$departures+=$t['departures'];$lastDeparture=max($lastDeparture??'',$t['lastDepartureAt']??'')?:null;$lastReturn=max($lastReturn??'',$t['lastReturnAt']??'')?:null;
            $future=isset($t['lastObservationAt'])&&$t['lastObservationAt']>($now+5)*1000000&&!isset($t['seenAt']);
            $state=!$active||!$t['known']||$future?'unknown':($t['allowedEpisode']?'allowed_resource':($t['mask']?'away':(($t['toolPending']??false)?'tool_pending':'present')));
            $connection=!$active||!isset($t['seenAt'])?'unknown':($now-$t['seenAt']>45?'delayed':'recent');
            $public[]=['id'=>$t['collector'],'state'=>$state,'lastSeenAt'=>isset($t['seenAt'])?Policy::stamp($t['seenAt']):null,'connection'=>$connection];$states[]=$state;
        }
        $state=!$active||!$states?'unknown':(in_array('present',$states,true)?'present':(in_array('allowed_resource',$states,true)?'allowed_resource':(in_array('tool_pending',$states,true)?'tool_pending':(in_array('unknown',$states,true)?'unknown':'away'))));
        return ['state'=>$state,'departures'=>$departures,'lastDepartureAt'=>$lastDeparture,'lastReturnAt'=>$lastReturn,'lastSeenAt'=>$seen===null?null:Policy::stamp($seen),
            'connection'=>!$active||$seen===null?'unknown':($now-$seen>45?'delayed':'recent'),'lastEventId'=>$lastId?:null,'delayedEvents'=>$delayed,'collectors'=>$public];
    }
    private static function stamp(int $micros):string{return Policy::stamp(intdiv($micros,1000000));}
}
