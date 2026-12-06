<?php
declare(strict_types=1);
namespace EduGames\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1};
use EduGames\Games\Game_Visibility;
use EduGames\Support\Capabilities;
final class Device_Team_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        if (!Game_Visibility::is_open('device-matching')&&!Capabilities::can_preview_closed()) return Page_Response::denied('장치 카드 게임은 현재 공개되지 않았습니다.');
        $selection=\EduGames\Games\Help_Catalog::selection('device-matching',true);
        return Page_Response::themed(__('장치 카드 매칭 팀전','edu-games'),'<div data-ojp-chat-context="'.esc_attr(wp_json_encode($selection)).'">'.\EduGames\Blocks\Device_Team_Renderer::render().'</div>');
    }
}
