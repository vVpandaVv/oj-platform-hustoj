<?php
declare(strict_types=1);
namespace EduGames\Blocks;
final class Typing_Rhythm_Renderer {
    public static function embed(): string {
        if (!\EduGames\Games\Game_Visibility::is_open('typing-rhythm') || !\EduGames\Support\Capabilities::can_play()) return '';
        Game_Shell_Renderer::assets();
        wp_enqueue_style('edu-games-code-typing');
        wp_enqueue_style('edu-games-rhythm-text',plugins_url('assets/typing/rhythm-text.css',EDU_GAMES_FILE),['edu-games-code-typing'],(string)filemtime(EDU_GAMES_PATH.'assets/typing/rhythm-text.css'));
        wp_enqueue_script('edu-games-rhythm-text',plugins_url('assets/typing/rhythm-text.js',EDU_GAMES_FILE),[],(string)filemtime(EDU_GAMES_PATH.'assets/typing/rhythm-text.js'),true);
        wp_enqueue_style('edu-games-rhythm-focus',plugins_url('assets/typing/rhythm-focus.css',EDU_GAMES_FILE),['edu-games-rhythm-text'],(string)filemtime(EDU_GAMES_PATH.'assets/typing/rhythm-focus.css'));
        wp_enqueue_script('edu-games-rhythm-focus',plugins_url('assets/typing/rhythm-focus.js',EDU_GAMES_FILE),[],(string)filemtime(EDU_GAMES_PATH.'assets/typing/rhythm-focus.js'),true);
        wp_enqueue_script('edu-games-rhythm-game',plugins_url('assets/typing/rhythm.js',EDU_GAMES_FILE),['oj-platform-ui','edu-games-shell','edu-games-rhythm-text','edu-games-rhythm-focus'],(string)filemtime(EDU_GAMES_PATH.'assets/typing/rhythm.js'),true);
        return self::render();
    }
    public static function render(array $attributes=[],bool $block=false): string {
        Game_Shell_Renderer::platform_assets();
        return '<section class="ojp-app code-typing-block" data-typing-rhythm data-user="'.(int)get_current_user_id().'" data-rhythm-worker="'.esc_url(plugins_url('assets/typing/rhythm-analysis.js',EDU_GAMES_FILE)).'" data-api="'.esc_url(rest_url('edu-games/v1/games/typing-rhythm')).'" data-nonce="'.esc_attr(wp_create_nonce('wp_rest')).'" data-hub="'.esc_url(home_url('/oj-addons/edu-games/games')).'" data-ranking="'.esc_url(home_url('/oj-addons/edu-games/ranking?game=typing-rhythm')).'"></section>';
    }
}
