<?php
declare(strict_types=1);

namespace EduGames\Frontend;

final class Keyword_Rain_Assets {
    public static function register(): void {
        if (is_admin()) {
            return;
        }

        wp_register_style(
            'edu-games-keyword-rain',
            plugins_url('blocks/keyword-rain/style.css', EDU_GAMES_FILE),
            array('oj-platform-ui-system'),
            self::asset_version('blocks/keyword-rain/style.css')
        );

        wp_register_script(
            'edu-games-keyword-rain',
            plugins_url('blocks/keyword-rain/view.js', EDU_GAMES_FILE),
            array('oj-platform-ui', 'edu-games-rank-pager','edu-games-progress'),
            self::asset_version('blocks/keyword-rain/view.js'),
            true
        );
    }

    public static function enqueue(): void {
        if (is_admin()) {
            return;
        }

        \EduGames\Blocks\Game_Shell_Renderer::platform_assets();
        wp_enqueue_style('edu-games-keyword-rain');
        wp_enqueue_script('edu-games-keyword-rain');
    }

    private static function asset_version(string $relative_path): string {
        $path = EDU_GAMES_PATH . ltrim($relative_path, '/');

        return is_readable($path) ? (string) filemtime($path) : EDU_GAMES_VERSION;
    }
}
