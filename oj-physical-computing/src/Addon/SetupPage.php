<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1};
use OjPhysicalComputing\Support\Settings;
final class SetupPage implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $header='<header class="ojp-page-header"><div><p class="ojp-eyebrow">피지컬 컴퓨팅</p><h1>설정</h1><p>실행 서비스 연결·설치 명령·학생 기록 보관 기간을 관리합니다.</p></div></header>';
        if(!\OjPhysicalComputing\Support\PlatformAccess::canConfigure())return AddonPageResponseV1::page('피지컬 컴퓨팅 설정','<div class="ojphysical">'.$header.'<p class="ojp-notice ojp-notice--warning">피지컬 컴퓨팅 관리 권한이 있어야 실행기를 설정할 수 있습니다.</p></div>','standard',true);
        $config=htmlspecialchars(wp_json_encode(['mode'=>'teacher','restUrl'=>rest_url('oj-physical-computing/v1/'),'nonce'=>wp_create_nonce('wp_rest')]),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        return AddonPageResponseV1::page('피지컬 컴퓨팅 설정','<div class="ojphysical ojpc-settings" data-config="'.$config.'" data-pc-settings>'.$header.Settings::consoleHtml().'</div>','standard',true);
    }
}
