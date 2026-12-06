<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\BuiltInRoleAddonCleanup;
use CodingPanda\OjPlatform\Modules\Auth\Application\CustomRoleService;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use Throwable;

/**
 * D-014: the site operator's 정리 button. Removes addon capabilities from
 * every built-in job role, also from roles people still hold — the notice
 * above the button lists them so the operator can give them a proper role first.
 */
final class CleanupBuiltInRoleAddonsActionHandler implements ActionHandler
{
    public const ACTION = 'oj_cleanup_builtin_role_addons';

    public function __construct(
        private readonly BuiltInRoleAddonCleanup $cleanup,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        try {
            $actorUserId = $this->guard->actor(self::ACTION, $request, CustomRoleService::OPERATOR_CAPABILITY)->userId();
            $result = $this->cleanup->strip($actorUserId, false);

            return $this->responses->redirect('/oj-console/roles?tab=builtin', new UiMessage(
                'auth.builtin_role_addons_cleaned',
                MessageTone::Success,
                '기본 역할 정리 완료',
                '기본 업무 역할 ' . count($result['stripped']) . '개에서 애드온 권한을 뺐습니다.'
            ), $actorUserId);
        } catch (Throwable) {
            return $this->responses->redirect('/oj-console/roles?tab=builtin', new UiMessage(
                'auth.builtin_role_addons_cleanup_failed',
                MessageTone::Danger,
                '기본 역할 정리 실패',
                '사이트 운영자만 정리할 수 있습니다. 잠시 뒤 다시 시도해 주세요.'
            ), $actorUserId);
        }
    }
}
