<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizDeletionService;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\QuizHtml;
use DomainException;
use Throwable;

final class DeleteQuizzesActionHandler implements ActionHandler
{
    public function __construct(
        private readonly QuizDeletionService $deletion,
        private readonly ActionAccessGuard $guard,
        private readonly ConsoleResponder $pages,
        private readonly ActionUrlProvider $urls,
        private readonly ActionSecurity $security,
        private readonly QuizHtml $html,
        private readonly ErrorReporter $errors
    ) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        try {
            $actor = $this->guard->authenticatedActor('oj_quiz_delete', $request)->userId();
            $apply = $request->bodyString('intent') === 'delete';
            if (! in_array($request->bodyString('intent'), ['preview', 'delete'], true)
                || ($apply && ! $request->bodyBool('confirm_delete'))) {
                throw new DomainException('삭제할 항목과 삭제 확인을 선택해 주세요.');
            }
            $selected = $request->body()['selected_quizzes'] ?? [];
            if (! is_array($selected)) { throw new DomainException('삭제 선택값이 올바르지 않습니다.'); }
            $mode = $request->bodyString('mode', 'draft');
            $results = $this->deletion->process($actor, $selected, $mode, $apply);
            $rows = '';
            $fields = '';
            foreach ($results as $row) {
                $rows .= '<tr><td>' . $row['problem_id'] . '</td><td>' . $this->html->escape($row['title'])
                    . '</td><td>' . ($row['status'] === 'deleted' ? '삭제 완료' : ($row['status'] === 'ready' ? '삭제 예정' : '제외'))
                    . '</td><td>' . $this->html->escape($row['message']) . '</td></tr>';
                if ($row['status'] === 'ready') {
                    $fields .= '<input type="hidden" name="selected_quizzes[' . $row['problem_id'] . ']" value="' . $row['state'] . '">';
                }
            }
            $content = '<header class="ojp-page-header"><h1>' . ($apply ? '퀴즈 삭제 결과' : '퀴즈 삭제 확인') . '</h1>'
                . '<a class="ojp-button" href="/oj-console/quizzes">퀴즈 목록</a></header>'
                . '<p>프로그래밍 문제, 샘플, 테스트데이터는 삭제하지 않습니다. 삭제한 퀴즈는 XML 백업으로 다시 가져올 수 있습니다.</p>'
                . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>문제</th><th>퀴즈</th><th>결과</th><th>내용</th></tr></thead><tbody>'
                . $rows . '</tbody></table></div>';
            if (! $apply && $fields !== '') {
                $content .= '<form method="post" action="' . $this->html->escape($this->urls->actionUrl()) . '">'
                    . $this->security->hiddenFields('oj_quiz_delete') . $fields
                    . '<input type="hidden" name="intent" value="delete"><input type="hidden" name="mode" value="' . $this->html->escape($mode) . '">'
                    . '<label class="ojp-check"><input type="checkbox" name="confirm_delete" value="1" required><span>위 항목의 삭제 범위를 확인했습니다.</span></label>'
                    . '<button class="ojp-button ojp-button--danger" type="submit">확인한 퀴즈 삭제</button></form>';
            }
            return $this->pages->respond($apply ? '퀴즈 삭제 결과' : '퀴즈 삭제 확인', $content, 'problems.quiz', $request);
        } catch (DomainException $error) {
            $message = $error->getMessage();
        } catch (Throwable $error) {
            $this->errors->report($error);
            $message = '퀴즈 삭제 요청을 처리하지 못했습니다.';
        }
        return $this->pages->respond('퀴즈 삭제 실패', '<h1>퀴즈 삭제 실패</h1><p>' . $this->html->escape($message)
            . '</p><a class="ojp-button" href="/oj-console/quizzes">퀴즈 목록</a>', 'problems.quiz', $request, 400);
    }
}
