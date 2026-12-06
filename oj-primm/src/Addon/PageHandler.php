<?php

declare(strict_types=1);

namespace OjPrimm\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;

final class PageHandler implements AddonPageHandlerV1
{
    public function __construct(private readonly string $mode) {}

    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $teacher = $this->mode === 'teacher';
        $title = $teacher ? 'PRIMM 수업' : 'PRIMM 활동';
        $config = htmlspecialchars((string) wp_json_encode([
            'mode' => $this->mode, 'restUrl' => rest_url('oj-primm/v1/'),
            'sharedDesigns' => $teacher && function_exists('has_action') && has_action('oj_assessment_share_upload_button')
                ? \OjPrimm\Core\Plugin::assessmentShare()->designs((int)get_current_user_id()) : null,
            'nonce' => wp_create_nonce('wp_rest'),
            'workflowResultUrl' => home_url('/assessments/result'),
            'workflowAvailable' => interface_exists('\\CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonAssessmentWorkflowManifestBuilderV1'), 'userId' => get_current_user_id(),
            'isAdmin' => \OjPrimm\Support\Settings::canOperate(),
        ]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = '<div class="ojprimm ojp-workspace ojp-workspace--editor" data-oj-primm' . ($teacher ? ' data-ojp-teacher-workspace="compact"' : '') . ' data-config="' . $config . '">'
            . '<header class="ojp-workspace__header ojprimm-workbar" data-primm-header><div class="ojp-workspace__identity"><h1>' . $title
            . '</h1></div></header><p class="ojprimm-status" data-primm-status role="status" aria-live="polite">'
            . '활동을 불러오고 있습니다.</p><div class="ojp-workspace__body" data-primm-content></div>'
            . '<noscript><p>PRIMM 활동을 진행하려면 브라우저에서 JavaScript를 켜 주세요.</p></noscript></div>';
        return AddonPageResponseV1::page($title, $body, $teacher ? 'standard' : 'wide', true);
    }
}
