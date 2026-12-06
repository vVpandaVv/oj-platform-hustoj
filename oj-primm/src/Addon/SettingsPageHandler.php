<?php

declare(strict_types=1);

namespace OjPrimm\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OjPrimm\Support\Settings;

/** 교사 메뉴 › PRIMM 수업 › 설정: record retention, deletion on uninstall and generation limits. */
final class SettingsPageHandler implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $header = '<header class="ojp-workspace__header"><div class="ojp-workspace__identity"><p class="ojp-eyebrow">PRIMM 수업</p><h1>PRIMM 설정</h1>'
            . '<p>학습 기록 보관 기간, 삭제 시 처리와 AI 생성 작업 한도를 정합니다.</p></div></header>';
        if (! Settings::canManage()) {
            $body = '<div class="ojprimm ojprimm-settings ojp-workspace ojp-workspace--editor">' . $header . '<div class="ojp-empty-state"><div><strong>설정 권한이 필요합니다</strong>'
                . '<p>보관 기간과 생성 한도는 애드온 권한 화면에서 PRIMM 관리 단계를 받은 역할이 정합니다.</p></div></div></div>';
            return AddonPageResponseV1::page('PRIMM 설정', $body, 'standard', true, 403);
        }
        $saved = isset($request->query()['saved'])
            ? '<div class="ojp-notice ojp-notice--success" role="status" data-ojp-flash><strong>설정을 저장했습니다</strong></div>' : '';
        $body = '<div class="ojprimm ojprimm-settings ojp-workspace ojp-workspace--editor">' . $header . $saved . Settings::form() . '</div>';
        return AddonPageResponseV1::page('PRIMM 설정', $body, 'standard', true);
    }
}
