<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/** D-013 phase 3: 변경 기록 actions — revert one change, or mark my notices read. */
final class ChangeLogActionHandler implements ActionHandler
{
    public const REVERT = 'oj_change_revert';
    public const READ = 'oj_admin_notifications_read';

    public function __construct(
        private readonly string $action,
        private readonly ChangeLogService $changes,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        try {
            $actorUserId = $this->guard->authenticatedActor($this->action, $request)->userId();
            if ($this->action === self::READ) {
                $this->changes->markAllRead($actorUserId);

                return $this->responses->redirect('/oj-console/changes', new UiMessage(
                    'auth.change_notices_read', MessageTone::Success, '알림 확인', '알림을 모두 읽음으로 표시했습니다.'
                ), $actorUserId);
            }
            $this->changes->revert($actorUserId, $request->bodyInt('change_id'));

            return $this->responses->redirect('/oj-console/changes', new UiMessage(
                'auth.change_reverted', MessageTone::Success, '되돌리기 완료', '변경 전 값으로 되돌렸습니다. 되돌린 기록도 남겼습니다.'
            ), $actorUserId);
        } catch (DomainException $error) {
            return $this->failure($error->getMessage(), $actorUserId);
        } catch (Throwable) {
            return $this->failure('요청을 처리하지 못했습니다.', $actorUserId);
        }
    }

    private function failure(string $message, int $actorUserId): HttpResponse
    {
        return $this->responses->redirect('/oj-console/changes', new UiMessage(
            'auth.change_failed', MessageTone::Danger, '처리 실패', $message
        ), $actorUserId);
    }
}
