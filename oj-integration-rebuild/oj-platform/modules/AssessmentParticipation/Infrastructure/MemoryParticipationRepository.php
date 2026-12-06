<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Contract\ParticipationRepository;
use DomainException;

final class MemoryParticipationRepository implements ParticipationRepository
{
    private array $policies=[],$pins=[],$leases=[],$events=[],$handoffs=[],$audits=[],$commands=[],$collectors=[];
    public function policy(string $key,bool $pinned=false):?array{return ($pinned?$this->pins:$this->policies)[$key]??null;}
    public function savePolicy(string $key,int $expected,array $state):array{if(($this->policies[$key]['revision']??0)!==$expected){throw new DomainException('참여 규칙이 변경되었습니다.',409);}return $this->policies[$key]=$state;}
    public function pin(string $key,array $state):array{if(isset($this->pins[$key])&&$this->pins[$key]!==$state){throw new DomainException('배포 규칙 판은 고정되어 있습니다.',409);}return $this->pins[$key]=$state;}
    public function lease(string $id):?array{return $this->leases[$id]??null;}
    public function contextLease(string $key):?array{foreach($this->leases as$l){if($l['contextKey']===$key){return $l;}}return null;}
    public function actorLease(int $actor):?array{foreach(array_reverse($this->leases)as$l){if($l['actor']===$actor&&($l['controlled']??true)&&in_array($l['status'],['prepared','active'],true)){return $l;}}return null;}
    public function reserve(array $lease):array{$old=$this->actorLease($lease['actor']);if(($lease['controlled']??true)&&$old!==null&&($old['expiresAt']===null||$old['expiresAt']>$lease['createdAt'])){throw new DomainException('다른 평가에 참여 중입니다.',423);}$this->leases[$lease['id']]=$lease;return $lease;}
    public function updateLease(string $id,int $expected,array $state):array{if(($this->leases[$id]['revision']??-1)!==$expected){throw new DomainException('참여 상태가 변경되었습니다.',409);}return $this->leases[$id]=$state;}
    public function leases(string $scopeKey,array $students=[],int $limit=100,string $cursor=''):array{$rows=array_values(array_filter($this->leases,static fn($l)=>$l['scopeKey']===$scopeKey&&(!$students||in_array($l['actor'],$students,true))&&($cursor===''||strcmp($l['id'],$cursor)>0)));usort($rows,static fn($a,$b)=>strcmp($a['id'],$b['id']));return array_slice($rows,0,$limit);}
    public function appendEvent(string $id,array $event):void{$key=$event['collector'].':'.$event['id'];if(isset($this->events[$id][$key])){if($this->events[$id][$key]['hash']!==$event['hash']){throw new DomainException('같은 관측 ID를 다른 내용으로 사용할 수 없습니다.',409);}return;}$event['sequence']=count($this->events[$id]??[])+1;$this->events[$id][$key]=$event;}
    public function events(string $id):array{return array_values($this->events[$id]??[]);}
    public function collectors(string $id):array{return array_values($this->collectors[$id]??[]);}
    public function observationSets(array $ids):array{$out=[];foreach($ids as$id){$handoffs=[];foreach($this->handoffs as$hash=>$h){if($h['participationId']===$id&&$h['status']==='opened'){$handoffs[$hash]=$h;}}$out[$id]=['events'=>$this->events($id),'collectors'=>$this->collectors($id),'handoffs'=>$handoffs];}return $out;}
    public function saveCollector(string $id,string $collector,array $value):void{$old=$this->collectors[$id][$collector]??null;if($old!==null){$seen=max($old['seenAt']??0,$value['seenAt']);if([$old['observedMicros']??0,$old['observationOrder']??0]>[$value['observedMicros']??0,$value['observationOrder']??0]){$value=$old;}$value['seenAt']=$seen;}$this->collectors[$id][$collector]=$value;}
    public function handoff(string $token):?array{return $this->handoffs[$token]??null;}
    public function saveHandoff(string $token,array $value):void{$old=$this->handoffs[$token]??null;if($old!==null&&($old['revision']??0)!==($value['revision']??1)-1){throw new DomainException('자료 연결이 이미 사용되었습니다.',409);}$this->handoffs[$token]=$value;}
    public function audit(array $event):void{$key=$event['key']??bin2hex(random_bytes(16));$this->audits[$key]=$event;}
    public function audits(string $id):array{return array_values(array_filter($this->audits,static fn($e)=>($e['participationId']??'')===$id));}
    public function replay(int $actor,string $key,string $hash):?array{$x=$this->commands[$actor.':'.$key]??null;if($x!==null&&$x['hash']!==$hash){throw new DomainException('다른 내용으로 같은 요청 ID를 재사용할 수 없습니다.',409);}return $x['result']??null;}
    public function remember(int $actor,string $key,string $hash,array $result):void{$this->replay($actor,$key,$hash);$this->commands[$actor.':'.$key]=['hash'=>$hash,'result'=>$result];}
}
