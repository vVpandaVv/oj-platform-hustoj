<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonPageHandlerV1, AddonPageRequestV1, AddonPageResponseV1};

final class Page implements AddonPageHandlerV1
{
    public function __construct(private readonly bool $teacher) {}

    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $config = [
            'api' => rest_url(Rest::NS . '/'),
            'nonce' => wp_create_nonce('wp_rest'),
            'workflowAvailable' => interface_exists('\\CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonAssessmentWorkflowManifestBuilderV1'),
            'userId' => (int) get_current_user_id(),
            'participationAvailable' => Participation::gateway() !== null,
            'teacher' => $this->teacher,
            'student' => !$this->teacher,
            // D-013: saved library items use the platform sharing scopes (Addon API 1.14) when available.
            'sharing' => $this->teacher && \OJ\EssayInterview\Core\Plugin::schools() !== null,
        ];
        // The teacher console starts with the platform page header. The script fills the title, the back link
        // and the primary actions; inside one assessment the step bar follows the header as item navigation.
        $header = $this->teacher
            ? '<header class="ojp-workspace__header ojei-workbar" data-ojei-header data-ojp-return>'
                . '<div class="ojei-header-return" data-ojei-return-row hidden><a class="ojp-button" href="?" data-ojei-back hidden><span aria-hidden="true">←</span> 평가 목록</a>'
                . '<span class="ojp-badge" data-ojei-state></span></div>'
                . '<div class="ojp-workspace__identity ojei-workbar-identity"><h1 data-ojei-title>논술 문답 평가</h1></div>'
                . '<div class="ojei-header-tools"><div class="ojp-workspace__actions" data-ojei-actions></div>'
                . '<div class="ojei-header-secondary" data-ojp-workbar-secondary></div></div></header>'
            : '';
        $body = '<div class="ojei ojp-workspace" data-ojei data-config="' . esc_attr((string) wp_json_encode($config)) . '">' . $header
            . '<p role="status">평가를 불러오는 중입니다.</p><noscript>문답 평가를 이용하려면 JavaScript를 켜 주세요.</noscript></div>';
        // D-015: the teacher console has no width control of its own; the platform's "넓게 보기" (AssessmentShell)
        // widens it. Older platforms simply keep the standard width. Learners keep the wide interview layout.
        return AddonPageResponseV1::page('논술 문답 평가', $body, $this->teacher ? 'standard' : 'wide', true);
    }
}
