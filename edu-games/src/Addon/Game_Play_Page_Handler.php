<?php
declare(strict_types=1);

namespace EduGames\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use EduGames\Games\Game_Visibility;
use EduGames\Support\Capabilities;

/**
 * Renders one game's play surface as an oj-platform PublicUI page, reusing
 * the exact same Renderer used by the shortcode/block embedding paths so
 * markup stays in one place regardless of entry point.
 */
final class Game_Play_Page_Handler implements AddonPageHandlerV1 {
    /** @var callable */
    private $renderer;
    private string $game_id;
    private string $title;

    public function __construct(string $game_id, string $title, callable $renderer) {
        $this->game_id = $game_id;
        $this->title = $title;
        $this->renderer = $renderer;
    }

    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        if (\EduGames\Games\Experience_Separation::moved($this->game_id)) return Page_Response::themed('개념 체험',\EduGames\Games\Experience_Separation::notice($this->game_id));
        // The code practice page belongs to the cipher vault and closes with it.
        $gate = 'character-code' === $this->game_id ? array($this->game_id, 'cipher-vault') : array($this->game_id);
        if (! Capabilities::can_preview_closed() && in_array(false, array_map(array(Game_Visibility::class, 'is_open'), $gate), true)) {
            return Page_Response::denied(__('이 게임은 현재 공개되지 않았습니다.', 'edu-games'));
        }

        try { $shared=Game_Assessment_Share::host()?->pageState($request->query()); }
        catch (\DomainException) { return Page_Response::denied('수업 화면에서 이 게임을 다시 열어 주세요.'); }
        if ($shared && $shared['game'] !== $this->game_id) return AddonPageResponseV1::html('찾을 수 없음', esc_html('요청한 게임을 찾을 수 없습니다.'), 404);
        $body = (string) call_user_func($this->renderer, array(), false);
        if(\EduGames\Games\Help_Catalog::get($this->game_id)){
            $selection=\EduGames\Games\Help_Catalog::selection($this->game_id);
            $body='<div data-ojp-chat-context="'.esc_attr(wp_json_encode($selection)).'">'.$body.'</div>';
        }

        return Page_Response::themed($this->title, $body);
    }
}
