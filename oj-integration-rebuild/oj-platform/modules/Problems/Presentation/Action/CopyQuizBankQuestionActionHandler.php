<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizBankService;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** D-013 follow-up: copies a shared quiz bank question into the actor's own question. */
final class CopyQuizBankQuestionActionHandler implements ActionHandler
{
    private const ACTION = 'oj_quiz_bank_copy';

    public function __construct(
        private readonly QuizBankService $bank,
        private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses,
        private readonly ErrorReporter $errors
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $userId = 0;
        $bankId = max(0, $request->bodyInt('bank_id'));
        try {
            $actor = $this->guard->authenticatedActor(self::ACTION, $request);
            $userId = $actor->userId();
            $copy = $this->bank->copy($userId, $bankId);

            return $this->responses->redirect(
                '/oj-console/quiz-bank/' . $copy->id() . '/edit',
                new UiMessage(
                    'quiz_bank.copied',
                    MessageTone::Success,
                    '문항 복제 완료',
                    '내 문항으로 복제했습니다. 공개 범위는 학교 내부이며 바로 고칠 수 있습니다.'
                ),
                $userId
            );
        } catch (DomainException | InvalidArgumentException $error) {
            return $this->failure($error->getMessage(), $bankId, $userId);
        } catch (Throwable $error) {
            $this->errors->report($error);

            return $this->failure('문항을 복제하지 못했습니다.', $bankId, $userId);
        }
    }

    private function failure(string $message, int $bankId, int $userId): HttpResponse
    {
        return $this->responses->redirect(
            $bankId > 0 ? '/oj-console/quiz-bank/' . $bankId . '/edit' : '/oj-console/quiz-bank',
            new UiMessage(
                'quiz_bank.copy_failed',
                MessageTone::Danger,
                '문항 복제 실패',
                $message
            ),
            $userId
        );
    }
}
