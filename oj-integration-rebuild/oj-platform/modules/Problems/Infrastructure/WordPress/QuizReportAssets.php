<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress;

final class QuizReportAssets
{
    /** D-016 per-student report printing shared with class assessments. */
    public static function script(): string
    {
        return plugins_url('resources/features/assessment-report/report.js', OJ_PLATFORM_FILE)
            .'?ver='.rawurlencode(OJ_PLATFORM_VERSION);
    }
}
