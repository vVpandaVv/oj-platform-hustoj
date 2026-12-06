<?php
declare(strict_types=1);
namespace OjLogicLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
final class PageHandler implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $templates=PracticeTemplates::host();
        try { $state=$templates?->pageState($request->query()); }
        catch (\DomainException) { return AddonPageResponseV1::html('접근 제한', esc_html('수업 화면에서 이 실습을 다시 열어 주세요.'), 403); }
        try{ParticipationResources::guard(['kind'=>'route','key'=>$request->routeKey(),'method'=>'GET','path'=>'/oj-addons/oj-logic-lab/learn','parameters'=>$request->parameters(),'query'=>$request->query()]);}
        catch(\DomainException $e){return AddonPageResponseV1::html('평가 참여 제한',esc_html($e->getMessage()),in_array($e->getCode(),[403,409,423,503],true)?$e->getCode():503);}
        $controls=$templates?->controls((int)get_current_user_id()) ?? '';
        if ($templates?->allowed((int)get_current_user_id())) {
            $controls.='<button type="button" class="ojp-button" data-save-logic-design data-endpoint="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('oj_logic_save_design')).'">현재 회로를 수업 자료로 저장</button>';
        }
        $start=$state ? ' data-start="'.htmlspecialchars(json_encode($state,JSON_THROW_ON_ERROR),ENT_QUOTES,'UTF-8').'"' : '';
        $key = htmlspecialchars(hash('sha256', home_url('/') . ':' . get_current_user_id() . ($state ? ':lesson:'.$request->query()['lab_ref'] : '')), ENT_QUOTES, 'UTF-8');
        return AddonPageResponseV1::page('논리회로 실습', '<div class="oj-logic-lab" data-logic-lab'.$start.' data-storage-key="' . $key . '"><p role="status">논리회로 실습을 준비하고 있습니다.</p><noscript>이 실습에는 JavaScript가 필요합니다.</noscript>'.($controls!==''?'<div data-lab-sharing>'.$controls.'</div>':'').'</div>', 'immersive', false);
    }
}
