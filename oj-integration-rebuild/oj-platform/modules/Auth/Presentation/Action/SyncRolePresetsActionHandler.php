<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\BuiltInRoleAddonCleanup;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionSetup;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/**
 * Brings the built-in job roles back to their definitions. D-014: addon
 * capabilities left on a built-in role are removed only when nobody holds
 * that role; otherwise the roles page's 정리 notice handles it. Custom
 * roles and subscriber are never touched.
 */
final class SyncRolePresetsActionHandler implements ActionHandler
{
    private const ACTION = 'oj_console_sync_role_presets';

    public function __construct(
        private readonly PermissionSetup $installer,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses,
        private readonly ?BuiltInRoleAddonCleanup $addonCleanup = null
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        try {
            $actor = $this->guard->actor(
                self::ACTION,
                $request,
                'oj_manage_roles'
            );
            $actorUserId = $actor->userId();
            $report = $this->installer->synchronizeRoles();
            $kept = $this->addonCleanup?->strip($actorUserId, true)['kept'] ?? [];

            return $this->responses->redirect(
                '/oj-console/roles?tab=builtin',
                new UiMessage(
                    'auth.roles_synchronized',
                    MessageTone::Success,
                    '역할 동기화 완료',
                    sprintf(
                        '새 역할 %d개를 만들고 기존 역할 %d개를 현재 권한 계약에 맞췄습니다.',
                        count($report->createdRoles()),
                        count($report->updatedRoles())
                    ) . ($kept === [] ? '' : sprintf(
                        ' 담당자가 있는 기본 역할 %d개의 애드온 권한은 그대로 두었습니다. 위 안내를 확인하세요.',
                        count($kept)
                    ))
                ),
                $actorUserId
            );
        } catch (DomainException $error) {
            return $this->failure($error->getMessage(), $actorUserId);
        } catch (Throwable) {
            return $this->failure(
                'WordPress 역할을 현재 권한 계약에 맞추지 못했습니다.',
                $actorUserId
            );
        }
    }

    private function failure(string $message, int $actorUserId): HttpResponse
    {
        return $this->responses->redirect(
            '/oj-console/roles?tab=builtin',
            new UiMessage(
                'auth.roles_sync_failed',
                MessageTone::Danger,
                '역할 동기화 실패',
                $message
            ),
            $actorUserId
        );
    }
}
