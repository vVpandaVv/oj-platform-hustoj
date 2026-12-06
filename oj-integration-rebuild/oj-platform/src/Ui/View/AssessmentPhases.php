<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Ui\View;

final class AssessmentPhases
{
    /** @param array<string,string> $links Authorized phase labels and their local destinations. */
    public static function nav(array $links, string $active): string
    {
        // D-015: same phase rail as addon assessments; the console owns its look.
        $html = '<nav class="ojp-assessment-steps" data-ojp-teacher-phases="v1" aria-label="평가 단계">';
        foreach ($links as $label => $url) {
            $html .= '<a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'"'
                .($label === $active ? ' aria-current="step"' : '').'>'.htmlspecialchars($label, ENT_QUOTES, 'UTF-8').'</a>';
        }
        return $html.'</nav>';
    }
}
