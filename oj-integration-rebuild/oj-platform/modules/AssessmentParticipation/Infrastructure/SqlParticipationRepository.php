<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Contract\ParticipationRepository;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\{ApplicationDatabase,DatabaseReadStatus};
use DomainException;

final class SqlParticipationRepository implements ParticipationRepository
{
    public function __construct(private readonly ApplicationDatabase $db){}
    private function row(string $sql,array $args=[]):?array{$v=$this->db->row($sql,$args);if($this->db instanceof DatabaseReadStatus){$this->db->assertReadSucceeded();}return $v;}
    private function rows(string $sql,array $args=[]):array{$v=$this->db->rows($sql,$args);if($this->db instanceof DatabaseReadStatus){$this->db->assertReadSucceeded();}return $v;}
    private static function json(array $v):string{return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    private static function state(?array $v):?array{return $v===null?null:json_decode($v['state_json'],true,64,JSON_THROW_ON_ERROR);}
    private static function policyKey(string $key,bool $pinned):string{return hash('sha256',$key.($pinned?':pin':':draft'));}
    public function policy(string $key,bool $pinned=false):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_policies WHERE record_key=%s',[self::policyKey($key,$pinned)]));}
    public function savePolicy(string $key,int $expected,array $state):array
    {
        $where=['record_key'=>self::policyKey($key,false)];$data=['scope_key'=>$key,'source_id'=>$state['scope']['source'],'pinned'=>0,'revision'=>$state['revision'],'state_json'=>self::json($state)];
        // insert() returns the auto-increment id (0 for this keyed table) and throws on failure, so a returned insert counts as one row.
        try{if($expected===0){$this->db->insert('assessment_participation_policies',$where+$data);$changed=1;}else{$changed=$this->db->update('assessment_participation_policies',$data,$where+['revision'=>$expected]);}}
        catch(\Throwable $e){throw new DomainException('참여 규칙 저장에 실패했거나 다른 교사가 먼저 저장했습니다.',409,$e);}
        if($changed!==1){throw new DomainException('참여 규칙 판이 변경되었습니다.',409);}return $state;
    }
    public function pin(string $key,array $state):array
    {
        $old=$this->policy($key,true);if($old!==null){if($old!==$state){throw new DomainException('배포된 참여 규칙은 고정되어 있습니다.',409);}return $old;}
        try{$this->db->insert('assessment_participation_policies',['record_key'=>self::policyKey($key,true),'scope_key'=>$key,'source_id'=>$state['scope']['source'],'pinned'=>1,'revision'=>$state['revision'],'state_json'=>self::json($state)]);}
        catch(\Throwable $e){$old=$this->policy($key,true);if($old===$state){return $old;}throw new DomainException('배포 참여 규칙을 고정하지 못했습니다.',409,$e);}return $state;
    }
    public function lease(string $id):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_leases WHERE participation_id=%s',[$id]));}
    public function contextLease(string $key):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_leases WHERE context_key=%s',[$key]));}
    public function actorLease(int $actor):?array{return self::state($this->row("SELECT l.state_json FROM assessment_participation_locks k JOIN assessment_participation_leases l ON l.participation_id=k.participation_id WHERE k.actor_id=%d AND l.status IN ('prepared','active')",[$actor]));}
    public function reserve(array $lease):array
    {
        if(!($lease['controlled']??true)){$this->db->insert('assessment_participation_leases',['participation_id'=>$lease['id'],'actor_id'=>$lease['actor'],'scope_key'=>$lease['scopeKey'],'context_key'=>$lease['contextKey'],'status'=>$lease['status'],'expires_epoch'=>$lease['expiresAt']??0,'revision'=>$lease['revision'],'state_json'=>self::json($lease)]);return $lease;}
        $this->db->beginTransaction();
        try{
            $lock=$this->row('SELECT participation_id FROM assessment_participation_locks WHERE actor_id=%d FOR UPDATE',[$lease['actor']]);
            if($lock!==null&&$lock['participation_id']!==''){$old=$this->lease($lock['participation_id']);if($old!==null&&in_array($old['status'],['prepared','active'],true)&&($old['expiresAt']===null||$old['expiresAt']>$lease['createdAt'])){throw new DomainException('다른 평가에 참여 중입니다. 기존 평가로 돌아가거나 정식으로 마쳐 주세요.',423);}}
            $this->db->insert('assessment_participation_leases',['participation_id'=>$lease['id'],'actor_id'=>$lease['actor'],'scope_key'=>$lease['scopeKey'],'context_key'=>$lease['contextKey'],'status'=>$lease['status'],'expires_epoch'=>$lease['expiresAt']??0,'revision'=>$lease['revision'],'state_json'=>self::json($lease)]);
            if($lock===null){$this->db->insert('assessment_participation_locks',['actor_id'=>$lease['actor'],'participation_id'=>$lease['id']]);}
            else{$this->db->update('assessment_participation_locks',['participation_id'=>$lease['id']],['actor_id'=>$lease['actor']]);}
            $this->db->commit();return $lease;
        }catch(\Throwable $e){$this->db->rollBack();if($e instanceof DomainException){throw $e;}throw new DomainException('참여 시작을 확정하지 못했습니다. 현재 상태를 다시 확인하세요.',503,$e);}
    }
    public function updateLease(string $id,int $expected,array $state):array
    {
        $changed=$this->db->update('assessment_participation_leases',['context_key'=>$state['contextKey'],'status'=>$state['status'],'expires_epoch'=>$state['expiresAt']??0,'revision'=>$state['revision'],'state_json'=>self::json($state)],['participation_id'=>$id,'revision'=>$expected]);
        if($changed!==1){throw new DomainException('참여 상태가 변경되었습니다. 다시 조회하세요.',409);}
        if(!in_array($state['status'],['prepared','active'],true)){$this->db->update('assessment_participation_locks',['participation_id'=>''],['actor_id'=>$state['actor'],'participation_id'=>$id]);}return $state;
    }
    public function leases(string $scopeKey,array $students=[],int $limit=100,string $cursor=''):array
    {
        $args=[$scopeKey,$cursor];$sql='SELECT state_json FROM assessment_participation_leases WHERE scope_key=%s AND participation_id>%s';
        if($students){$sql.=' AND actor_id IN ('.implode(',',array_fill(0,count($students),'%d')).')';array_push($args,...$students);}$sql.=' ORDER BY participation_id LIMIT %d';$args[]=max(1,min(101,$limit));return array_map(self::state(...),$this->rows($sql,$args));
    }
    public function appendEvent(string $id,array $event):void
    {
        $where=['participation_id'=>$id,'collector_id'=>$event['collector'],'event_key'=>$event['id']];
        $old=self::state($this->row('SELECT state_json FROM assessment_participation_events WHERE participation_id=%s AND collector_id=%s AND event_key=%s',array_values($where)));
        if($old!==null){if($old['hash']!==$event['hash']){throw new DomainException('같은 관측 ID의 내용이 다릅니다.',409);}return;}
        try{$this->db->insert('assessment_participation_events',$where+['observed_micros'=>$event['observedMicros'],'received_micros'=>$event['receivedMicros'],'state_json'=>self::json($event)]);}
        catch(\Throwable $e){$old=self::state($this->row('SELECT state_json FROM assessment_participation_events WHERE participation_id=%s AND collector_id=%s AND event_key=%s',array_values($where)));if($old!==null&&$old['hash']===$event['hash']){return;}throw new DomainException('관측 기록을 저장하지 못했습니다.',503,$e);}
    }
    public function events(string $id):array{$out=[];foreach($this->rows('SELECT id,state_json FROM assessment_participation_events WHERE participation_id=%s ORDER BY observed_micros,id',[$id])as$row){$value=self::state($row);$value['sequence']=(int)$row['id'];$out[]=$value;}return $out;}
    public function collectors(string $id):array{return array_map(self::state(...),$this->rows('SELECT state_json FROM assessment_participation_collectors WHERE participation_id=%s',[$id]));}
    public function observationSets(array $ids):array
    {
        if(!$ids){return [];}if(count($ids)>100){throw new DomainException('참여 명단은 100개씩 확인하세요.',400);}$out=[];foreach($ids as$id){$out[$id]=['events'=>[],'collectors'=>[],'handoffs'=>[]];}$in=implode(',',array_fill(0,count($ids),'%s'));
        foreach($this->rows('SELECT participation_id,id,state_json FROM assessment_participation_events WHERE participation_id IN ('.$in.') ORDER BY observed_micros,id',$ids)as$row){$e=self::state($row);$e['sequence']=(int)$row['id'];$out[$row['participation_id']]['events'][]=$e;}
        foreach($this->rows('SELECT participation_id,state_json FROM assessment_participation_collectors WHERE participation_id IN ('.$in.')',$ids)as$row){$out[$row['participation_id']]['collectors'][]=self::state($row);}
        foreach($this->rows('SELECT participation_id,token_hash,state_json FROM assessment_participation_handoffs WHERE participation_id IN ('.$in.')',$ids)as$row){$h=self::state($row);if($h['status']==='opened'){$out[$row['participation_id']]['handoffs'][$row['token_hash']]=$h;}}
        return $out;
    }
    public function saveCollector(string $id,string $collector,array $value):void
    {
        $key=hash('sha256',$id.':'.$collector);$old=$this->row('SELECT state_json FROM assessment_participation_collectors WHERE collector_key=%s',[$key]);
        if($old===null){try{$this->db->insert('assessment_participation_collectors',['collector_key'=>$key,'participation_id'=>$id,'seen_epoch'=>$value['seenAt'],'state_json'=>self::json($value)]);return;}catch(\Throwable){$old=$this->row('SELECT state_json FROM assessment_participation_collectors WHERE collector_key=%s',[$key]);if($old===null){throw new DomainException('연결 관측을 저장하지 못했습니다.',503);}}}
        for($try=0;$try<4;++$try){
            $previous=self::state($old);$next=$value;$next['seenAt']=max($previous['seenAt']??0,$value['seenAt']);
            if([($previous['observedMicros']??0),($previous['observationOrder']??0)]>[$value['observedMicros']??0,$value['observationOrder']??0]){$next=array_replace($previous,['seenAt'=>$next['seenAt']]);}
            if($next===$previous){return;}
            if($this->db->update('assessment_participation_collectors',['seen_epoch'=>$next['seenAt'],'state_json'=>self::json($next)],['collector_key'=>$key,'state_json'=>$old['state_json']])===1){return;}
            $old=$this->row('SELECT state_json FROM assessment_participation_collectors WHERE collector_key=%s',[$key]);if($old===null){break;}
        }throw new DomainException('동시에 갱신된 연결 상태를 다시 확인하세요.',503);
    }
    public function handoff(string $token):?array{return self::state($this->row('SELECT state_json FROM assessment_participation_handoffs WHERE token_hash=%s',[$token]));}
    public function saveHandoff(string $token,array $value):void
    {
        $data=['participation_id'=>$value['participationId'],'expires_epoch'=>$value['expiresAt'],'revision'=>$value['revision'],'state_json'=>self::json($value)];
        if($value['revision']===0){try{$this->db->insert('assessment_participation_handoffs',['token_hash'=>$token]+$data);}catch(\Throwable $e){throw new DomainException('자료 열기 연결이 이미 사용되었습니다.',409,$e);}return;}
        $changed=$this->db->update('assessment_participation_handoffs',$data,['token_hash'=>$token,'revision'=>$value['revision']-1]);if($changed!==1){throw new DomainException('자료 열기 연결이 이미 사용되었습니다.',409);}
    }
    public function audit(array $event):void
    {
        $key=$event['key'];if($this->row('SELECT id FROM assessment_participation_audit WHERE audit_key=%s',[$key])!==null){return;}
        try{$this->db->insert('assessment_participation_audit',['audit_key'=>$key,'participation_id'=>$event['participationId']??'','actor_id'=>$event['actor'],'operation'=>$event['operation'],'created_epoch'=>$event['at'],'state_json'=>self::json($event)]);}catch(\Throwable $e){if($this->row('SELECT id FROM assessment_participation_audit WHERE audit_key=%s',[$key])===null){throw $e;}}
    }
    public function audits(string $id):array{return array_map(self::state(...),$this->rows('SELECT state_json FROM assessment_participation_audit WHERE participation_id=%s ORDER BY id',[$id]));}
    public function replay(int $actor,string $key,string $hash):?array{$row=$this->row('SELECT request_hash,state_json FROM assessment_participation_commands WHERE command_key=%s AND actor_id=%d',[hash('sha256',$actor.':'.$key),$actor]);if($row===null){return null;}if(!hash_equals($row['request_hash'],$hash)){throw new DomainException('같은 요청 ID를 다른 내용으로 사용할 수 없습니다.',409);}return self::state($row);}
    public function remember(int $actor,string $key,string $hash,array $result):void{if($this->replay($actor,$key,$hash)!==null){return;}try{$this->db->insert('assessment_participation_commands',['command_key'=>hash('sha256',$actor.':'.$key),'actor_id'=>$actor,'request_hash'=>$hash,'state_json'=>self::json($result)]);}catch(\Throwable $e){if($this->replay($actor,$key,$hash)===null){throw $e;}}}
}
