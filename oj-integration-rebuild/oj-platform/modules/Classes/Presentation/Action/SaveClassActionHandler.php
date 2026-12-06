<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassWorkspace;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassRequestFactory;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

final class SaveClassActionHandler implements ActionHandler
{
    private const ACTION = 'oj_class_save';

    public function __construct(
        private readonly ClassService $classes,
        private readonly ClassRequestFactory $requests,
        private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses,
        private readonly ErrorReporter $errors,
        private readonly ?ClassWorkspace $workspace = null
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $actorId = 0;
        try {
            $actor = $this->guard->authenticatedActor(self::ACTION, $request);
            $actorId = $actor->userId();
            if ($request->bodyBool('workspace_edit')) {
                if ($this->workspace === null) {
                    throw new DomainException('수업 자료 구성을 사용할 수 없습니다.');
                }
                $classId = $request->bodyInt('class_id');
                $this->workspace->save($classId, $actorId, $request->bodyInt('workspace_revision', -1), $request->body());
                $provider = $request->bodyString('provider');
                $back = '/oj-console/classes/' . $classId . '/edit?workspace=1'
                    . ($provider !== '' && strlen($provider) <= 160 ? '&provider=' . rawurlencode($provider) : '');
                return $this->responses->redirect($back,
                    new UiMessage('classes.workspace_saved', MessageTone::Success, '자료 구성 저장 완료', '단원과 자료 순서를 저장했습니다.'), $actorId);
            }
            if ($request->bodyBool('class_editor_form') && !$request->bodyBool('class_form_complete')) {
                throw new DomainException('수업 입력 일부가 누락되어 저장하지 않았습니다.');
            }
            $command = $this->requests->saveCommand($request);
            if (array_key_exists('class_blocks',$request->body())) {
                if (!$this->workspace) { throw new DomainException('수업 블록을 저장할 수 없습니다.'); }
                $command = $this->workspace->prepareBlocks($command,$actorId,$request->bodyInt('workspace_revision',-1),
                    $request->bodyString('class_blocks'));
            }
            $classId = $this->classes->save($actorId,$command);

            return $this->responses->redirect(
                '/oj-console/classes/' . $classId . '/edit',
                new UiMessage(
                    'classes.saved',
                    MessageTone::Success,
                    '수업 저장 완료',
                    '수업 정보와 담당자, 그룹, 문제 연결을 함께 저장했습니다.'
                ),
                $actorId
            );
        } catch (DomainException $error) {
            return $this->failed($request, $error->getMessage(), $actorId);
        } catch (Throwable $error) {
            $this->errors->report($error);

            return $this->failed(
                $request,
                '수업을 저장하지 못했습니다.',
                $actorId
            );
        }
    }

    private function failed(
        HttpRequest $request,
        string $message,
        int $actorId
    ): HttpResponse {
        $classId = $request->bodyInt('class_id');

        return $this->responses->redirect(
            $classId > 0
                ? '/oj-console/classes/' . $classId . '/edit' . ($request->bodyBool('workspace_edit') ? '?workspace=1' : '')
                : '/oj-console/classes/new',
            new UiMessage(
                'classes.save_failed',
                MessageTone::Danger,
                '수업 저장 실패',
                $message
            ),
            $actorId
        );
    }
}
