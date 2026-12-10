<?php
declare(strict_types=1);
namespace TeachingTools\Rest\Controllers;

use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use TeachingTools\Addon\Seating\Runtime_Bridge;
use TeachingTools\Database\Installer;
use TeachingTools\Sessions\{Assessment_Archive,Tool_Session_Repository};
use TeachingTools\Support\Capabilities;

final class Assessment_Archive_Controller {
    public static function register_routes():void {
        register_rest_route('teaching-tools/v1','/sessions/assessments',['methods'=>'GET','callback'=>[self::class,'index'],'permission_callback'=>[self::class,'authorize']]);
        register_rest_route('teaching-tools/v1','/sessions/assessments/(?P<id>[1-9][0-9]*)/archive',['methods'=>'POST','callback'=>[self::class,'change'],'permission_callback'=>[self::class,'authorize']]);
    }
    public static function authorize(\WP_REST_Request $request):bool|\WP_Error {
        if(get_current_user_id()<1||!Capabilities::can_host())return new \WP_Error('assessment_forbidden','평가를 관리할 권한이 없습니다.',['status'=>403]);
        if(!wp_verify_nonce($request->get_header('X-WP-Nonce'),'wp_rest'))return new \WP_Error('assessment_nonce','로그인 상태를 확인하고 다시 시도하세요.',['status'=>403]);
        return true;
    }
    private static function group(array $row,int $actor):string {
        if(!Assessment_Archive::eligible($row)||(int)$row['owner_user_id']!==$actor)throw new \DomainException('본인이 배포한 그룹 평가를 선택하세요.',403);
        $decision=Runtime_Bridge::contexts()?->authorize(new AddonContextAccessRequestV1($actor,'group',(string)$row['context_id'],'report'));
        if(!$decision?->isAllowed()||$decision->snapshot()?->id()!==$row['context_id']||$decision->snapshot()?->lifecycleState()!=='active')throw new \DomainException('현재 그룹의 평가 관리 권한을 확인하세요.',403);
        return $decision->snapshot()->label();
    }
    public static function index(\WP_REST_Request $request):mixed {
        if(($allowed=self::authorize($request))!==true)return $allowed;
        try{
            global $wpdb;$actor=get_current_user_id();$before=filter_var($request->get_param('beforeId')??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);$archived=$request->get_param('archived')??'false';
            if($before===false||!in_array($archived,['true','false'],true))throw new \DomainException('평가 목록 조건을 확인하세요.',400);
            $sql='SELECT id,owner_user_id,tool_type,mode,context_type,context_id,status,created_at,expires_at FROM '.Installer::sessions_table()." WHERE owner_user_id=%d AND mode='live' AND context_type='group' AND tool_type IN ('quiz','quickboard','timeattack','classroom') AND status IN ('active','ended')";$args=[$actor];if($before){$sql.=' AND id<%d';$args[]=$before;}$sql.=' ORDER BY id DESC LIMIT 21';
            $rows=$wpdb->get_results($wpdb->prepare($sql,...$args),ARRAY_A);if(!is_array($rows)||$wpdb->last_error!=='')throw new \DomainException('평가 목록을 읽지 못했습니다.',503);
            $more=count($rows)>20;$rows=array_slice($rows,0,20);$cursor=$more?(int)end($rows)['id']:null;$flags=Assessment_Archive::many(array_column($rows,'id'));$items=[];$groups=[];
            foreach($rows as $row){$id=(int)$row['id'];if($flags[$id]['archived']!==($archived==='true'))continue;
                $group=$row['context_id'];if(!array_key_exists($group,$groups)){try{$groups[$group]=self::group($row,$actor);}catch(\DomainException $e){if($e->getCode()!==403)throw $e;$groups[$group]=false;}}if($groups[$group]===false)continue;
                $items[]=['id'=>$id,'tool'=>$row['tool_type'],'group'=>$group,'groupLabel'=>$groups[$group],'status'=>$row['status'],'createdAt'=>$row['created_at'],'expiresAt'=>$row['expires_at'],'archived'=>$flags[$id]['archived'],'revision'=>$flags[$id]['revision'],'ref'=>'session:'.$id.':g:'.substr($group,6)];
            }return rest_ensure_response(['items'=>$items,'nextBeforeId'=>$cursor]);
        }catch(\DomainException $e){return new \WP_Error('assessment_archive',$e->getMessage(),['status'=>in_array($e->getCode(),[400,403,409,503],true)?$e->getCode():503]);}
    }
    public static function change(\WP_REST_Request $request):mixed {
        if(($allowed=self::authorize($request))!==true)return $allowed;
        try{
            $input=$request->get_json_params();if(!is_array($input)||!is_int($input['revision']??null)||$input['revision']<0||!is_bool($input['archived']??null))throw new \DomainException('보관 여부와 최신 판을 확인하세요.',400);
            $id=(int)$request['id'];$row=Tool_Session_Repository::find($id);if(!$row)throw new \DomainException('평가를 찾을 수 없습니다.',403);$actor=get_current_user_id();self::group($row,$actor);
            return rest_ensure_response(Assessment_Archive::change($id,$actor,$input['revision'],$input['archived']));
        }catch(\DomainException $e){return new \WP_Error('assessment_archive',$e->getMessage(),['status'=>in_array($e->getCode(),[400,403,409,503],true)?$e->getCode():503]);}
    }
}
