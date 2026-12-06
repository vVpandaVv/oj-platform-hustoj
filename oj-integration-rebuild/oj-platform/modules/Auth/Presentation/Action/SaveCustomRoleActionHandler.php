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

/** D-014: a site operator creates or changes a custom role. */
final class SaveCustomRoleActionHandler implements ActionHandler
{
    public const ACTION = 'oj_save_custom_role';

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
        $template = $request->bodyString('template');
        try {
            $actorUserId = $this->guard->actor(self::ACTION, $request, CustomRoleService::OPERATOR_CAPABILITY)->userId();
            $body = $request->body();
            $capabilities = is_array($body['capabilities'] ?? null) ? array_values(array_map('strval', $body['capabilities'])) : [];
            $participate = is_array($body['participate'] ?? null) ? $body['participate'] : [];
            $teacher = is_array($body['teacher'] ?? null) ? $body['teacher'] : [];
            $created = $role === '';
            $key = $this->roles->save(
                $actorUserId,
                $role,
                $request->bodyString('label'),
                $request->bodyString('description'),
                $capabilities,
                $participate,
                $teacher,
                $template
            );

            return $this->responses->redirect(
                '/oj-console/roles/edit?role=' . rawurlencode($key),
                new UiMessage(
                    'auth.custom_role_saved',
                    MessageTone::Success,
                    $created ? '역할을 만들었습니다' : '역할을 저장했습니다',
                    $created ? '이제 사용자 › 역할에서 사람에게 배정할 수 있습니다.' : '이 역할을 가진 사람의 권한이 바로 바뀌었습니다.'
                ),
                $actorUserId
            );
        } catch (DomainException $error) {
            return $this->failure($error->getMessage(), $actorUserId, $role, $template);
        } catch (Throwable) {
            return $this->failure('역할을 저장하지 못했습니다.', $actorUserId, $role, $template);
        }
    }

    private function failure(string $message, int $actorUserId, string $role, string $template): HttpResponse
    {
        $query = $role !== '' ? '?role=' . rawurlencode($role) : ($template !== '' ? '?template=' . rawurlencode($template) : '');

        return $this->responses->redirect(
            '/oj-console/roles/edit' . $query,
            new UiMessage('auth.custom_role_save_failed', MessageTone::Danger, '역할 저장 실패', $message),
            $actorUserId
        );
    }
}
