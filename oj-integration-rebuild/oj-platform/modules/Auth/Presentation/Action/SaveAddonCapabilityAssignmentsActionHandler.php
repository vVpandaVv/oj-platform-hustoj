<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/**
 * D-012: saves one role's addon permissions. For each addon the role gets
 * exactly the capabilities of the chosen levels (참여, and 운영 or 관리 which
 * includes 운영); every other capability of that addon is revoked.
 *
 * D-014: only site operators save addon levels, and only for administrator,
 * subscriber and custom roles — the built-in job roles are locked.
 */
final class SaveAddonCapabilityAssignmentsActionHandler implements ActionHandler
{
    private const ACTION = 'oj_save_addon_capability_assignments';

    public function __construct(
        private readonly CustomRoleService $roles,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        $role = '';
        try {
            $actor = $this->guard->actor(self::ACTION, $request, CustomRoleService::OPERATOR_CAPABILITY);
            $actorUserId = $actor->userId();
            $role = $request->bodyString('role');

            $body = $request->body();
            $participate = is_array($body['participate'] ?? null) ? $body['participate'] : [];
            $teacher = is_array($body['teacher'] ?? null) ? $body['teacher'] : [];
            $label = $this->roles->saveAddonLevels($actorUserId, $role, $participate, $teacher);

            return $this->responses->redirect(
                '/oj-console/roles?role=' . rawurlencode($role) . '#addon-capabilities',
                new UiMessage(
                    'auth.addon_capabilities_saved',
                    MessageTone::Success,
                    '애드온 권한 저장 완료',
                    $label . ' 역할의 애드온 권한을 저장했습니다.'
                ),
                $actorUserId
            );
        } catch (DomainException $error) {
            return $this->failure($error->getMessage(), $actorUserId, $role);
        } catch (Throwable) {
            return $this->failure('애드온 권한 배정을 저장하지 못했습니다.', $actorUserId, $role);
        }
    }

    private function failure(string $message, int $actorUserId, string $role): HttpResponse
    {
        return $this->responses->redirect(
            '/oj-console/roles' . ($role !== '' ? '?role=' . rawurlencode($role) : ''),
            new UiMessage(
                'auth.addon_capabilities_failed',
                MessageTone::Danger,
                '애드온 권한 저장 실패',
                $message
            ),
            $actorUserId
        );
    }
}
