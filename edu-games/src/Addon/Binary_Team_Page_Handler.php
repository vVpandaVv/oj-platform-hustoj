<?php
declare(strict_types=1);
namespace EduGames\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1};
use EduGames\Blocks\Binary_Team_Renderer;
use EduGames\Games\Game_Visibility;
use EduGames\Support\Capabilities;

final class Binary_Team_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        if (!Game_Visibility::is_open('binary-conversion')&&!Capabilities::can_preview_closed()) return Page_Response::denied('이진수 게임은 현재 공개되지 않았습니다.');
        $selection=\EduGames\Games\Help_Catalog::selection('binary-conversion',true);
        return Page_Response::themed(__('이진수 아케이드 팀전','edu-games'),'<div data-ojp-chat-context="'.esc_attr(wp_json_encode($selection)).'">'.Binary_Team_Renderer::render().'</div>');
    }
}
