<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress;

final class WordPressClassBlockAssets
{
    public static function url(string $file): string
    {
        $path = 'resources/features/class-blocks/'.$file;
        $url = plugins_url($path, OJ_PLATFORM_FILE);
        return $url.(str_contains($url,'?') ? '&' : '?').'ver='.rawurlencode(OJ_PLATFORM_VERSION);
    }
}
