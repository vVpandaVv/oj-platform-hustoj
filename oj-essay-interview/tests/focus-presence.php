<?php
declare(strict_types=1);

// Reuse the actual Store/Authoring/Grading/DeploymentReport SQLite fixture and its original regression.
require __DIR__.'/store.php';
require_once dirname(__DIR__).'/src/Rest.php';
use OJ\EssayInterview\{Store,Rest,Grading,DeploymentReport,FocusSignals};
if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request {
        public function __construct(private array $body,private int $assignment) {}
        public function get_json_params():array{return $this->body;}
        public function get_url_params():array{return ['id'=>$this->assignment];}
        public function get_param(string $key):mixed{return $this->body[$key]??null;}
    }
}
$wpdb=new TestDatabase();$GLOBALS['testTransients']=[];$GLOBALS['actor']=2;
$criteria=[['label'=>'근거','max'=>10,'goal'=>'근거를 설명한다.','levels'=>[['score'=>10,'description'=>'충분'],['score'=>0,'description'=>'미확인']]]];
$assignment=deployed(1,'화면 상태 회귀',$criteria,3,[2],['durationMinutes'=>40]);
\OJ\EssayInterview\Roster::$down=false;
\OJ\EssayInterview\Roster::$classes['group:g2']=[2];
$wpdb->update('wp_oj_essay_targets',['context_type'=>'group','context_id'=>'g2'],['assignment_id'=>$assignment]);
$wpdb->update('wp_oj_essay_sessions',['status'=>'active','started_at'=>gmdate('Y-m-d H:i:s'),
    'last_question_at'=>gmdate('Y-m-d H:i:s'),'turn'=>1,'transcript'=>'[{"role":"assistant","text":"근거는?"}]'],['assignment_id'=>$assignment]);
