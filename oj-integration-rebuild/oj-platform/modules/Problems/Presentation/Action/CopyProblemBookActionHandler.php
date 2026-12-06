<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemBookService;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use InvalidArgumentException;
use Throwable;

/** D-013 follow-up: copies a shared problem book into the actor's own book. */
final class CopyProblemBookActionHandler implements ActionHandler
{
    private const ACTION = 'oj_problem_book_copy';

    public function __construct(
        private readonly ProblemBookService $books,
        private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses,
        private readonly ErrorReporter $errors
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $userId = 0;
        $bookId = max(0, $request->bodyInt('book_id'));
        try {
            $actor = $this->guard->authenticatedActor(self::ACTION, $request);
            $userId = $actor->userId();
            $result = $this->books->copy($userId, $bookId);
            $skipped = $result['skipped'];

            return $this->responses->redirect(
                '/oj-console/problem-books?book_id=' . $result['book']->id(),
                new UiMessage(
                    'problem_books.copied',
                    MessageTone::Success,
                    '문제집 복제 완료',
                    '내 문제집으로 복제했습니다. 공개 범위는 학교 내부이며 문제집 페이지에는 아직 게시하지 않았습니다.'
                        . ($skipped > 0 ? ' 볼 수 없는 문제 ' . $skipped . '개는 제외했습니다.' : '')
                ),
                $userId
            );
        } catch (DomainException | InvalidArgumentException $error) {
            return $this->failure($error->getMessage(), $bookId, $userId);
        } catch (Throwable $error) {
            $this->errors->report($error);

            return $this->failure('문제집을 복제하지 못했습니다.', $bookId, $userId);
        }
    }

    private function failure(string $message, int $bookId, int $userId): HttpResponse
    {
        return $this->responses->redirect(
            '/oj-console/problem-books' . ($bookId > 0 ? '?book_id=' . $bookId : ''),
            new UiMessage(
                'problem_books.copy_failed',
                MessageTone::Danger,
                '문제집 복제 실패',
                $message
            ),
            $userId
        );
    }
}
