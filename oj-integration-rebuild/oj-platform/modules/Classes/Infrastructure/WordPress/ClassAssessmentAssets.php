<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress;

final class ClassAssessmentAssets
{
    public static function rubricSources(int $actor): array
    {
        $sources = [];
        foreach (apply_filters('oj_assessment_share_providers_v2', []) as $kind=>$p) {
            if (is_string($p['rubric_library_label'] ?? null) && is_callable($p['rubric_library_page'] ?? null)
                && is_callable($p['can_import'] ?? null) && $p['can_import']($actor)) {
                $sources[$kind] = ['label'=>$p['rubric_library_label'], 'page'=>$p['rubric_library_page']];
            }
        }
        return $sources;
    }

    /** D-016 bulk approval and per-student report printing. */
    public static function report(): string
    {
        return plugins_url('resources/features/assessment-report/report.js', OJ_PLATFORM_FILE)
            .'?ver='.rawurlencode(OJ_PLATFORM_VERSION);
    }

    /** D-017 step layout (student list and selected-student panel) for the class assessment. */
    public static function style(): string
    {
        return plugins_url('resources/features/assessment-report/class-assessment.css', OJ_PLATFORM_FILE)
            .'?ver='.rawurlencode(OJ_PLATFORM_VERSION);
    }

    public static function editor(): string
    {
        return plugins_url('resources/features/class-problem-assessment/editor.js', OJ_PLATFORM_FILE)
            .'?ver='.rawurlencode(OJ_PLATFORM_VERSION);
    }
}
