<?php
declare(strict_types=1);
namespace OjNetworkLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OjNetworkLab\Support\Settings;
/** 콘솔 › 실습 › 네트워크 실습 › 설정. Site admins or educators with the 네트워크 실습 설정 capability. */
final class SettingsPageHandler implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $header = '<section class="ojp-workspace ojp-workspace--editor" data-ui-rebuild="20261204"><header class="ojp-workspace__header"><div class="ojp-workspace__identity"><h1>네트워크 실습 설정</h1><p>서버 프로젝트 보관 기간과 삭제 동작을 정합니다.</p></div></header>';
        if (!Settings::canManage()) {
            return AddonPageResponseV1::page('네트워크 실습 설정', $header . '<div class="ojp-empty-state"><div><strong>설정 권한이 필요합니다</strong><p>사이트 관리자나 [네트워크 실습 설정] 권한을 받은 교사가 정합니다.</p></div></div></section>', 'standard', true, 403);
        }
        return AddonPageResponseV1::page('네트워크 실습 설정', $header . Settings::form(isset($request->query()['saved'])).'</section>', 'standard', true);
    }
}
