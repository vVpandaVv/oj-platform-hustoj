<?php
declare(strict_types=1);
namespace CodingPanda\OjResearch\Application;
use CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationGatewayV1;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjResearch\Contract\ResearchRepository;
use CodingPanda\OjResearch\Domain\PilotProtocol;
use DomainException;

/** Native research phases and issued timer sessions remain authoritative. */
final class Participation
{
    private static ?self $current=null;
    public function __construct(private readonly ResearchService $research,private readonly PilotService $pilot,private readonly ResearchRepository $store,
        private readonly AddonParticipationGatewayV1 $gateway,private readonly Clock $clock){self::$current=$this;}
    public static function current():?self{return self::$current;}
    public static function mark(array $data):array{return self::$current?['participationPolicyVersion'=>1]+$data:$data;}
    public static function required(array $study):bool{return ($study['data']['participationPolicyVersion']??null)===1;}
    public static function scope(int $id,string $phase):array{return ['source'=>'oj-research','assignment'=>'study:'.$id,'deployment'=>$phase];}
    private static function phase(array $s):string{return ($s['status']==='paused'?($s['data']['resume_phase']??'paused'):$s['status']).':'.(int)$s['data']['lesson'];}
    private function now():string{return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
    private function study(int $id):array{$s=$this->store->study($id);if(!$s)throw new DomainException('연구 활동을 확인하세요.',403);return $s;}
    private function person(int $actor,array $s):array{
        $p=$this->store->activeForUser($actor);
        if(!$p||$p['study_id']!==$s['id']||$p['consent']!=='granted'||!$this->research->workspaceStudyFor($actor,[$p['group_id']]))throw new DomainException('현재 연구 참여 동의와 그룹 권한을 확인하세요.',403);
        return $p;
    }
    private function native(array $s,array $p,string $phase):?array{
        foreach($this->store->records($s['id']) as $r){
            if($r['participant_id']!==$p['id'])continue;
            if(PilotProtocol::is($s)&&$r['kind']==='pilot.timer'&&($r['data']['activity']??null)===$phase)return ['attempt'=>$r['data']['session_id'],'reservationId'=>$r['data']['participationReservation']??null];
            if(!PilotProtocol::is($s)&&$r['kind']==='assessment.started'&&($r['data']['activity']??null)===$phase)return ['attempt'=>$r['data']['generation'],'reservationId'=>$r['data']['participationReservation']??null];
        }
        return null;
    }
    private function finished(array $s,array $p,string $phase):bool{
        if(self::phase($s)!==$phase||in_array($s['status'],['completed','locked','archived','cancelled'],true))return true;
        foreach($this->store->records($s['id'])as$r){if($r['participant_id']!==$p['id'])continue;
            if($r['kind']==='pilot.finished'&&($r['data']['phase'].':'.(int)$s['data']['lesson'])===$phase)return true;
            if($r['kind']==='answer.submitted'&&($r['data']['assessment']??'')===explode(':',$phase)[0])return true;
            if($r['kind']==='answer.submitted'&&($r['data']['assessment']??'')==='check:'.(int)$s['data']['lesson']&&str_starts_with($phase,'check:'))return true;
        }return false;
    }
    public function authorize(int $actor,array $context,string $operation,array $payload=[]):array{
        if($actor<1||($context['source']??null)!=='oj-research'||!preg_match('/^study:([1-9][0-9]*)$/D',(string)($context['assignment']??''),$m))throw new DomainException('연구 평가 범위를 확인하세요.',403);
        $s=$this->study((int)$m[1]);$phase=$context['deployment']??'';
        if(!is_string($phase)||($phase!=='draft'&&!preg_match('/^(pretest|posttest|delayed|check|practice):[0-9]+$/D',$phase)))throw new DomainException('연구 단계 범위를 확인하세요.',400);
        $teacher=false;try{$this->research->managed($actor,$s['id']);$teacher=true;}catch(DomainException){}
        $student=$context['student']??($teacher?0:$actor);
        if(!is_int($student)||$student<0||(!$teacher&&$student!==$actor))throw new DomainException('본인 연구 참여만 확인할 수 있습니다.',403);
        $answer=['authorized'=>true,'teacher'=>$teacher,'scope'=>self::scope($s['id'],$phase),'revision'=>hash('sha256',json_encode([$s['data']['protocol'],$s['data']['protocol_hash']??''],JSON_THROW_ON_ERROR)),
            'policyRequired'=>self::required($s),'title'=>$s['title'],'returnUrl'=>'/research'];
        if($phase!=='draft')$answer['policyScope']=self::scope($s['id'],'draft');
        $answer['preparationRevision']=$answer['revision'];
        if($student){
            if($phase==='draft')throw new DomainException('연구 평가 단계가 아직 시작되지 않았습니다.',403);
            if($teacher){$p=null;foreach($this->store->participants($s['id'])as$row)if($row['user_id']===$student&&$row['consent']==='granted')$p=$row;
                if(!$p||!isset($this->research->roster($actor,$s['id'])[$student]))throw new DomainException('현재 연구 학생 명단을 확인하세요.',403);
            }else $p=$this->person($actor,$s);
            $native=$this->native($s,$p,$phase);
            if(isset($context['attempt'])&&(!$native||$context['attempt']!==$native['attempt']))throw new DomainException('연구 응시 회차가 다릅니다.',409);
            $finished=$this->finished($s,$p,$phase);
            $answer['native']=['student'=>$student,'attempt'=>$native['attempt']??null,'state'=>$finished?'finished':($native?'active':'not_started')];
            if(is_string($native['reservationId']??null))$answer['native']['reservationId']=$native['reservationId'];
            if($operation==='prepare'&&($phase!==self::phase($s)||$finished||$s['status']==='paused'))throw new DomainException('현재 연구 검사 단계가 아닙니다.',409);
            if(PilotProtocol::is($s)){
                $protocol=$s['data']['protocol'];$minutes=str_starts_with($phase,'practice:')?($protocol['arms'][$p['arm']]['minutes']??null):($protocol['test_minutes']??null);
                if(is_int($minutes)&&$minutes>0)$answer['durationSeconds']=$minutes*60*max(1,count($this->pilot->problemIds($s)));
                $answer['requiredResources']=[];
                if(self::phase($s)===$phase)foreach($this->pilot->problemIds($s)as$problem){$hash=$s['data']['problem_hashes'][$problem]??null;if(!is_string($hash)||$hash==='')throw new DomainException('고정된 연구 문제 판을 확인하세요.',503);
                    $answer['requiredResources'][]=['source'=>'oj-platform','kind'=>'problem','id'=>$problem,'revision'=>$hash,'operations'=>['view','submit','result']];}
            }
            if($operation==='request'){
                $request=$payload['request']??[];$body=$request['body']??[];
                $answer['requestAllowed']=($request['kind']??'')==='route'&&($request['key']??'')==='research.index'&&strtoupper((string)($request['method']??''))==='GET';
                if(($request['kind']??'')==='action'&&($request['key']??'')==='oj_research_command'&&strtoupper((string)($request['method']??''))==='POST'
                    &&is_array($body)&&(int)($body['study_id']??0)===$s['id']&&in_array($body['operation']??'',['answer','pilot.timer','pilot.finish','pilot.survey','pilot.classroom.survey','withdraw'],true))$answer['requestAllowed']=true;
            }
        }elseif(!$teacher)throw new DomainException('연구 관리 권한이 필요합니다.',403);
        if($operation==='extend'&&($answer['native']['state']??'')!=='active')throw new DomainException('진행 중인 동일 연구 회차만 연장할 수 있습니다.',409);
        if($operation==='monitor'){
            $roster=$this->research->roster($actor,$s['id']);$ids=array_values(array_map(static fn($p)=>(int)$p['user_id'],array_filter($this->store->participants($s['id']),static fn($p)=>$p['consent']==='granted'&&isset($roster[$p['user_id']]))));$cursor=$payload['query']['nativeCursor']??'';
            if(!is_string($cursor)||!preg_match('/^(|0|[1-9][0-9]{0,6})$/D',$cursor))throw new DomainException('참여 명단 위치를 확인하세요.',400);
            $offset=(int)$cursor;$answer['students']=array_slice($ids,$offset,100);$answer['nextCursor']=$offset+100<count($ids)?(string)($offset+100):'';
            $people=array_column($this->store->participants($s['id']),null,'user_id');$records=$this->store->records($s['id']);$facts=[];
            foreach($records as$r){$person=$r['participant_id'];if(!isset($facts[$person]['attempt'])&&$r['kind']==='pilot.timer'&&($r['data']['activity']??null)===$phase)$facts[$person]['attempt']=$r['data']['session_id'];
                if(!isset($facts[$person]['attempt'])&&$r['kind']==='assessment.started'&&($r['data']['activity']??null)===$phase)$facts[$person]['attempt']=$r['data']['generation'];
                if($r['kind']==='pilot.finished'&&($r['data']['phase'].':'.(int)$s['data']['lesson'])===$phase)$facts[$person]['finished']=true;
                if($r['kind']==='answer.submitted'&&in_array($r['data']['assessment']??'',[$phase,explode(':',$phase)[0]],true))$facts[$person]['finished']=true;}
            $ended=self::phase($s)!==$phase||in_array($s['status'],['completed','locked','archived','cancelled'],true);
            $answer['students']=array_map(static function(int $student)use($people,$facts,$ended):array{$fact=$facts[$people[$student]['id']]??[];return ['student'=>$student]+(isset($fact['attempt'])?['attempt'=>$fact['attempt'],'nativeState'=>$ended||!empty($fact['finished'])?'finished':'active']:[]);},$answer['students']);
        }
        return $answer;
    }
    public function freeze(int $actor,array $s,string $next):void{
        if(!self::required($s)||!in_array($next,['pretest','posttest','delayed','check','practice'],true))return;
        $lesson=(int)$s['data']['lesson']+($next==='practice'&&$s['status']!=='paused'?1:0);$scope=self::scope($s['id'],$next.':'.$lesson);
        $policy=$this->gateway->policy($actor,$scope);
        if(!PilotProtocol::is($s)&&$policy['policy']['restrictionExpiresAt']===null)throw new DomainException('검사 참여 규칙의 통제 해제 기한을 먼저 저장하세요. 연구 단계와 답안 시간은 바꾸지 않습니다.',400);
        $this->gateway->freezePolicy($actor,$scope,(int)$policy['revision'],'research-pin:'.$s['id'].':'.$next.':'.$lesson.':'.$policy['revision']);
    }
    public function prepare(int $actor):?array{
        $p=$this->store->activeForUser($actor);if(!$p)return null;$s=$this->study($p['study_id']);if(!self::required($s))return null;$this->person($actor,$s);
        if(!in_array($s['status'],['pretest','posttest','delayed','check','practice'],true))return null;
        $phase=self::phase($s);if($this->native($s,$p,$phase))return null;
        return $this->gateway->prepare($actor,self::scope($s['id'],$phase),'research-start:'.bin2hex(random_bytes(12)),[
            'fullscreenSupported'=>in_array($_SERVER['HTTP_X_OJP_FULLSCREEN_SUPPORTED']??$_POST['participation_fullscreen_supported']??'',['true','1'],true),
            'fullscreenReady'=>in_array($_SERVER['HTTP_X_OJP_FULLSCREEN_READY']??$_POST['participation_fullscreen_ready']??'',['true','1'],true)]);
    }
    public function bind(int $actor,?array $prepared=null):?array{
        $p=$this->store->activeForUser($actor);if(!$p)return null;$s=$this->study($p['study_id']);if(!self::required($s))return null;$this->person($actor,$s);
        if(!in_array(explode(':',self::phase($s))[0],['pretest','posttest','delayed','check','practice'],true))return null;
        $phase=self::phase($s);$native=$this->native($s,$p,$phase);if(!$native)return null;$context=self::scope($s['id'],$phase)+['student'=>$actor,'attempt'=>$native['attempt']];
        return $prepared?$this->gateway->begin($actor,$context,$prepared['reservationId'],'research-begin:'.$native['attempt']):$this->gateway->resume($actor,$context);
    }
    public function requireStarted(int $actor):void{
        $p=$this->store->activeForUser($actor);if(!$p)return;$s=$this->study($p['study_id']);if(!self::required($s))return;
        if(!in_array($s['status'],['pretest','posttest','delayed','check','practice'],true))return;
        if(!$this->native($s,$p,self::phase($s)))throw new DomainException('내 연구 활동에서 평가 시작을 먼저 선택하세요.',409);$this->bind($actor);
    }
    public function startIndependent(int $actor,int $id,int $revision):void{
        $s=$this->study($id);$p=$this->person($actor,$s);if(PilotProtocol::is($s)||!self::required($s)||$s['revision']!==$revision||!in_array($s['status'],['pretest','posttest','delayed','check'],true))throw new DomainException('현재 독립 연구 검사 단계에서 시작하세요.',409);
        $prepared=$this->prepare($actor);$phase=self::phase($s);
        $this->store->transaction(function()use($actor,$id,$revision,$phase,$prepared):void{
            $s=$this->store->study($id,true);$p=$this->person($actor,$s);if($s['revision']!==$revision||self::phase($s)!==$phase)throw new DomainException('연구 단계가 바뀌었습니다.',409);
            if(!$this->native($s,$p,$phase))$this->store->append($id,$p['id'],'assessment-start:'.$p['id'].':'.$phase,'assessment.started',['activity'=>$phase,'generation'=>bin2hex(random_bytes(16)),'participationReservation'=>$prepared['reservationId']??null],$this->now());
        });$this->bind($actor,$prepared);
    }
    public function started(int $actor,int $id):bool{$s=$this->study($id);if(!self::required($s))return true;$p=$this->person($actor,$s);return $this->native($s,$p,self::phase($s))!==null;}
    public function ui(int $actor,?int $id=null):string{
        $assets=$this->gateway->assets();$config=['api'=>$assets['api'],'nonce'=>$assets['nonce']];$html='';
        $script=static function(string $key,array $data):string{
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
            if(in_array($key,['data-ojp-participation-settings','data-ojp-participation-monitor'],true))return '<section '.$key.'="'.htmlspecialchars($json,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"></section>';
            return '<script type="application/json" '.$key.'>'.$json.'</script>';
        };
        if($id){$s=$this->research->managed($actor,$id);if(!self::required($s))return '';
            $html.=$script('data-ojp-participation-settings',$config+['scope'=>self::scope($id,'draft')]);
            if(in_array(explode(':',self::phase($s))[0],['pretest','posttest','delayed','check','practice'],true))$html.=$script('data-ojp-participation-monitor',$config+['scope'=>self::scope($id,self::phase($s))]);
        }else{$state=$this->gateway->state($actor);if(is_array($state['participation']??null)&&($state['participation']['status']??'')==='active')$html.=$script('data-ojp-participation-collector',$config+['participation'=>$state['participation']]);
            $p=$this->store->activeForUser($actor);if($p){$s=$this->study($p['study_id']);if(self::required($s)&&!$this->native($s,$p,self::phase($s))&&in_array(explode(':',self::phase($s))[0],['pretest','posttest','delayed','check','practice'],true))$html.=$script('data-research-participation-start',$config+['scope'=>self::scope($s['id'],self::phase($s))]);}}
        $e=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        return '<link rel="stylesheet" href="'.$e($assets['style']).'">'.$html.'<script defer src="'.$e($assets['script']).'"></script>';
    }
}
