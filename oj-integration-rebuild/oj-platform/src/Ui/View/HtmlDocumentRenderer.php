<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Ui\View;

use Closure;
use CodingPanda\OjPlatform\Ui\Asset\UiAssetLocator;
use CodingPanda\OjPlatform\Kernel\Addon\AddonDocumentExtensions;

final class HtmlDocumentRenderer
{
    private ?\Closure $participationBootstrap=null;
    public function attachParticipationBootstrap(callable $bootstrap):void
    {if($this->participationBootstrap!==null){throw new \LogicException('Participation bootstrap already attached.');}$this->participationBootstrap=\Closure::fromCallable($bootstrap);}
    /** @var string|Closure(): string */
    private readonly string|Closure $siteName;

    /** @param string|Closure(): string $siteName */
    public function __construct(
        private readonly UiAssetLocator $assets,
        string|Closure $siteName = 'OJ Platform',
        private readonly ?AddonDocumentExtensions $addonExtensions = null,
        private readonly ?Closure $theme = null
    ) {
        $this->siteName = $siteName;
    }

    public function render(
        string $title,
        string $body,
        string $bodyClass = '',
        int $actorUserId = 0
    ): string {
        $siteName = $this->resolvedSiteName();
        $theme = \CodingPanda\OjPlatform\Shared\Theme\PlatformTheme::normalize($this->theme === null ? [] : ($this->theme)());
        $pageTitle = $title === ''
            ? $siteName
            : $title . ' | ' . $siteName;

        // data-ojp-scheme: auto follows the OS; a saved light/dark choice is
        // applied before first paint so the page never flashes the other scheme.
        return '<!doctype html>'
            . '<html lang="ko" data-ojp-design="clean-v2" data-ojp-scheme="' . $theme['scheme'] . '"><head>'
            . '<meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<meta name="color-scheme" content="light dark">'
            . (function_exists('apply_filters') ? apply_filters('oj_platform_assessment_share_head', '') : '')
            . '<script>(function(){try{var s=window.localStorage.getItem("ojp-color-scheme");'
            . 'if(s==="light"||s==="dark"){document.documentElement.setAttribute("data-ojp-scheme",s);}'
            . '}catch(e){}})();</script>'
            . '<title>' . $this->escape($pageTitle) . '</title>'
            . '<link rel="icon" type="image/svg+xml" href="'
            . $this->escape($this->assets->faviconUrl()) . '">'
            . '<link rel="stylesheet" href="' . $this->escape($this->assets->stylesheetUrl()) . '">'
            . '<style id="ojp-platform-theme">' . \CodingPanda\OjPlatform\Shared\Theme\PlatformTheme::css($theme) . '</style>'
            . '<script type="application/json" data-ojp-platform-theme>' . json_encode(['current'=>$theme,'presets'=>\CodingPanda\OjPlatform\Shared\Theme\PlatformTheme::presets()], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>'
            . '<script type="application/json" data-ojp-ui-assets>' . json_encode([
                'stylesheet'=>$this->assets->stylesheetUrl(), 'script'=>$this->assets->scriptUrl(),
                'iconSprite'=>$this->assets->iconSpriteUrl(), 'designVersion'=>'clean-workspace-v2',
            ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . '</script>'
            . '<script src="' . $this->escape($this->assets->scriptUrl()) . '" defer></script>'
            . '<script src="' . $this->escape($this->assets->mathJaxLoaderUrl()) . '" defer></script>'
            . ($this->addonExtensions?->head($actorUserId) ?? '')
            . ($this->participationBootstrap===null?'':($this->participationBootstrap)($actorUserId))
            . '</head><body class="' . $this->escape($bodyClass) . '"'
            . ($actorUserId > 0 ? ' data-ojp-actor-id="' . $actorUserId . '"' : '') . '>'
            . $body
            . ($this->addonExtensions?->footer($actorUserId) ?? '')
            . '</body></html>';
    }

    public function icon(string $name): string
    {
        if (preg_match('/^[a-z][a-z0-9-]*$/', $name) !== 1) {
            throw new \InvalidArgumentException('아이콘 이름이 올바르지 않습니다.');
        }

        return '<svg class="ojp-icon" aria-hidden="true"><use href="'
            . $this->escape($this->assets->iconSpriteUrl() . '#' . $name)
            . '"></use></svg>';
    }

    private function resolvedSiteName(): string
    {
        $siteName = $this->siteName instanceof Closure
            ? ($this->siteName)()
            : $this->siteName;
        $siteName = trim($siteName);

        return $siteName !== '' ? $siteName : 'OJ Platform';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}
