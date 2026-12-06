<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Ui\View;

/** Presentation only. The caller must already have authorized a successful teacher console response. */
final class AssessmentShell
{
    public static function addon(string $route, string $body): bool
    {
        if (preg_match('/<header\b[^>]*>/i',$body,$tag)
            && preg_match('/\sdata-ojp-assessment-shell(?=[\s=>])/i',$tag[0])) { return true; }
        // Existing dedicated assessment routes. Mixed dashboards and addons with their own
        // width controller opt in per view instead, leaving settings, templates and labs alone.
        return in_array($route,[
            'addon.oj_essay_interview.teacher','addon.oj_primm.teacher','addon.oj_physical_computing.assessments',
            'addon.edu_games.typing_evaluations','addon.oj_ml_playgrounds.console.assignments','addon.oj_ml_playgrounds.console.results',
            'addon.oj_ai_dashboard.console.projects','addon.oj_ai_dashboard.console.worksheets',
            'addon.oj_ai_dashboard.console.worksheets.edit','addon.oj_ai_dashboard.console.assignments',
            'addon.oj_ai_dashboard.console.assessments','addon.oj_ai_dashboard.console.reports','addon.oj_ai_dashboard.console.criteria',
        ],true);
    }

    public static function button(int $userId): string
    {
        if ($userId <= 0) { return ''; }
        return '<button hidden type="button" class="ojp-button ojp-assessment-width" data-ojp-assessment-width="'.$userId
            .'" aria-label="넓게 보기" aria-pressed="false" title="넓게 보기"><span aria-hidden="true">↔</span></button>';
    }

    /** Use a previously authorized, site-local parent destination, never a request's return URL. */
    public static function breadcrumb(string $path, string $parent, string $current): string
    {
        if (!str_starts_with($path,'/') || str_starts_with($path,'//') || str_contains($path,'\\')
            || preg_match('/[\x00-\x20\x7f]/',$path)) { return ''; }
        unset($current);
        $e = static fn(string $s): string => htmlspecialchars($s,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
        // D-015: one "← list" back link; the page title and phase rail show where the teacher is.
        return '<a class="ojp-back-link" href="'.$e($path).'"><span aria-hidden="true">←</span> '.$e($parent).'</a>';
    }
}
