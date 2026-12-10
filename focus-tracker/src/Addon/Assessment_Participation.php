<?php
declare(strict_types=1);
namespace FocusTracker\Addon;
use FocusTracker\Database\{Activity_Repository,Observation_Design};
use FocusTracker\Support\Capabilities;
use FocusTracker\Privacy\Privacy_Guard;
use DomainException;

/** Assessment working generations are separate from page session_uid and observation windows. */
final class Assessment_Participation
{
    public static function gateway():?object{return Runtime_Bridge::participation();}
    public static function scope(int $id):array{return ['source'=>'focus-tracker','assignment'=>'activity:'.$id,'deployment'=>'activity:'.$id];}
    public static function designScope(string $ref):array{return ['source'=>'focus-tracker','assignment'=>'design:'.$ref,'deployment'=>'draft'];}
    public static function required(array $activity):bool{return ($activity['workflow_snapshot']['participationPolicyVersion']??null)===1;}
    private static function key(int $student,int $id):string{return 'focus_tracker_assessment_'.$student.'_'.$id;}
    public static function working(int $student,int $id):?array{
        global $wpdb;$raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",self::key($student,$id)));
        if($wpdb->last_error!=='')throw new DomainException('평가 활동 상태를 읽지 못했습니다.',503);
        return is_string($raw)?json_decode($raw,true,32,JSON_THROW_ON_ERROR):null;
    }
    public static function authorize(int $actor,array $context,string $operation,array $payload=[]):array
    {
        if($actor<1||$actor!==get_current_user_id()||($context['source']??null)!=='focus-tracker')throw new DomainException('평가 참여 계정을 확인하세요.',403);
        $assignment=$context['assignment']??'';
        if(is_string($assignment)&&preg_match('/^design:(primary|[a-f0-9]{24})$/D',$assignment,$m)){
            if(!Capabilities::can_manage()||($context['deployment']??null)!=='draft')throw new DomainException('본인의 관찰 설계를 선택하세요.',403);
            $design=Observation_Design::read($actor,$m[1]);if(!$design)throw new DomainException('저장한 관찰 설계가 없습니다.',403);
            return ['authorized'=>true,'teacher'=>true,'scope'=>self::designScope($m[1]),'revision'=>$design['revision'],'policyRequired'=>true,'title'=>$design['scope']['name']];
        }
        if(!is_string($assignment)||!preg_match('/^activity:([1-9][0-9]*)$/D',$assignment,$m)||($context['deployment']??null)!==$assignment)throw new DomainException('평가 활동 범위를 확인하세요.',403);
        $activity=Activity_Repository::find((int)$m[1]);if(!$activity)throw new DomainException('평가 활동을 확인하세요.',403);
        $teacher=Capabilities::can_manage()&&(int)$activity['owner_user_id']===$actor;$student=$context['student']??($teacher?0:$actor);
        if(!$teacher&&\FocusTracker\Database\Assessment_Archive::hidden((int)$activity['id']))throw new DomainException('현재 관찰 활동을 찾을 수 없습니다.',403);
        if(!is_int($student)||$student<0||(!$teacher&&($student!==$actor||!Capabilities::can_participate())))throw new DomainException('본인 또는 담당 교사의 평가만 확인할 수 있습니다.',403);
        $revision=Context_Resolver::authorize($actor,$activity['context_type'],$activity['context_id'],$teacher?'report':'participate',$teacher&&$student?$student:null);
        if(!$revision)throw new DomainException('현재 그룹의 평가 권한을 확인하세요.',403);
        $answer=['authorized'=>true,'teacher'=>$teacher,'scope'=>self::scope((int)$activity['id']),'revision'=>hash('sha256',wp_json_encode([$activity['workflow_snapshot'],$activity['starts_at'],$activity['ends_at']])),
            'policyRequired'=>self::required($activity),'title'=>$activity['name'],'returnUrl'=>'/oj-addons/focus-tracker/me',
            'restrictionExpiresAt'=>str_replace(' ','T',$activity['ends_at']).'Z'];
        if(self::required($activity))$answer['policyScope']=self::designScope($activity['design_ref']??'primary');
        $answer['preparationRevision']=$answer['revision'];
        if($student){
            if(Privacy_Guard::state($student)!=='open')throw new DomainException('개인정보 처리 상태로 평가 참여를 중단했습니다.',423);
            $record=self::working($student,(int)$activity['id']);
            if(isset($context['attempt'])&&(!$record||$context['attempt']!==$record['generation']))throw new DomainException('평가 활동 회차가 다릅니다.',409);
            $finished=in_array($activity['status'],['closed','deleted'],true)||$activity['ends_at']<=gmdate('Y-m-d H:i:s')||($record['status']??'')==='finished';
            $answer['native']=['student'=>$student,'attempt'=>$record['generation']??null,'state'=>$finished?'finished':($record?'active':'not_started')];
            if(is_string($record['reservationId']??null))$answer['native']['reservationId']=$record['reservationId'];
            if($operation==='prepare'&&($activity['starts_at']>gmdate('Y-m-d H:i:s')||$finished))throw new DomainException('현재 이 평가 활동을 시작할 수 없습니다.',409);
            if($operation==='request'){
                $request=$payload['request']??[];$path=$request['path']??'';
                $answer['requestAllowed']=($request['kind']??'')==='rest'&&in_array($path,['/focus-tracker/v1/assessment-activities','/focus-tracker/v1/assessment-activities/'.$activity['id'].'/resume','/focus-tracker/v1/assessment-activities/'.$activity['id'].'/end'],true)
                    &&in_array(strtoupper((string)($request['method']??'')),['GET','POST'],true);
                if(($request['kind']??'')==='route'&&($request['key']??'')==='addon.focus_tracker.me'&&strtoupper((string)($request['method']??''))==='GET')$answer['requestAllowed']=true;
                if(($request['kind']??'')==='rest'){
                    if(strtoupper((string)($request['method']??''))==='GET'&&in_array($path,['/focus-tracker/v1/me/summary','/focus-tracker/v1/me/statistics','/focus-tracker/v1/checks/summary'],true))$answer['requestAllowed']=true;
                    if(strtoupper((string)($request['method']??''))==='POST'&&(in_array($path,['/focus-tracker/v1/events','/focus-tracker/v1/tracking/state','/focus-tracker/v1/checks/next'],true)||preg_match('~^/focus-tracker/v1/checks/[1-9][0-9]*/response$~D',(string)$path)))$answer['requestAllowed']=true;
                }
            }
        }
        if($operation==='monitor'){
            $ids=Context_Resolver::verified_learner_ids($actor,$activity['context_type'],$activity['context_id'],$revision);
            if($ids===null)throw new DomainException('현재 평가 명단을 읽지 못했습니다.',503);$cursor=$payload['query']['nativeCursor']??'';
            if(!is_string($cursor)||!preg_match('/^(|0|[1-9][0-9]{0,6})$/D',$cursor))throw new DomainException('참여 명단 위치를 확인하세요.',400);
            $offset=(int)$cursor;$answer['students']=array_slice($ids,$offset,100);$answer['nextCursor']=$offset+100<count($ids)?(string)($offset+100):'';
            if($answer['students']){
                global $wpdb;$keys=[];foreach($answer['students']as$uid)$keys[self::key($uid,(int)$activity['id'])]=$uid;
                $records=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (".implode(',',array_fill(0,count($keys),'%s')).')',...array_keys($keys)),ARRAY_A);
                if(!is_array($records)||$wpdb->last_error!=='')throw new DomainException('평가 활동 상태를 읽지 못했습니다.',503);
                $byStudent=[];foreach($records as$record)$byStudent[$keys[$record['option_name']]]=json_decode($record['option_value'],true,32,JSON_THROW_ON_ERROR);
                $ended=in_array($activity['status'],['closed','deleted'],true)||$activity['ends_at']<=gmdate('Y-m-d H:i:s');
                $answer['students']=array_map(static fn(int $uid):array=>['student'=>$uid]+(isset($byStudent[$uid])?['attempt'=>$byStudent[$uid]['generation'],'nativeState'=>$ended||$byStudent[$uid]['status']==='finished'?'finished':'active']:[]),$answer['students']);
            }
        }
        if($operation==='extend'&&($answer['native']['state']??'')!=='active')throw new DomainException('진행 중인 동일 활동만 연장할 수 있습니다.',409);
        return $answer;
    }
    public static function freeze(array $activity):void{
        if(!self::required($activity))return;$gateway=self::gateway();if(!$gateway)throw new DomainException('평가 참여 연결을 확인하세요.',503);
        $scope=self::scope((int)$activity['id']);$policy=$gateway->policy(get_current_user_id(),$scope);
        $gateway->freezePolicy(get_current_user_id(),$scope,(int)$policy['revision'],'focus-deploy:'.$activity['id'].':'.$policy['revision']);
    }
    public static function registerRoutes():void{
        register_rest_route('focus-tracker/v1','/assessment-activities',['methods'=>'GET','permission_callback'=>[Capabilities::class,'can_participate'],'callback'=>[self::class,'listing']]);
        foreach(['start','resume','end'] as $op)register_rest_route('focus-tracker/v1','/assessment-activities/(?P<id>\d+)/'.$op,['methods'=>'POST','permission_callback'=>[Capabilities::class,'can_participate'],
            'callback'=>static fn(\WP_REST_Request $request)=>self::execute((int)$request['id'],$op,is_array($request->get_json_params())?$request->get_json_params():[])]);
    }
    public static function listing():array|\WP_Error{
        try{
            $actor=get_current_user_id();$success=false;$contexts=Context_Resolver::list_learning_contexts($actor,$success);if(!$success)throw new DomainException('현재 그룹을 읽지 못했습니다.',503);$items=[];
            foreach($contexts as $context)foreach(Activity_Repository::find_active_for_context($context['type'],$context['id'],gmdate('Y-m-d H:i:s')) as $activity){
                if(!self::required($activity)||\FocusTracker\Database\Assessment_Archive::hidden((int)$activity['id']))continue;
                self::authorize($actor,self::scope((int)$activity['id'])+['student'=>$actor],'resume');$record=self::working($actor,(int)$activity['id']);
                $items[$activity['id']]=['id'=>(int)$activity['id'],'title'=>$activity['name'],'scope'=>self::scope((int)$activity['id']),'status'=>$record['status']??'not_started'];
            }
            return ['activities'=>array_values($items)];
        }catch(DomainException $e){return self::failure($e);}
    }
    public static function execute(int $id,string $operation,array $input):array|\WP_Error{
        try{
            $actor=get_current_user_id();$scope=self::scope($id);$auth=self::authorize($actor,$scope+['student'=>$actor],$operation==='start'?'prepare':'resume');
            if(!$auth['policyRequired'])throw new DomainException('이전 관찰 활동은 원래 방식으로 진행합니다.',409);
            $gateway=self::gateway();if(!$gateway)throw new DomainException('평가 참여 연결을 확인하세요.',503);$record=self::working($actor,$id);$prepared=null;
            if($operation==='start'&&!$record){
                $prepared=$gateway->prepare($actor,$scope,'focus-start:'.bin2hex(random_bytes(12)),is_array($input['participation']??null)?$input['participation']:[]);
                global $wpdb;if(false===$wpdb->query('START TRANSACTION'))throw new DomainException('평가 시작을 저장하지 못했습니다.',503);
                try{
                    if(!Privacy_Guard::lock($actor))throw new DomainException('개인정보 처리 상태를 확인하세요.',423);
                    $activity=Activity_Repository::find($id,true);if(!$activity||\FocusTracker\Database\Assessment_Archive::hidden($id)||!self::required($activity)||in_array($activity['status'],['closed','deleted'],true)||$activity['starts_at']>gmdate('Y-m-d H:i:s')||$activity['ends_at']<=gmdate('Y-m-d H:i:s'))throw new DomainException('평가 활동 기간이 바뀌었습니다.',409);
                    $record=self::working($actor,$id);
                    if(!$record){$record=['activity'=>$id,'student'=>$actor,'generation'=>bin2hex(random_bytes(16)),'reservationId'=>$prepared['reservationId']??null,'status'=>'active','startedAt'=>gmdate('c'),'endedAt'=>null];
                        if(false===$wpdb->insert($wpdb->options,['option_name'=>self::key($actor,$id),'option_value'=>wp_json_encode($record),'autoload'=>'no']))throw new DomainException('평가 활동 시작을 저장하지 못했습니다.',503);}
                    if(false===$wpdb->query('COMMIT'))throw new DomainException('평가 시작 확인이 필요합니다. 이어 하기로 확인하세요.',503);
                }catch(\Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
            }
            if(!$record)throw new DomainException('평가 활동 시작을 먼저 선택하세요.',409);
            $context=$scope+['student'=>$actor,'attempt'=>$record['generation']];
            if($operation==='end'&&$record['status']!=='finished'){
                if(($input['generation']??null)!==$record['generation'])throw new DomainException('종료할 평가 회차를 확인하세요.',409);
                global $wpdb;$next=$record;$next['status']='finished';$next['endedAt']=gmdate('c');
                $changed=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",wp_json_encode($next),self::key($actor,$id),wp_json_encode($record)));
                if($changed!==1)throw new DomainException('활동 상태가 바뀌었습니다. 이어 하기로 확인하세요.',409);$record=$next;
            }
            $binding=$prepared?$gateway->begin($actor,$context,$prepared['reservationId'],'focus-begin:'.$record['generation']):$gateway->resume($actor,$context);
            if($record['status']==='finished'&&($binding['participation']['status']??'')==='active')$binding=$gateway->end($actor,$context,'focus-end:'.$record['generation']);
            return ['working'=>$record,'assessmentParticipation'=>$binding];
        }catch(DomainException $e){return self::failure($e);}
    }
    public static function failure(DomainException $e):\WP_Error{return new \WP_Error('focus_tracker_assessment_participation',$e->getMessage(),['status'=>in_array($e->getCode(),[400,403,409,423,503],true)?$e->getCode():503]);}
    public static function assetsHtml():string{
        $assets=self::gateway()?->assets();if(!$assets)return '';$e=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $json=json_encode(['api'=>$assets['api'],'nonce'=>$assets['nonce']],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
        $collector=json_encode(['participation'=>null,'api'=>$assets['api'],'nonce'=>$assets['nonce'],'source'=>'focus-tracker'],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
        return '<link rel="stylesheet" href="'.$e($assets['style']).'"><script type="application/json" data-ftk-participation-assets>'.$json.'</script><script type="application/json" data-ojp-participation-collector>'.$collector.'</script><script defer src="'.$e($assets['script']).'"></script>';
    }
}
