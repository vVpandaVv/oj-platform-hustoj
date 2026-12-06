<?php
declare(strict_types=1);
namespace OjPrimm\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1;

/** Native evaluation remains the owner of its source and assignment context. */
final class WorkflowController {
    public static function registerRoutes(): void {
        register_rest_route('oj-primm/v1', '/teacher/workflow/(?P<evaluation>[A-Za-z0-9:_-]+)', [
            'methods'=>'POST', 'callback'=>[self::class,'handle'],
            'permission_callback'=>[self::class,'authorize'],
        ]);
    }
    public static function authorize(\WP_REST_Request $request): bool|\WP_Error {
        if (get_current_user_id()<1 || !(current_user_can(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(\OjPrimm\Addon\Registration::TEACH)))) return new \WP_Error('assessment_forbidden','평가를 관리할 권한이 없습니다.',['status'=>403]);
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'),'wp_rest')) return new \WP_Error('assessment_nonce','로그인 상태를 확인하고 다시 시도하세요.',['status'=>403]);
        return true;
    }
    public static function handle(\WP_REST_Request $request): mixed {
        $allowed=self::authorize($request); if($allowed!==true)return $allowed;
        try {
            if(strlen($request->get_body())>1048576)throw new \InvalidArgumentException('평가 요청이 너무 큽니다.');
            $gateway=(\OjPrimm\Core\Plugin::runtime() && method_exists(\OjPrimm\Core\Plugin::runtime(),'assessmentWorkflow') ? \OjPrimm\Core\Plugin::runtime()->assessmentWorkflow() : null);
            if(!$gateway instanceof AddonAssessmentWorkflowCommandGatewayV1)throw new \RuntimeException('공통 평가 연결을 확인하세요.');
            $command=$request->get_param('command');
            if(!is_array($command)||array_is_list($command))throw new \InvalidArgumentException('평가 요청을 확인하세요.');
            $action=$command['action']??'';$evaluation=(string)$request->get_url_params()['evaluation'];
            $items=$action==='bulk'?($command['payload']['items']??null):[$command];
            if(!is_array($items)||!array_is_list($items)||!$items)throw new \InvalidArgumentException('처리할 학생을 선택하세요.');
            foreach($items as $item){
                if(!is_array($item))throw new \InvalidArgumentException('학생별 요청을 확인하세요.');
                $context=$item['context']??($action==='read'?$item:null);
                if(!is_array($context)||($context['source']??null)!=='oj-primm'||($context['evaluation']??null)!==$evaluation||($context['assignment']??null)!==$evaluation)throw new \DomainException('현재 평가와 배포 문맥이 다릅니다.',403);
                if(!is_int($context['student']??null)||$context['student']<0)throw new \InvalidArgumentException('학생을 선택하세요.');
            }
            $actor=get_current_user_id();
            if($action==='read'){
                $context=$command['context']??$command;
                $context=array_replace($context,array_intersect_key($command,['rosterCursor'=>true,'rosterRevision'=>true]));
                $data=$gateway->read($actor,$context)+['clientAssets'=>$gateway->assets(),'actor'=>$actor];
            }elseif($action==='ai.routing')$data=$gateway->aiRouting($actor,$command['context'],(string)($command['task']??''));
            elseif(in_array($action,['report.read','report.snapshot'],true))$data=$gateway->reportSnapshot($actor,$command['context'],(string)($command['version']??'approved'));
            else $data=$gateway->execute($actor,$command);
            $response=rest_ensure_response($data);$response->header('Cache-Control','private, no-store');return $response;
        }catch(\DomainException|\InvalidArgumentException $error){
            return new \WP_Error('assessment_rejected',$error->getMessage(),['status'=>in_array($error->getCode(),[403,409],true)?$error->getCode():400]);
        }catch(\Throwable){return new \WP_Error('assessment_unavailable','평가 연결을 확인하지 못했습니다. 원래 활동 기록은 그대로 유지됩니다.',['status'=>503]);}
    }
}
