<?php
declare(strict_types=1);

namespace EduGames\Blocks;

final class Block_Registrar {
    public static function register(): void {
        if (function_exists('add_filter')) {
            add_filter('block_type_metadata', array(__CLASS__, 'metadata'));
            add_filter('block_type_metadata_settings', array(__CLASS__, 'asset_dependencies'), 10, 2);
        }
        $blocks = array(
            'ai-classifier-lab',
            'ai-model-lab',
            'binary-arcade',
            'binary-team',
            'character-code',
            'code-typing',
            'data-extraction',
            'data-visualization',
            'data-structure-lab',
            'device-matching',
            'device-team',
            'game-hub',
            'game-leaderboard',
            'group-leaderboard',
            'image-data',
            'keyword-rain',
            'missing-values',
            'outlier-detection',
            'player-stats',
        );

        foreach ($blocks as $block) {
            $path = EDU_GAMES_PATH . 'blocks/' . $block;

            if (is_dir($path)) {
                register_block_type($path);
            }
        }
    }

    /** Keep WordPress metadata assets on the same current public UI graph. */
    public static function metadata(array $metadata): array {
        if (!isset($metadata['name']) || !is_string($metadata['name']) || !str_starts_with($metadata['name'], 'edu-games/')) {
            return $metadata;
        }
        $metadata['version'] = EDU_GAMES_VERSION;
        foreach (array('style' => 'oj-platform-ui-system', 'viewScript' => 'oj-platform-ui') as $field => $handle) {
            if (!isset($metadata[$field])) continue;
            $assets = is_array($metadata[$field]) ? $metadata[$field] : array($metadata[$field]);
            $metadata[$field] = array_values(array_unique(array_merge(array($handle), $assets)));
        }
        return $metadata;
    }

    /** WordPress has registered file: assets before this settings filter runs. */
    public static function asset_dependencies(array $settings, array $metadata): array {
        if (!isset($metadata['name']) || !is_string($metadata['name']) || !str_starts_with($metadata['name'], 'edu-games/')) {
            return $settings;
        }
        foreach (array('style_handles' => array('wp_styles', 'oj-platform-ui-system'), 'view_script_handles' => array('wp_scripts', 'oj-platform-ui')) as $field => $bridge) {
            if (!function_exists($bridge[0])) continue;
            $registry = $bridge[0]();
            foreach ($settings[$field] ?? array() as $handle) {
                if ($handle === $bridge[1] || !isset($registry->registered[$handle])) continue;
                $asset = $registry->registered[$handle];
                $asset->deps = array_values(array_unique(array_merge(array($bridge[1]), $asset->deps)));
            }
        }
        return $settings;
    }
}
