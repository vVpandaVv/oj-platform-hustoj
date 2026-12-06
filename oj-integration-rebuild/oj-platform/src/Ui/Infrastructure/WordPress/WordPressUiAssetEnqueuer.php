<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Ui\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetEnqueuer;

final class WordPressUiAssetEnqueuer implements UiAssetEnqueuer
{
    private readonly WordPressUiAssetLocator $assets;
    private bool $metadataAdded = false;

    public function __construct(PluginEnvironment $environment)
    {
        $this->assets = new WordPressUiAssetLocator($environment);
    }

    public function enqueue(): void
    {
        if (
            ! function_exists('wp_enqueue_style')
            || ! function_exists('wp_enqueue_script')
            || ! function_exists('plugins_url')
        ) {
            return;
        }

        wp_enqueue_style(
            'oj-platform-ui-system',
            $this->assets->stylesheetUrl(),
            [],
            null
        );
        wp_enqueue_script(
            'oj-platform-ui',
            $this->assets->scriptUrl(),
            [],
            null,
            ['in_footer' => true, 'strategy' => 'defer']
        );
        wp_enqueue_script(
            'oj-platform-mathjax-loader',
            $this->assets->mathJaxLoaderUrl(),
            ['oj-platform-ui'],
            null,
            ['in_footer' => true, 'strategy' => 'defer']
        );
        if (! $this->metadataAdded && function_exists('wp_add_inline_script')) {
            $metadata = json_encode([
                'stylesheet' => $this->assets->stylesheetUrl(),
                'script' => $this->assets->scriptUrl(),
                'iconSprite' => $this->assets->iconSpriteUrl(),
                'designVersion' => 'clean-workspace-v2',
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            wp_add_inline_script('oj-platform-ui', 'window.OJP=window.OJP||{};window.OJP.uiAssets=Object.freeze('.$metadata.');', 'before');
            $this->metadataAdded = true;
        }
    }

    /** Public action oj_platform_enqueue_ui: local blocks/shortcodes use the canonical assets. */
    public function enqueueEmbedded(): void
    {
        $this->enqueue();
        // A classic shortcode can render after wp_head. WordPress still owns handle de-duplication.
        if (function_exists('did_action') && did_action('wp_head') > 0
            && function_exists('wp_style_is') && ! wp_style_is('oj-platform-ui-system', 'done')
            && function_exists('wp_print_styles')) {
            wp_print_styles(['oj-platform-ui-system']);
        }
    }
}
