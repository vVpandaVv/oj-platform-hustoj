<?php
declare(strict_types=1);
namespace OjOsLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OjOsLab\Support\Settings;
/** 콘솔 › 실습 › 운영체제 실습 › 설정. Site admins or educators with the 운영체제 실습 설정 capability. */
final class SettingsPageHandler implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $header = '<header class="ojp-workspace__header"><div class="ojp-workspace__identity"><p class="ojp-eyebrow">운영체제 실습</p><h1>설정</h1><p>서버 프로젝트 보관 기간·한도와 삭제 동작을 정합니다.</p></div></header>';
        if (!Settings::canManage()) {
            return AddonPageResponseV1::page('운영체제 실습 설정', $header . '<div class="ojp-empty-state"><div><strong>설정 권한이 필요합니다</strong><p>사이트 관리자나 [운영체제 실습 설정] 권한을 받은 교사가 정합니다.</p></div></div>', 'standard', true, 403);
        }
        return AddonPageResponseV1::page('운영체제 실습 설정', '<section class="ojp-workspace ojp-workspace--editor" data-ui-rebuild="20261204">' . $header . Settings::form(isset($request->query()['saved'])) . '</section>', 'standard', true);
    }
}
