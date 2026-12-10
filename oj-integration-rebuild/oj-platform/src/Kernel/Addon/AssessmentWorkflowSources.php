<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use DomainException;

/** Re-check the live accepted addon and actor for each command, including idempotent replays. */
final class AssessmentWorkflowSources
{
    public function __construct(private readonly AcceptedAddonCatalog $catalog, private readonly CurrentAccountProvider $accounts,
        private readonly Authorization $permissions, private readonly FeatureFlags $features) {}

    public function load(string $source, int $actor, array $context, string $operation): array
    {
        $account = $this->accounts->current();
        if ($actor<1 || !$account->isLoggedIn()) { throw new AssessmentWorkflowAccessException('account_login_required'); }
        if ($account->identity()?->userId()!==$actor) { throw new AssessmentWorkflowAccessException('account_identity_mismatch'); }
        if ($account->profile()===null) { throw new AssessmentWorkflowAccessException('account_profile_required'); }
        if ($account->profile()->userId()!==$actor) { throw new AssessmentWorkflowAccessException('account_identity_mismatch'); }
        if (!$account->isActive()) { throw new AssessmentWorkflowAccessException('account_inactive'); }
        if ($account->mustChangePassword()) { throw new AssessmentWorkflowAccessException('account_password_change_required'); }
        if (!$this->catalog->isFrozen()) { throw new AssessmentWorkflowAccessException('catalog_not_ready'); }
        if (!$this->features->isEnabled('assessment_workflow')) { throw new AssessmentWorkflowAccessException('workflow_disabled'); }
        if (!$this->features->isEnabled(AddonCapabilityKeys::FEATURE_KEY)) { throw new AssessmentWorkflowAccessException('addon_bridge_disabled'); }
        $entry = $this->catalog->find($source);
        $manifest = $entry?->isAccepted() ? $entry->manifest() : null;
        $loader = $manifest?->assessmentWorkflowSource();
        if (!$loader || ($context['source']??null)!==$source) { throw new AssessmentWorkflowAccessException('source_unavailable'); }
        $teacher = !in_array($operation,['read','publication.read.batch'],true);
        $pages = $teacher ? $manifest->consolePages() : array_merge($manifest->consolePages(),$manifest->publicPages());
        $accessible = false;
        foreach ($pages as $page) {
            if ($this->permissions->can($actor,AddonCapabilityKeys::capabilityKey($page->capability()))) { $accessible=true; break; }
        }
        if (!$accessible || ($teacher && !$this->permissions->can($actor,'oj_access_console'))) { throw new AssessmentWorkflowAccessException('permission_denied'); }
        // The addon additionally checks assignment ownership, class/group roster and exact submission.
        $data = $loader($actor,$context,$operation);
        if (!is_array($data) || !is_bool($data['teacher']??null)) { throw new DomainException('평가 자료 제공자가 유효한 권한 정보를 반환하지 않았습니다.'); }
        if ($teacher && !$data['teacher']) { throw new DomainException('교사만 평가 자료를 수정할 수 있습니다.'); }
        return $data;
    }
}
