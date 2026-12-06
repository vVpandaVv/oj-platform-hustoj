<?php
declare(strict_types=1);
namespace OjNetworkLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OjNetworkLab\Storage\ProjectValidator;
final class PageHandler implements AddonPageHandlerV1
{
    public function __construct(private readonly bool $console = false) {}
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $templates = PracticeTemplates::host();
        try { $state=$templates?->pageState($request->query()); }
        catch (\DomainException) { return AddonPageResponseV1::html('접근 제한', esc_html('수업 화면에서 이 실습을 다시 열어 주세요.'), 403); }
        try{ParticipationResources::guard(['kind'=>'route','key'=>$request->routeKey(),'method'=>'GET','path'=>'/oj-addons/oj-network-lab/learn','parameters'=>$request->parameters(),'query'=>$request->query()]);}
        catch(\DomainException $e){return AddonPageResponseV1::html('평가 참여 제한',esc_html($e->getMessage()),in_array($e->getCode(),[403,409,423,503],true)?$e->getCode():503);}
        $config = htmlspecialchars((string) wp_json_encode([
            'sharedStart'=>$state, 'sharedRef'=>$state ? $request->query()['lab_ref'] : null,
            'restUrl' => rest_url('oj-network-lab/v1/'), 'nonce' => wp_create_nonce('wp_rest'),
            'userId' => get_current_user_id(), 'siteKey' => substr(hash('sha256', home_url('/')), 0, 16),
            'assetUrl' => plugins_url('resources/js/', OJ_NETWORK_LAB_FILE), 'version' => OJ_NETWORK_LAB_VERSION,
            'engineVersion' => ProjectValidator::ENGINE_VERSION,
        ]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $sharing = $this->console ? ($templates?->controls((int)get_current_user_id()) ?? '') : '';
        return AddonPageResponseV1::page('네트워크 실습', '<div class="oj-network-lab' . ($this->console ? ' is-console' : '') . '" data-network-lab data-config="' . $config . '"><p role="status">네트워크 실습을 준비하고 있습니다.</p><noscript>이 실습에는 JavaScript가 필요합니다.</noscript>'.($sharing!==''?'<div data-lab-sharing>'.$sharing.'</div>':'').'</div>', 'wide', true);
    }
}
