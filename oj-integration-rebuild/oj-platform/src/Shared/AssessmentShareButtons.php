<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared;

final class AssessmentShareButtons
{
    public static function upload(string $kind): string
    {
        return self::render('oj_assessment_share_upload_button', $kind);
    }

    public static function download(string $kind, string|int $id): string
    {
        return self::render('oj_assessment_share_download_button', $kind, (string) $id);
    }

    private static function render(string $hook, string ...$arguments): string
    {
        if (!function_exists('has_action') || !has_action($hook)) {
            return '';
        }
        ob_start();
        try {
            do_action($hook, ...$arguments);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
