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

/** D-014: a site operator deletes a custom role nobody holds. */
final class DeleteCustomRoleActionHandler implements ActionHandler
{
    public const ACTION = 'oj_delete_custom_role';

    public function __construct(
        private readonly CustomRoleService $roles,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        $role = $request->bodyString('role');
        try {
            $actorUserId = $this->guard->actor(self::ACTION, $request, CustomRoleService::OPERATOR_CAPABILITY)->userId();
            $this->roles->delete($actorUserId, $role);

            return $this->responses->redirect('/oj-console/roles', new UiMessage(
                'auth.custom_role_deleted',
                MessageTone::Success,
                '역할을 지웠습니다',
                '역할과 그 권한 묶음을 지웠습니다.'
            ), $actorUserId);
        } catch (DomainException $error) {
            return $this->failure($error->getMessage(), $actorUserId, $role);
        } catch (Throwable) {
            return $this->failure('역할을 지우지 못했습니다.', $actorUserId, $role);
        }
    }

    private function failure(string $message, int $actorUserId, string $role): HttpResponse
    {
        return $this->responses->redirect(
            '/oj-console/roles/edit' . ($role !== '' ? '?role=' . rawurlencode($role) : ''),
            new UiMessage('auth.custom_role_delete_failed', MessageTone::Danger, '역할 삭제 실패', $message),
            $actorUserId
        );
    }
}
