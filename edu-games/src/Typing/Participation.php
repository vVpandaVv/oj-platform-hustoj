<?php
declare(strict_types=1);
namespace EduGames\Typing;

use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Support\Capabilities;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use DomainException;

/** Only formally assigned typing evaluations participate; personal practice remains native. */
final class Participation
{
    public static function gateway():?object { return Runtime_Bridge::participation(); }
    public static function scope(int $id):array { return ['source'=>'edu-games','assignment'=>'typing:'.$id,'deployment'=>'typing:'.$id]; }
    public static function required(array $row):bool { return (json_decode($row['config_json'],true)['participationPolicyVersion']??null)===1; }
    public static function failure(DomainException $error):\WP_Error { $status=in_array($error->getCode(),[400,403,409,423,503],true)?$error->getCode():503;return new \WP_Error('edu_games_participation',$error->getMessage(),['status'=>$status]); }

    public static function authorize(int $actor,array $context,string $operation,array $payload=[]):array
    {
        if($actor<1||$actor!==get_current_user_id()||($context['source']??null)!=='edu-games'
            ||!preg_match('/^typing:([1-9][0-9]*)$/D',(string)($context['assignment']??''),$match))throw new DomainException('타이핑 평가 참여 범위를 확인하세요.',403);
        $id=(int)$match[1];$scope=self::scope($id);
        if(($context['deployment']??null)!==$scope['deployment'])throw new DomainException('배포된 평가가 다릅니다.',403);
        $row=Repository::evaluation($id);if(!$row)throw new DomainException('타이핑 평가를 찾을 수 없습니다.',403);
        $config=json_decode($row['config_json'],true,64,JSON_THROW_ON_ERROR);
        $teacher=Capabilities::can_manage()&&((int)$row['owner_id']===$actor||Capabilities::can_admin());
        if (!$teacher&&$row['status']!=='open') throw new DomainException('현재 볼 수 없는 평가입니다.',403);
        $student=$context['student']??($teacher?0:$actor);
        if(!is_int($student)||$student<0||(!$teacher&&($student!==$actor||!Capabilities::can_play())))throw new DomainException('본인 응시 또는 담당 교사 권한이 필요합니다.',403);
        global $wpdb;
        if($student>0){
            if(!(int)$wpdb->get_var($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d AND user_id=%d',$id,$student)))throw new DomainException('현재 평가 대상이 아닙니다.',403);
            $allowed=false;$gateway=Runtime_Bridge::contexts();
            foreach($config['contexts']??[] as $target){
                $decision=$gateway?->authorize(new AddonContextAccessRequestV1($actor,$target['type'],$target['id'],$teacher?'report':'participate',$teacher?$student:null));
                if($decision?->isAllowed()&&$decision->snapshot()?->lifecycleState()==='active'){$allowed=true;break;}
            }
            if(!$allowed)throw new DomainException('현재 그룹의 평가 참여 권한을 확인하세요.',403);
        }elseif(!$teacher)throw new DomainException('담당 교사 권한이 필요합니다.',403);
        $answer=['authorized'=>true,'teacher'=>$teacher,'scope'=>$scope,'revision'=>hash('sha256',$row['config_json']),
            'policyRequired'=>self::required($row),'title'=>$row['title'],'returnUrl'=>'/oj-addons/edu-games/games/code-typing?evaluation='.$id,
            'durationSeconds'=>(int)$config['durationSeconds']];
        if(!empty($config['closesAt']))$answer['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',strtotime($config['closesAt']));
        $answer['preparationRevision']=$answer['revision'];
        if($student>0){
            $attempt=$context['attempt']??null;
            if($attempt!==null&&(!is_string($attempt)||!preg_match('/^[a-f0-9]{48}$/D',$attempt)))throw new DomainException('응시 회차를 확인하세요.',400);
            $run=$attempt===null?$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Repository::table('runs')." WHERE evaluation_id=%d AND user_id=%d".($operation==='prepare.cancel'?'':" AND status='running'").' ORDER BY id DESC LIMIT 1',$id,$student),ARRAY_A):Repository::run($attempt,$student);
            if($operation==='prepare.cancel'&&$run){
                $preparedAt=$payload['reservation']['createdAt']??null;
                $startedAt=isset($run['started_at'])?strtotime($run['started_at'].' UTC'):false;
                // An older completed trial does not block cancelling a new unused reservation.
                // An unknown timestamp remains fail closed; a trial created after preparation does.
                if(is_int($preparedAt)&&$startedAt!==false&&$startedAt<$preparedAt)$run=null;
            }
            if($run&&(int)$run['evaluation_id']!==$id)throw new DomainException('다른 평가의 응시입니다.',403);
            if($attempt!==null&&!$run)throw new DomainException('응시 원본을 확인하세요.',403);
            $answer['native']=['student'=>$student,'attempt'=>$run?$run['token']:null,'state'=>$run?($run['status']==='finished'?'finished':'active'):'not_started'];
            if(is_string($run['participation_reservation']??null))$answer['native']['reservationId']=$run['participation_reservation'];
            if($operation==='prepare'&&($row['status']!=='open'||Entry_Window::state($config)!=='available'))throw new DomainException('현재 새 평가를 시작할 수 없습니다.',403);
            if($operation==='request'){
                $request=$payload['request']??[];$body=$request['body']??[];$path=$request['path']??'';
                $answer['requestAllowed']=($request['kind']??'')==='rest'&&strtoupper($request['method']??'')==='POST'
                    &&in_array($path,['/edu-games/v1/typing/runs/update','/edu-games/v1/typing/runs/resume'],true)
                    &&is_array($body)&&$run&&($body['token']??null)===$run['token'];
                if(strtoupper((string)($request['method']??''))==='GET'){
                    if(($request['kind']??'')==='route'&&($request['key']??'')==='addon.edu_games.games.code-typing'
                        &&(!isset($request['query']['evaluation'])||(string)$request['query']['evaluation']===(string)$id))$answer['requestAllowed']=true;
                    if(($request['kind']??'')==='rest'&&in_array($path,['/edu-games/v1/typing/catalog','/edu-games/v1/typing/assigned','/edu-games/v1/typing/evaluations/'.$id.'/preview','/edu-games/v1/typing/evaluations/'.$id.'/self'],true))$answer['requestAllowed']=true;
                }
            }
        }
        if($operation==='extend'&&($answer['native']['state']??'')!=='active')throw new DomainException('진행 중인 동일 응시만 연장할 수 있습니다.',409);
        if($operation==='monitor'){
            $rows=$wpdb->get_results($wpdb->prepare('SELECT user_id FROM '.Repository::table('targets').' WHERE evaluation_id=%d ORDER BY user_id',$id),ARRAY_A);
            if(!is_array($rows)||$wpdb->last_error)throw new DomainException('평가 대상 명단을 읽지 못했습니다.',503);
            $ids=array_map(static fn(array $target):int=>(int)$target['user_id'],$rows);$cursor=$payload['query']['nativeCursor']??'';
            if(!is_string($cursor)||!preg_match('/^(|0|[1-9][0-9]{0,6})$/D',$cursor))throw new DomainException('참여 명단 위치를 확인하세요.',400);
            $offset=(int)$cursor;$answer['students']=array_slice($ids,$offset,100);$answer['nextCursor']=$offset+100<count($ids)?(string)($offset+100):'';
            if($answer['students']){
                $pageIds=$answer['students'];$runs=$wpdb->get_results($wpdb->prepare('SELECT user_id,token,status FROM '.Repository::table('runs').' WHERE id IN (SELECT MAX(id) FROM '.Repository::table('runs').' WHERE evaluation_id=%d AND user_id IN ('.implode(',',array_fill(0,count($pageIds),'%d')).') GROUP BY user_id)',$id,...$pageIds),ARRAY_A);
                if(!is_array($runs)||$wpdb->last_error)throw new DomainException('현재 응시 상태를 읽지 못했습니다.',503);
                $native=array_column($runs,null,'user_id');$answer['students']=array_map(static fn(int $student):array=>['student'=>$student]+(isset($native[$student])?['attempt'=>$native[$student]['token'],'nativeState'=>$native[$student]['status']==='finished'?'finished':'active']:[]),$pageIds);
            }
        }
        return $answer;
    }

