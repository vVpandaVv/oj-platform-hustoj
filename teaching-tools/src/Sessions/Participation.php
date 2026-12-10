<?php
declare(strict_types=1);
namespace TeachingTools\Sessions;
use TeachingTools\Addon\Seating\Runtime_Bridge;
use TeachingTools\Support\Capabilities;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use DomainException;

/** Opted-in saved quiz/timeattack assessments only. Ordinary classroom tools keep native behavior. */
final class Participation
{
    public static function gateway():?object{return Runtime_Bridge::participation();}
    public static function scope(int $id):array{return ['source'=>'teaching-tools','assignment'=>'session:'.$id,'deployment'=>'session:'.$id];}
    public static function designScope(string $tool,string $ref):array{return ['source'=>'teaching-tools','assignment'=>'design:'.$tool.':'.$ref,'deployment'=>'draft'];}
    public static function required(array $session):bool{return (json_decode($session['state'],true)['participationPolicyVersion']??null)===1;}
    public static function failure(DomainException $error):\WP_Error{return new \WP_Error('teaching_tools_participation',$error->getMessage(),['status'=>in_array($error->getCode(),[400,403,409,423,503],true)?$error->getCode():503]);}
    public static function authorize(int $actor,array $context,string $operation,array $payload=[]):array
    {
        if($actor<1||$actor!==get_current_user_id()||($context['source']??null)!=='teaching-tools')throw new DomainException('교실 평가 참여 계정을 확인하세요.',403);
        $assignment=$context['assignment']??'';
        if(is_string($assignment)&&preg_match('/^design:(quiz|timeattack):([a-f0-9]{32})$/D',$assignment,$m)){
            if(!Capabilities::can_host()||($context['deployment']??null)!=='draft')throw new DomainException('본인의 평가 설계를 선택하세요.',403);
            $design=Assessment_Designs::one($actor,$m[1],$m[2]);
            return ['authorized'=>true,'teacher'=>true,'scope'=>self::designScope($m[1],$m[2]),'policyRequired'=>true,'revision'=>hash('sha256',wp_json_encode($design)),'title'=>$design['title']];
        }
        if(!is_string($assignment)||!preg_match('/^session:([1-9][0-9]*)$/D',$assignment,$m)||($context['deployment']??null)!==$assignment)throw new DomainException('평가 세션 범위를 확인하세요.',403);
        $session=Tool_Session_Repository::find((int)$m[1]);if(!$session)throw new DomainException('평가 세션을 확인하세요.',403);
        $id=(int)$session['id'];$teacher=Capabilities::can_host()&&(int)$session['owner_user_id']===$actor;
        if(!$teacher&&Assessment_Archive::archived($id))throw new DomainException('보관한 평가는 학생에게 표시되지 않습니다.',403);
        $student=$context['student']??($teacher?0:$actor);
        if(!is_int($student)||$student<0||(!$teacher&&($student!==$actor||!Capabilities::can_join())))throw new DomainException('본인 또는 담당 교사의 평가만 확인할 수 있습니다.',403);
        if($student>0){
            if(!Tool_Session_Repository::on_roster($id,$student)&&!Tool_Session_Repository::is_participant($id,$student))throw new DomainException('배정된 평가 참여자가 아닙니다.',403);
            $decision=Runtime_Bridge::contexts()?->authorize(new AddonContextAccessRequestV1($actor,(string)$session['context_type'],(string)$session['context_id'],$teacher?'report':'participate',$teacher?$student:null));
            if(!$decision?->isAllowed()||$decision->snapshot()?->lifecycleState()!=='active')throw new DomainException('현재 그룹 참여 권한을 확인하세요.',403);
        }elseif(!$teacher)throw new DomainException('담당 교사 권한이 필요합니다.',403);
        $answer=['authorized'=>true,'teacher'=>$teacher,'scope'=>self::scope($id),'revision'=>hash('sha256',(string)($session['share_definition']??'').':'.$session['created_at']),
            'policyRequired'=>self::required($session),'title'=>'교실 도구 평가','returnUrl'=>'/oj-addons/teaching-tools/join?code='.$session['join_code'],
            'restrictionExpiresAt'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($session['expires_at'].' UTC'))];
        if(self::required($session))$answer['policyScope']=self::designScope($session['tool_type'],$session['share_design_ref']);
        $answer['preparationRevision']=$answer['revision'];
        if(self::required($session))$answer['requiredResources']=json_decode($session['state'],true)['participationRequiredResources']??[];
        if($student>0){
            if(isset($context['attempt'])&&$context['attempt']!==$id)throw new DomainException('다른 평가 회차입니다.',403);
            $finished=$session['status']!=='active'||$session['expires_at']<=gmdate('Y-m-d H:i:s');
            $answer['native']=['student'=>$student,'attempt'=>$id,'state'=>$finished?'finished':(Tool_Session_Repository::is_participant($id,$student)?'active':'not_started')];
            $reservation=Tool_Session_Repository::participant_reservation($id,$student);if($reservation!==null)$answer['native']['reservationId']=$reservation;
            if($operation==='request'){
                $request=$payload['request']??[];$path=$request['path']??'';
                $answer['requestAllowed']=($request['kind']??'')==='rest'&&is_string($path)
                    &&preg_match('~^/teaching-tools/v1/sessions/'.preg_quote($session['join_code'],'~').'(?:/(?:quiz-vote|quiz-response|join|participation))?$~D',$path)===1
                    &&in_array(strtoupper((string)($request['method']??'')),['GET','POST'],true);
                if(strtoupper((string)($request['method']??''))==='GET'&&(($request['kind']??'')==='route'&&($request['key']??'')==='addon.teaching_tools.join'
                    &&(!isset($request['query']['code'])||strtoupper((string)$request['query']['code'])===$session['join_code'])
                    ||($request['kind']??'')==='rest'&&$path==='/teaching-tools/v1/sessions/assigned'))$answer['requestAllowed']=true;
            }
        }
        if($operation==='monitor'){
            $participants=Tool_Session_Repository::participants($id,true);$ids=array_map(static fn(array $p):int=>(int)$p['user_id'],$participants);$cursor=$payload['query']['nativeCursor']??'';
            if(!is_string($cursor)||!preg_match('/^(|0|[1-9][0-9]{0,6})$/D',$cursor))throw new DomainException('참여 명단 위치를 확인하세요.',400);
            $offset=(int)$cursor;$answer['students']=array_slice($ids,$offset,100);$answer['nextCursor']=$offset+100<count($ids)?(string)($offset+100):'';
            $accepted=array_column($participants,'joined_at','user_id');$finished=$session['status']!=='active'||$session['expires_at']<=gmdate('Y-m-d H:i:s');
            $answer['students']=array_map(static fn(int $student):array=>['student'=>$student,'attempt'=>$id,'nativeState'=>$finished?'finished':(($accepted[$student]??null)!==null?'active':'not_started')],$answer['students']);
        }
        if($operation==='extend'&&($answer['native']['state']??'')!=='active')throw new DomainException('진행 중인 동일 평가만 연장할 수 있습니다.',409);
        return $answer;
    }
    public static function mark(array $params,string $tool,string $mode,?string $contextType,array &$state):void
    {
        unset($state['participationPolicyVersion']);
        unset($state['participationRequiredResources']);
        if(($params['participationAssessment']??false)!==true)return;
        if(!self::gateway()||!in_array($tool,['quiz','timeattack'],true)||$mode!=='live'||$contextType!=='group')throw new DomainException('그룹에 배정하는 저장된 평가에서 참여 규칙을 설정하세요.',400);
        $ref=$params['designRef']??'';$settings=Assessment_Designs::sessionDefinition($tool,$mode,$state);
        if(!is_string($ref)||!$settings||!Assessment_Designs::matchingDesign(get_current_user_id(),$tool,$ref,$settings))throw new DomainException('현재 내용과 일치하는 내 평가를 저장·선택하세요.',409);
        $state['participationPolicyVersion']=1;
        $resources=[];
        if($tool==='timeattack')foreach($settings['problems'] as $problem){
            $page=self::gateway()->resources(get_current_user_id(),self::designScope($tool,$ref),['source'=>'oj-platform','kind'=>'problem','id'=>$problem['problemId']]);
            $matches=array_values(array_filter($page['items']??[],static fn(array $item):bool=>($item['source']??null)==='oj-platform'&&($item['kind']??null)==='problem'&&(string)($item['id']??'')===(string)$problem['problemId']));
            if(count($matches)!==1)throw new DomainException('정식 문제 원본과 접근 권한을 다시 확인하세요.',403);
            $item=$matches[0];$resources[]=array_intersect_key($item,array_flip(['source','kind','id','revision']))+['operations'=>['view','submit','result']];
        }
        $state['participationRequiredResources']=$resources;
    }
    public static function freeze(array $session):void
    {
        if(!self::required($session))return;$gateway=self::gateway();if(!$gateway)throw new DomainException('평가 참여 연결을 확인하세요.',503);
        $scope=self::scope((int)$session['id']);$policy=$gateway->policy(get_current_user_id(),$scope);
        $gateway->freezePolicy(get_current_user_id(),$scope,(int)$policy['revision'],'classroom-deploy:'.$session['id'].':'.$policy['revision']);
    }
    public static function prepare(array $session,array $input):?array
    {
        if(!self::required($session)||Tool_Session_Repository::is_participant((int)$session['id'],get_current_user_id()))return null;
        $gateway=self::gateway();if(!$gateway)throw new DomainException('평가 참여 연결을 확인하세요.',503);
        return $gateway->prepare(get_current_user_id(),self::scope((int)$session['id']),'classroom-start:'.bin2hex(random_bytes(12)),is_array($input['participation']??null)?$input['participation']:[]);
    }
    public static function bind(array $session,?array $prepared=null):?array
    {
        if(!self::required($session))return null;$gateway=self::gateway();if(!$gateway)throw new DomainException('저장된 평가 참여 연결을 복구하세요.',503);
        $context=self::scope((int)$session['id'])+['student'=>get_current_user_id(),'attempt'=>(int)$session['id']];
        return $prepared&&($prepared['managed']??false)?$gateway->begin(get_current_user_id(),$context,$prepared['reservationId'],'classroom-begin:'.$session['id']):$gateway->resume(get_current_user_id(),$context);
    }
    public static function assetsHtml():string
    {
        $assets=self::gateway()?->assets();if(!$assets)return '';$e=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $json=json_encode(['api'=>$assets['api'],'nonce'=>$assets['nonce']],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
        $collector=json_encode(['participation'=>null,'api'=>$assets['api'],'nonce'=>$assets['nonce'],'source'=>'teaching-tools'],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
        return '<link rel="stylesheet" href="'.$e($assets['style']).'"><script type="application/json" data-htt-participation-assets>'.$json.'</script><script type="application/json" data-ojp-participation-collector>'.$collector.'</script><script defer src="'.$e($assets['script']).'"></script>';
    }
}
