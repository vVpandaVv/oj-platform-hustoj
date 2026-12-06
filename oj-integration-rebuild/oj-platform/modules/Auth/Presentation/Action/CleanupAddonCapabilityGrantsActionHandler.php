<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use Throwable;

/**
 * D-012: revokes every addon capability held outside the addon permission
 * screen (unlisted roles, single users, addons no longer installed). The
 * list is computed again here; nothing from the form decides what is removed.
 *
 * D-014: site operators only. Grants of an installed but turned-off addon
 * are not outside the screen: turning the addon on again restores them.
 */
final class CleanupAddonCapabilityGrantsActionHandler implements ActionHandler
{
    private const ACTION = 'oj_cleanup_addon_capability_grants';

    public function __construct(
        private readonly CustomRoleService $roles,
        private readonly AddonCapabilityAssignmentGateway $assignments,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        try {
            $actorUserId = $this->guard->actor(self::ACTION, $request, CustomRoleService::OPERATOR_CAPABILITY)->userId();
            $outside = $this->assignments->grantsOutsideScreen(
                $this->roles->managedRoleKeys(),
                $this->roles->registeredAddonCapabilities()
            );
            foreach ($outside as $grant) {
                $this->assignments->removeGrant($grant['kind'], $grant['target'], $grant['capability']);
            }

            return $this->responses->redirect('/oj-console/roles', new UiMessage(
                'auth.addon_capabilities_cleaned',
                MessageTone::Success,
                '화면 밖 애드온 권한 정리 완료',
                count($outside) . '건을 회수했습니다.'
            ), $actorUserId);
        } catch (Throwable) {
            return $this->responses->redirect('/oj-console/roles', new UiMessage(
                'auth.addon_capabilities_cleanup_failed',
                MessageTone::Danger,
                '애드온 권한 정리 실패',
                '화면 밖 애드온 권한을 회수하지 못했습니다.'
            ), $actorUserId);
        }
    }
}