    public static function freeze(array $row):void
    {
        if(!self::required($row))return;$gateway=self::gateway();if(!$gateway)throw new DomainException('평가 참여 연동을 확인하세요.',503);
        $scope=self::scope((int)$row['id']);$policy=$gateway->policy(get_current_user_id(),$scope);
        $gateway->freezePolicy(get_current_user_id(),$scope,(int)$policy['revision'],'typing-deploy:'.$row['id'].':'.$policy['revision']);
    }

    public static function beforeStart(int $id,array $input):?array
    {
        if($id===0)return null;$row=Repository::evaluation($id);if(!$row||!self::required($row))return null;
        $gateway=self::gateway();if(!$gateway)throw new DomainException('평가 참여 연동을 확인하세요.',503);
        $auth=self::authorize(get_current_user_id(),self::scope($id)+['student'=>get_current_user_id()],'prepare');
        if(($auth['native']['state']??'')==='active')return null;
        $options=is_array($input['participation']??null)?$input['participation']:[];
        return $gateway->prepare(get_current_user_id(),self::scope($id),'typing-start:'.bin2hex(random_bytes(12)),$options);
    }

    public static function result(array|\WP_Error $view,?array $prepared=null):array|\WP_Error
    {
        if(is_wp_error($view)||(int)($view['evaluationId']??0)===0)return $view;
        $row=Repository::evaluation((int)$view['evaluationId']);if(!$row||!self::required($row))return $view;
        try{
            $gateway=self::gateway();if(!$gateway)throw new DomainException('응시가 저장되었습니다. 참여 연결을 이어 하기로 복구하세요.',503);
            $context=self::scope((int)$view['evaluationId'])+['student'=>get_current_user_id(),'attempt'=>$view['token']];
            $binding=$prepared&&($prepared['managed']??false)?$gateway->begin(get_current_user_id(),$context,$prepared['reservationId'],'typing-begin:'.$view['token']):$gateway->resume(get_current_user_id(),$context);
            $view['assessmentParticipation']=$binding;
        }catch(DomainException $error){
            if($error->getCode()===409&&($view['status']??'')==='finished'){
                try{$auth=self::authorize(get_current_user_id(),$context,'resume');
                    if(($auth['native']['state']??'')==='finished'&&($auth['native']['attempt']??null)===$view['token'])return $view+['assessmentParticipation'=>['managed'=>false,'participation'=>null,'collectorOwner'=>'core','terminalUnlinked'=>true]];
                }catch(DomainException){}
            }
            return self::failure($error);
        }
        return $view;
    }

    public static function assetsHtml():string
    {
        $assets=self::gateway()?->assets();if(!$assets)return '';$e=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $json=json_encode(['participation'=>null,'api'=>$assets['api'],'nonce'=>$assets['nonce'],'source'=>'edu-games'],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
        return '<link rel="stylesheet" href="'.$e($assets['style']).'"><script type="application/json" data-ojp-participation-collector>'.$json.'</script><script defer src="'.$e($assets['script']).'"></script>';
    }
    public static function assets():?array { return self::gateway()?->assets(); }
}
