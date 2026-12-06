<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use WP_Error;

/** Observation summaries only: never an attendance, cheating or forced-disconnection verdict. */
final class FocusSignals
{
    private const CHANGES = ['hidden'=>[1,true], 'visible'=>[1,false], 'blur'=>[2,true], 'focus'=>[2,false],
        'fullscreen_exit'=>[4,true], 'fullscreen_enter'=>[4,false]];
    public const STALE_SECONDS = 45;

    public static function validState(mixed $state): bool
    {
        if (!is_array($state) || count($state) !== 4) { return false; }
        foreach (['hidden','focused','fullscreen','fullscreenRequired'] as $key) {
            if (!array_key_exists($key,$state) || !is_bool($state[$key])) { return false; }
        }
        return true;
    }

    private static function mask(array $state): int
    {
        return ($state['hidden'] ? 1 : 0) | (!$state['focused'] ? 2 : 0)
            | ($state['fullscreenRequired'] && !$state['fullscreen'] ? 4 : 0);
    }

    private static function time(mixed $value): ?float
    {
        if (!is_string($value) || $value === '') { return null; }
        try { return (float) (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format('U.u'); }
        catch (\Exception) { return null; }
    }

    private static function stamp(?float $value): ?string
    {
        return $value === null ? null : gmdate('Y-m-d\TH:i:s\Z',(int)$value);
    }

    private static function observedAt(array $event): ?float
    {
        $at=self::time($event['occurred_at'] ?? null) ?? self::time($event['recorded_at'] ?? null);
        $key=$event['event_key'] ?? '';
        $normalized=in_array($event['event_name'] ?? '',['presence_away','presence_return'],true);
        $pattern=$normalized ? '/\Ap2_([0-9]{10,16})_[a-f0-9]+\z/' : '/\Af2_([0-9]{10,16})_[A-Za-z0-9_-]+\z/';
        if ($at!==null && preg_match($pattern,$key,$match) && intdiv((int)$match[1],1000)===(int)$at) {
            return (int)$match[1]/1000;
        }
        return $at;
    }

    private static function apply(int $mask, array $event): int
    {
        $name = $event['event_name'] ?? '';
        if ($name === 'presence_return') { return 0; }
        if ($name === 'presence_away') { return max(1,min(7,(int)($event['detail'] ?? 1))); }
        if (!isset(self::CHANGES[$name])) { return $mask; }
        [$bit,$away] = self::CHANGES[$name];
        return $away ? $mask | $bit : $mask & ~$bit;
    }

    private static function replay(array $events): array
    {
        // Link corrections to their exact parent ID, never to every event sharing a timestamp.
        $normalized=[];
        foreach($events as $index=>$event){
            if(in_array($event['event_name'] ?? '',['presence_away','presence_return'],true)
                && preg_match('/\Ap2_[0-9]{10,16}_([a-f0-9]{32})\z/',$event['event_key'] ?? '',$match)){
                $normalized[$match[1]]=$index;
            }
        }
        $consumed=[];
        foreach($events as $index=>$event){
            if(!isset(self::CHANGES[$event['event_name'] ?? '']) && ($event['event_name'] ?? '')!=='paste'){continue;}
            for($mask=0;$mask<=7;++$mask){
                $name=$mask ? 'presence_away' : 'presence_return';
                $hash=substr(hash('sha256',($event['event_key'] ?? '').':'.$name.':'.$mask),0,32);
                if(!isset($normalized[$hash])){continue;}
                $correction=$normalized[$hash];$row=$events[$correction];
                if(($row['event_name'] ?? '')!==$name || (int)($row['detail'] ?? 0)!==$mask
                    || abs((self::observedAt($event) ?? 0)-(self::observedAt($row) ?? 0))>=1){continue;}
                $events[$index]['_correction']=$row;$consumed[$correction]=true;break;
            }
        }
        foreach($consumed as $index=>$_){$events[$index]['_consumed']=true;}
        usort($events,static function(array $a,array $b): int {
            $at = self::observedAt($a) ?? 0;
            $bt = self::observedAt($b) ?? 0;
            return $at <=> $bt ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
        });
        $result = ['mask'=>0,'known'=>false,'observedAt'=>null,'departures'=>0,'lastDepartureAt'=>null,
            'lastReturnAt'=>null,'lastEventId'=>null,'delayedEvents'=>0,'pastes'=>0,'pastedChars'=>0];
        foreach ($events as $event) {
            $id=(int)($event['id'] ?? 0);
            if ($id>0) { $result['lastEventId']=max($result['lastEventId'] ?? 0,$id); }
            if(!empty($event['_consumed'])){continue;}
            $at=self::observedAt($event);
            $received=self::time($event['recorded_at'] ?? null);
            if (!in_array($event['event_name'] ?? '',['presence_away','presence_return'],true)
                && (!empty($event['received_after_grade']) || ($at!==null && $received!==null && $received-$at>self::STALE_SECONDS))) {
                ++$result['delayedEvents'];
            }
            if (($event['event_name'] ?? '')==='paste') {
                ++$result['pastes'];$result['pastedChars']+=max(0,(int)($event['detail'] ?? 0));
                if(!isset($event['_correction'])){continue;}
            }
            if (!isset(self::CHANGES[$event['event_name'] ?? '']) && !in_array($event['event_name'] ?? '',['presence_away','presence_return'],true)
                && !isset($event['_correction'])) { continue; }
            $mask=self::apply($result['mask'],$event);
            if(isset($event['_correction'])){$mask=self::apply($mask,$event['_correction']);}
            if (!$result['mask'] && $mask) { ++$result['departures'];$result['lastDepartureAt']=$at; }
            if ($result['mask'] && !$mask) { $result['lastReturnAt']=$at; }
            $result['mask']=$mask;$result['known']=true;$result['observedAt']=$at;
        }
        return $result;
    }

    public static function summary(array $events, ?array $presence=null, ?int $now=null, bool $ongoing=true): array
    {
        $result=self::replay($events);$now??=time();
        $future=($result['observedAt'] ?? 0)>$now+300;
        if ($presence!==null && !empty($presence['known']) && isset($presence['observedAt'],$presence['mask'])
            && $presence['observedAt']<=$now+300 && ($future || $presence['observedAt']>=($result['observedAt'] ?? 0))) {
            $result['known']=true;$result['mask']=(int)$presence['mask'];
            $future=false;
        }
        $seen=isset($presence['lastSeen']) ? (float)$presence['lastSeen'] : null;
        return ['state'=>!$ongoing || !$result['known'] || $future ? 'unknown' : ($result['mask'] ? 'away' : 'present'),
            'departures'=>$result['departures'],'lastDepartureAt'=>self::stamp($result['lastDepartureAt']),
            'lastReturnAt'=>self::stamp($result['lastReturnAt']),'lastSeenAt'=>self::stamp($seen),
            'connection'=>!$ongoing || $seen===null ? 'unknown' : ($now-$seen>self::STALE_SECONDS ? 'delayed' : 'recent'),
            'lastEventId'=>$result['lastEventId'],'delayedEvents'=>$result['delayedEvents']];
    }

    private static function key(int $session): string { return 'ojei_presence_'.$session; }

    private static function presence(int $session): ?array
    {
        $value=function_exists('get_transient') ? get_transient(self::key($session)) : false;
        return is_array($value) ? $value : null;
    }

    public static function remember(int $session,array $presence): void
    {
        $current=self::presence($session);
        if ($current!==null && (($current['watermark'] ?? 0)>($presence['watermark'] ?? 0)
            || (($current['watermark'] ?? 0)===($presence['watermark'] ?? 0) && ($current['observedAt'] ?? 0)>($presence['observedAt'] ?? 0)))) { return; }
        if (isset($current['lastSeen'])) { $presence['lastSeen']=max($current['lastSeen'],$presence['lastSeen'] ?? 0); }
        if (function_exists('set_transient')) { set_transient(self::key($session),$presence,172800); }
    }

    /** Caller supplies already-authorized, exact session IDs; one raw-event query, never a per-student SQL loop. */
    public static function forSessions(array $sessions, ?int $now=null): array|WP_Error
    {
        global $wpdb;
        if (!$sessions) { return []; }
        $ids=array_values(array_unique(array_map(static fn(array $row):int=>(int)$row['id'],$sessions)));
        $rows=$wpdb->get_results('SELECT id,session_id,event_key,event_name,detail,recorded_at,occurred_at,received_after_grade FROM '
            .$wpdb->prefix.'oj_essay_events WHERE session_id IN ('.implode(',',$ids).') ORDER BY id',ARRAY_A);
        if ($wpdb->last_error) { return Store::dbError(); }
        $bySession=[];
        foreach ($rows as $event) { $bySession[(int)$event['session_id']][]=$event; }
        if (function_exists('wp_prime_option_caches')) {
            $options=[];foreach($ids as $id){$options[]='_transient_'.self::key($id);$options[]='_transient_timeout_'.self::key($id);}
            wp_prime_option_caches($options);
        }
        $out=[];
        foreach ($sessions as $session) {
            $id=(int)$session['id'];$events=$bySession[$id] ?? [];$raw=self::replay($events);
            $presence=self::presence($id);
            if ($presence!==null && ($presence['watermark'] ?? -1)!==($raw['lastEventId'] ?? 0)) { unset($presence['mask'],$presence['observedAt'],$presence['known']); }
            $ongoing=in_array($session['status'],['active','pending','processing'],true)
                && in_array(Store::window($session,$now),['open','grace'],true);
            $out[$id]=['focus'=>self::summary($events,$presence,$now,$ongoing),
                'pastes'=>$raw['pastes'],'pastedChars'=>$raw['pastedChars']];
        }
        return $out;
    }

    /** Heartbeats are transient; only a genuinely changed, normalized observation gets an idempotent transition row. */
    public static function observe(array $session,string $event,string $eventId,?string $occurredAt,?array $state,int $now): array|WP_Error
    {
        global $wpdb;
        $id=(int)$session['id'];$cache=self::presence($id);
        $watermark=(int)$wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM '.$wpdb->prefix.'oj_essay_events WHERE session_id=%d',$id));
        if ($wpdb->last_error) { return Store::dbError(); }
        if ($cache===null || ($cache['watermark'] ?? -1)!==$watermark) {
            $events=$wpdb->get_results($wpdb->prepare('SELECT id,event_key,event_name,detail,recorded_at,occurred_at,received_after_grade FROM '
                .$wpdb->prefix.'oj_essay_events WHERE session_id=%d ORDER BY id',$id),ARRAY_A);
            if ($wpdb->last_error) { return Store::dbError(); }
            $raw=self::replay($events);$cache=['mask'=>$raw['mask'],'known'=>$raw['known'],'observedAt'=>$raw['observedAt'] ?? 0]
                + (isset($cache['lastSeen']) ? ['lastSeen'=>$cache['lastSeen']] : []);
        }
        if (($cache['observedAt'] ?? 0)>$now+300) { $cache['mask']=0;$cache['known']=false;$cache['observedAt']=0; }
        $at=self::time($occurredAt) ?? (float)$now;
        if ($at>=($cache['observedAt'] ?? 0)) {
            $mask=self::apply((int)($cache['mask'] ?? 0),['event_name'=>$event]);
            $snapshot=$state===null ? $mask : self::mask($state);
            if ($state!==null && isset(self::CHANGES[$event]) && !($event==='fullscreen_exit' && !$state['fullscreenRequired'])) {
                $snapshot=self::apply($snapshot,['event_name'=>$event]);
            }
            if ($state!==null && $snapshot!==$mask) {
                $mask=$snapshot;$name=$mask ? 'presence_away' : 'presence_return';
                $key='p2_'.(int)round($at*1000).'_'.substr(hash('sha256',$eventId.':'.$name.':'.$mask),0,32);
                $saved=$wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'oj_essay_events '
                    .'(session_id,event_key,event_name,detail,turn,recorded_at,occurred_at,client_turn,received_after_grade) '
                    .'SELECT id,%s,%s,%d,turn,%s,%s,NULL,0 FROM '.$wpdb->prefix.'oj_essay_sessions '
                    ."WHERE id=%d AND status IN ('active','pending','processing') ON DUPLICATE KEY UPDATE event_key=".$wpdb->prefix.'oj_essay_events.event_key',
                    $key,$name,$mask,gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',(int)$at),$id));
                if ($saved===false) { return Store::dbError(); }
            }
            if ($state!==null || isset(self::CHANGES[$event])) {
                $cache['mask']=$mask;$cache['known']=true;$cache['observedAt']=$at;
            }
        }
        if ($event==='heartbeat') { $cache['lastSeen']=$now; }
        $cache['watermark']=($saved ?? 0)>0
            ? (int)$wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM '.$wpdb->prefix.'oj_essay_events WHERE session_id=%d',$id)) : $watermark;
        return $wpdb->last_error ? Store::dbError() : $cache;
    }
}