$session=Store::row($assignment,2);$sessionId=(int)$session['id'];$target=(int)$session['target_id'];
$before=$wpdb->get_row('SELECT * FROM wp_oj_essay_sessions WHERE id='.$sessionId,ARRAY_A);
$checks=0;
$assert=static function(bool $value,string $label)use(&$checks):void{if(!$value)throw new RuntimeException('Focus presence: '.$label);++$checks;echo 'FOCUS OK '.$label."\n";};
$base=time()-10;
$present=['hidden'=>false,'focused'=>true,'fullscreen'=>true,'fullscreenRequired'=>true];
$send=static function(string $event,int $ms,?array $state=null,int $attempt=1,?string $key=null)use($base,$assignment):mixed{
    $stamp=gmdate('Y-m-d\TH:i:s',$base+intdiv($ms,1000)).sprintf('.%03dZ',$ms%1000);
    $body=['event'=>$event,'eventId'=>$key??('f2_'.($base*1000+$ms).'_'.$event),'attempt'=>$attempt,'occurredAt'=>$stamp];
    if($state!==null)$body['state']=$state;
    return Rest::event(new WP_REST_Request($body,$assignment));
};
$count=static fn():int=>(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_oj_essay_events');
$row=static fn():array=>Grading::progress($assignment,1)['students'][0];
$assert(!is_wp_error($send('heartbeat',0,$present))&&$count()===0,'heartbeat creates no event rows');
$assert($row()['focus']['state']==='present'&&$row()['focus']['connection']==='recent','full heartbeat snapshot and server liveness are separate additive fields');
$s=$present;$s['hidden']=true;$send('hidden',100,$s);$s['focused']=false;$send('blur',200,$s);$s['fullscreen']=false;$send('fullscreen_exit',300,$s);
$current=$row();
$assert($count()===3&&$current['departures']===1&&$current['focus']['state']==='away','hidden blur fullscreen exit form one persisted episode');
$assert(!in_array('signals',$current['flags'],true),'threshold flags use the same deduplicated count');
$submissions=DeploymentReport::submissions($assignment,1);
$assert($submissions['students'][0]['focus']===$current['focus']&&$submissions['students'][0]['targetId']===$target
    &&$submissions['students'][0]['attempt']===1&&isset($submissions['serverCheckedAt']),'actual default submissions uses the same authorized attempt focus DTO');
$s['hidden']=false;$send('visible',400,$s);$s['focused']=true;$send('focus',500,$s);
$assert($row()['focus']['state']==='away','partial axis recovery retains the outstanding fullscreen departure');
$s['fullscreen']=true;$send('fullscreen_enter',600,$s);
$assert($row()['focus']['state']==='present'&&$row()['focus']['lastReturnAt']!==null,'all axes recovering records return');
$s['hidden']=true;$send('hidden',700,$s);
$assert($row()['departures']===2,'same-second separate departure is retained without a debounce gap');
$send('blur',150,['hidden'=>true,'focused'=>false,'fullscreen'=>true,'fullscreenRequired'=>true]);
$assert($row()['departures']===2,'late queued earlier blur does not invent another episode');
$send('heartbeat',800,$present);$afterReturn=$count();$send('heartbeat',800,$present);$send('heartbeat',900,$present);
$assert($row()['focus']['state']==='present'&&$row()['departures']===2&&$count()===$afterReturn,'normalized snapshot return is idempotent and steady heartbeats add no rows');
$send('fullscreen_exit',250,['hidden'=>true,'focused'=>false,'fullscreen'=>false,'fullscreenRequired'=>true]);
$GLOBALS['testTransients']=[];$cold=$row();
$assert($cold['departures']===2&&$cold['focus']['state']==='present'&&$cold['focus']['connection']==='unknown','cold replay orders a precise normalized return after late same-second raw events');
$send('heartbeat',950,$present);
$key='ojei_presence_'.$sessionId;$GLOBALS['testTransients'][$key]['lastSeen']=time()-46;
$assert($row()['focus']['state']==='present'&&$row()['focus']['connection']==='delayed','stale contact is delayed rather than a new departure');
$s=$present;$s['fullscreen']=false;$send('fullscreen_exit',1000,$s);$windowed=$present;$windowed['fullscreen']=false;$windowed['fullscreenRequired']=false;$send('heartbeat',1100,$windowed);
$assert($row()['focus']['state']==='present'&&$row()['departures']===3,'switching out of required fullscreen closes the observed departure without deleting raw exit');
$send('hidden',1200,$present);
$assert($row()['focus']['state']==='away'&&$row()['departures']===4,'raw hidden fact wins its axis over a lagging DOM snapshot');
$send('heartbeat',1300,$present);
$GLOBALS['testTransients'][$key]=['known'=>true,'mask'=>7,'observedAt'=>time()+100,'watermark'=>999999,'lastSeen'=>time()];
$assert($row()['focus']['state']==='present','a cache value without its database watermark cannot override persisted truth');
$GLOBALS['testTransients']=[];$send('heartbeat',1400,$present);
$assert($row()['focus']['state']==='present','next heartbeat repairs a cold cache from the original chronological log');
$after=$wpdb->get_row('SELECT * FROM wp_oj_essay_sessions WHERE id='.$sessionId,ARRAY_A);
$assert($before===$after,'all observation requests leave session transcript timing grades approval publication and ledger exactly unchanged');
$bad=Rest::event(new WP_REST_Request(['event'=>'heartbeat','eventId'=>'bad','attempt'=>'1','state'=>$present],$assignment));
$assert(is_wp_error($bad)&&$bad->data['status']===400,'REST rejects string attempt');
$badState=$present;$badState['focused']=1;
$assert(is_wp_error(Rest::event(new WP_REST_Request(['event'=>'heartbeat','eventId'=>'badstate','attempt'=>1,'state'=>$badState],$assignment))),'REST rejects nonboolean snapshot fields');
$assert(is_wp_error($send('presence_return',1500,$present))&&is_wp_error($send('presence_away',1500,$present)),'client cannot submit server-only normalized event names');
$n=$count();$GLOBALS['actor']=3;$missing=$send('heartbeat',1500,$present);$GLOBALS['actor']=2;
$assert(is_wp_error($missing)&&$count()===$n,'another unassigned student cannot record presence');
$assert(is_wp_error(DeploymentReport::submissions($assignment,9)),'unrelated teacher cannot obtain focus projection');
$future=Rest::event(new WP_REST_Request(['event'=>'hidden','eventId'=>'future','attempt'=>1,'occurredAt'=>gmdate('Y-m-d\TH:i:s\Z',time()+301)],$assignment));
$assert(is_wp_error($future)&&$future->code==='essay_event_time','far-future device clocks cannot poison live presence');
$wpdb->update('wp_oj_essay_sessions',['started_at'=>gmdate('Y-m-d H:i:s',time()-2430),'deadline_at'=>gmdate('Y-m-d H:i:s',time()-30),
    'last_question_at'=>gmdate('Y-m-d H:i:s',time()-40)],['id'=>$sessionId]);
$grace=$row();$assert($grace['window']==='grace'&&$grace['focus']['state']==='present','the existing last-answer grace remains a live observation window');
$wpdb->update('wp_oj_essay_sessions',['started_at'=>gmdate('Y-m-d H:i:s',time()-2700),'deadline_at'=>gmdate('Y-m-d H:i:s',time()-300),
    'last_question_at'=>gmdate('Y-m-d H:i:s',time()-360)],['id'=>$sessionId]);
$expired=$row();$expiredSub=DeploymentReport::submissions($assignment,1)['students'][0];
$assert($expired['window']==='closed'&&$expired['focus']['state']==='unknown'&&$expired['focus']['connection']==='unknown'
    &&$expiredSub['focus']['state']==='unknown','elapsed 40-minute unfinalized attempt carries history but no live away or stale-connection warning');
$wpdb->insert('wp_oj_essay_sessions',['assignment_id'=>$assignment,'student_id'=>2,'attempt'=>2,'target_id'=>$target,'status'=>'active',
    'turn'=>1,'transcript'=>'[]','started_at'=>gmdate('Y-m-d H:i:s')]);
$n=$count();$stale=$send('hidden',1600,$present,1);$staleHeartbeat=$send('heartbeat',1600,$present,1);
$assert(is_wp_error($stale)&&$stale->code==='essay_event_attempt'&&$stale->data['status']===409
    &&is_wp_error($staleHeartbeat)&&$staleHeartbeat->code==='essay_event_attempt'&&$count()===$n,'old raw queue and heartbeat cannot attach to a later retake');
$latest=$row();$assert($latest['attempt']===2&&$latest['departures']===0&&$latest['focus']['connection']==='unknown','retake has independent episode history and presence key');
$send('heartbeat',1700,$present,2);$assert($row()['focus']['connection']==='recent','current exact attempt heartbeat remains accepted');
$wpdb->update('wp_oj_essay_sessions',['status'=>'graded'],['assignment_id'=>$assignment,'attempt'=>2]);
$n=$count();$send('heartbeat',1800,$present,2);
$assert($count()===$n&&$row()['focus']['connection']==='unknown'&&$row()['focus']['state']==='unknown','finished attempt creates no heartbeat rows and no perpetual live warning');
$second=deployed(1,'다른 평가 연결',$criteria,3,[6]);$GLOBALS['actor']=6;
$wpdb->update('wp_oj_essay_sessions',['status'=>'active','started_at'=>gmdate('Y-m-d H:i:s')],['assignment_id'=>$second]);
$secondSession=Store::row($second,6);$n=$count();$blurred=$present;$blurred['focused']=false;
$stamp=gmdate('Y-m-d\TH:i:s',$base).'.500Z';
$heartbeat=['event'=>'heartbeat','eventId'=>'missed-raw','occurredAt'=>$stamp,'attempt'=>1,'state'=>$blurred];
Rest::event(new WP_REST_Request($heartbeat,$second));Rest::event(new WP_REST_Request($heartbeat,$second));
$secondRow=Grading::progress($second,1)['students'][0];
$assert($count()===$n+1&&$secondRow['focus']['state']==='away'&&$secondRow['departures']===1,'a missing raw callback is represented by one normalized snapshot departure, not heartbeat rows');
$heartbeat['eventId']='return-after-reload';$heartbeat['occurredAt']=gmdate('Y-m-d\TH:i:s',$base).'.800Z';$heartbeat['state']=$present;
Rest::event(new WP_REST_Request($heartbeat,$second));
Rest::event(new WP_REST_Request(['event'=>'blur','eventId'=>'f2_'.($base*1000+100).'_late','occurredAt'=>gmdate('Y-m-d\TH:i:s',$base).'.100Z','attempt'=>1,'state'=>$blurred],$second));
$GLOBALS['testTransients']=[];$secondRow=Grading::progress($second,1)['students'][0];
$assert($secondRow['focus']['state']==='present'&&$secondRow['departures']===1,'reverse heartbeat/raw arrival followed by cache expiry replays exactly one episode');
$secondSend=static function(string $event,int $ms,array $state)use($base,$second):mixed{
    return Rest::event(new WP_REST_Request(['event'=>$event,'eventId'=>'f2_'.($base*1000+$ms).'_atomic'.$event,
        'occurredAt'=>gmdate('Y-m-d\TH:i:s',$base+intdiv($ms,1000)).sprintf('.%03dZ',$ms%1000),'attempt'=>1,'state'=>$state],$second));
};
$secondSend('fullscreen_exit',2000,$windowed);$GLOBALS['testTransients']=[];
$atomic=Grading::progress($second,1)['students'][0];
$assert($atomic['departures']===1&&$atomic['focus']['state']==='present','actual raw fullscreen exit plus its windowed correction does not invent a departure');
$s=$present;$s['focused']=false;$secondSend('blur',2100,$s);$s['hidden']=true;$secondSend('hidden',2200,$s);
$s['focused']=true;$secondSend('focus',2250,$s);$s['hidden']=false;$s['fullscreen']=false;$secondSend('visible',2300,$s);
$GLOBALS['testTransients']=[];$atomic=DeploymentReport::submissions($second,1)['students'][0];
$assert($atomic['departures']===2&&$atomic['focus']['state']==='away','actual continuous blur-hidden-to-fullscreen observation remains one episode after cold replay');
$assert(Grading::progress($assignment,1)['students'][0]['departures']===0,'a second evaluation observation cannot alter the first evaluation retake');
echo "Focus presence actual SQL/REST: {$checks} checks passed.\n";
