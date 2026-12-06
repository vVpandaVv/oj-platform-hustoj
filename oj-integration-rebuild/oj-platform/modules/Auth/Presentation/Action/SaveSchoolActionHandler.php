<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Presentation\Action;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolService;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionGuard;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ActionResponder;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

/** D-013: creates a school (school_id 0), first saves the default school (-1) or renames one. */
final class SaveSchoolActionHandler implements ActionHandler
{
    private const ACTION = 'oj_school_save';

    public function __construct(
        private readonly SchoolService $schools,
        private readonly ActionGuard $guard,
        private readonly ActionResponder $responses
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorUserId = 0;
        $schoolId = $request->bodyInt('school_id');
        try {
            $actorUserId = $this->guard->actor(self::ACTION, $request, SchoolService::CAPABILITY)->userId();
            $saved = $this->schools->save($actorUserId, $schoolId, $request->bodyString('name'), $request->bodyString('status', 'active'));

            return $this->responses->redirect('/oj-console/schools/' . $saved, new UiMessage(
                'auth.school_saved',
                MessageTone::Success,
                '학교 저장 완료',
                $schoolId === 0 ? '학교를 추가했습니다. 학교 관리자와 교사를 배정하세요.' : '학교 정보를 저장했습니다.'
            ), $actorUserId);
        } catch (DomainException $error) {
            return $this->failure($error->getMessage(), $actorUserId, $schoolId);
        } catch (Throwable) {
            return $this->failure('학교를 저장하지 못했습니다.', $actorUserId, $schoolId);
        }
    }

    private function failure(string $message, int $actorUserId, int $schoolId): HttpResponse
    {
        return $this->responses->redirect(
            $schoolId > 0 ? '/oj-console/schools/' . $schoolId : ($schoolId === -1 ? '/oj-console/schools/0' : '/oj-console/schools'),
            new UiMessage('auth.school_save_failed', MessageTone::Danger, '학교 저장 실패', $message),
            $actorUserId
        );
    }
}
