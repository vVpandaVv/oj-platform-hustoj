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
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizPublicationService;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizBulkPublicationService;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\QuizHtml;
use DomainException;
use Throwable;

final class PublishQuizzesActionHandler implements ActionHandler
{
    public function __construct(
        private readonly QuizPublicationService $publication,
        private readonly ActionAccessGuard $guard,
        private readonly ConsoleResponder $pages,
        private readonly ActionUrlProvider $urls,
        private readonly ActionSecurity $security,
        private readonly QuizHtml $html,
        private readonly ErrorReporter $errors,
        private readonly ?QuizBulkPublicationService $bulk = null
    ) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        try {
            $actor = $this->guard->authenticatedActor('oj_quiz_publish', $request)->userId();
            $intent = $request->bodyString('intent');
            if (in_array($intent, ['preview_all', 'page_all', 'enqueue_all'], true)) {
                if ($this->bulk === null) { throw new DomainException('전체 초안 게시 기능을 사용할 수 없습니다.'); }
                if ($intent === 'enqueue_all') {
                    if (! $request->bodyBool('confirm_publish')) { throw new DomainException('전체 초안 게시 확인을 선택해 주세요.'); }
                    $job = $this->bulk->enqueue($actor, $request->bodyString('publication_reference'));
                    return HttpResponse::redirect('/oj-console/jobs/' . $job->jobId());
                }
                $preview = $intent === 'preview_all' ? $this->bulk->createPreview($actor)
                    : $this->bulk->preview($actor, $request->bodyString('publication_reference'), max(1, $request->bodyInt('preview_page')));
                return $this->allPreview($preview, $request);
            }
            $apply = $request->bodyString('intent') === 'publish';
            if (! in_array($request->bodyString('intent'), ['preview', 'publish'], true)
                || ($apply && ! $request->bodyBool('confirm_publish'))) {
                throw new DomainException('게시할 항목과 게시 확인을 선택해 주세요.');
            }
            $selected = $request->body()['selected_quizzes'] ?? [];
            if (! is_array($selected)) { throw new DomainException('게시 선택값이 올바르지 않습니다.'); }
            $results = $this->publication->process($actor, $selected, $apply);
            $rows = '';
            $fields = '';
            $counts = ['ready' => 0, 'published' => 0, 'unchanged' => 0, 'blocked' => 0];
            foreach ($results as $row) {
                $counts[$row['status']]++;
                $status = ['ready' => '게시 예정', 'published' => '게시 완료', 'unchanged' => '변경 없음', 'blocked' => '제외'][$row['status']];
                $rows .= '<tr><td>' . $row['problem_id'] . '</td><td>' . $this->html->escape($row['title'])
                    . '</td><td>' . $row['questions'] . '</td><td>' . $status . '</td><td>' . $this->html->escape($row['message'])
                    . '</td><td><a class="ojp-button ojp-button--small" href="/oj-console/quizzes/' . $row['problem_id'] . '/edit">편집</a></td></tr>';
                if ($row['status'] === 'ready') {
                    $fields .= '<input type="hidden" name="selected_quizzes[' . $row['problem_id'] . ']" value="' . $row['state'] . '">';
                }
            }
            $title = $apply ? '퀴즈 게시 결과' : '퀴즈 게시 확인';
            $content = '<header class="ojp-page-header"><h1>' . $title . '</h1><a class="ojp-button" href="/oj-console/quizzes">퀴즈 목록</a></header>'
                . '<p>' . ($apply ? '게시 완료 ' . $counts['published'] . '개' : '게시 예정 ' . $counts['ready'] . '개')
                . ' · 변경 없음 ' . $counts['unchanged'] . '개 · 제외 ' . $counts['blocked'] . '개</p>'
                . '<p>저장된 초안만 게시하며 기존 응시 기록과 프로그래밍 문제·샘플·테스트데이터는 변경하지 않습니다.</p>'
                . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>문제</th><th>퀴즈</th><th>문항</th><th>결과</th><th>내용</th><th>작업</th></tr></thead><tbody>'
                . $rows . '</tbody></table></div>';
            if (! $apply && $fields !== '') {
                $content .= '<form method="post" action="' . $this->html->escape($this->urls->actionUrl()) . '">'
                    . $this->security->hiddenFields('oj_quiz_publish') . $fields . '<input type="hidden" name="intent" value="publish">'
                    . '<label class="ojp-check"><input type="checkbox" name="confirm_publish" value="1" required><span>위 초안을 학생에게 제공할 게시 버전으로 만드는 것을 확인했습니다.</span></label>'
                    . '<button class="ojp-button ojp-button--primary" type="submit">확인한 퀴즈 게시</button></form>';
            }
            return $this->pages->respond($title, $content, 'problems.quiz', $request);
        } catch (DomainException $error) {
            $message = $error->getMessage();
        } catch (Throwable $error) {
            $this->errors->report($error);
            $message = '퀴즈 게시 요청을 처리하지 못했습니다.';
        }
        return $this->pages->respond('퀴즈 게시 실패', '<h1>퀴즈 게시 실패</h1><p>' . $this->html->escape($message)
            . '</p><a class="ojp-button" href="/oj-console/quizzes">퀴즈 목록</a>', 'problems.quiz', $request, 400);
    }

    private function allPreview(array $preview, HttpRequest $request): HttpResponse
    {
        $rows = '';
        foreach ($preview['rows'] as $row) {
            $status = ['ready' => '게시 예정', 'unchanged' => '변경 없음', 'blocked' => '제외'][$row['status']];
            $rows .= '<tr><td>' . $row['problem_id'] . '</td><td>' . $this->html->escape($row['title'])
                . '</td><td>' . $row['questions'] . '</td><td>' . $status . '</td><td>' . $this->html->escape($row['message']) . '</td></tr>';
        }
        $fields = $this->security->hiddenFields('oj_quiz_publish')
            . '<input type="hidden" name="publication_reference" value="' . $this->html->escape($preview['reference']) . '">';
        $content = '<header class="ojp-page-header"><h1>전체 초안 게시 확인</h1><a class="ojp-button" href="/oj-console/quizzes">퀴즈 목록</a></header>'
            . '<p>관리 가능한 전체 초안 ' . $preview['total'] . '개 · 게시 예정 ' . $preview['ready'] . '개 · 변경 없음 '
            . $preview['unchanged'] . '개 · 제외 ' . $preview['blocked'] . '개</p>'
            . '<p>확인 시점의 게시 예정 항목 전체를 작업에 등록합니다. 기존 응시와 문제·샘플·테스트데이터는 유지합니다.</p>';
        if ($preview['ready'] > 0) {
            $content .= '<form method="post" action="' . $this->html->escape($this->urls->actionUrl()) . '">' . $fields
                . '<input type="hidden" name="intent" value="enqueue_all">'
                . '<label class="ojp-check"><input type="checkbox" name="confirm_publish" value="1" required><span>게시 예정 '
                . $preview['ready'] . '개 전체를 게시하는 것을 확인했습니다.</span></label>'
                . '<button class="ojp-button ojp-button--primary" type="submit">전체 초안 게시 시작</button></form>';
        }
        $content .= '<p>확인 목록 ' . $preview['page'] . ' / ' . $preview['pages'] . '페이지</p>'
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>문제</th><th>퀴즈</th><th>문항</th><th>결과</th><th>내용</th></tr></thead><tbody>'
            . ($rows === '' ? '<tr><td colspan="5">게시할 초안이 없습니다.</td></tr>' : $rows) . '</tbody></table></div>';
        if ($preview['pages'] > 1) {
            $content .= '<div class="ojp-command-group">';
            foreach (['이전' => $preview['page'] - 1, '다음' => $preview['page'] + 1] as $label => $page) {
                if ($page < 1 || $page > $preview['pages']) { continue; }
                $content .= '<form method="post" action="' . $this->html->escape($this->urls->actionUrl()) . '">' . $fields
                    . '<input type="hidden" name="intent" value="page_all"><input type="hidden" name="preview_page" value="' . $page . '">'
                    . '<button class="ojp-button" type="submit">' . $label . '</button></form>';
            }
            $content .= '</div>';
        }
        return $this->pages->respond('전체 초안 게시 확인', $content, 'problems.quiz', $request);
    }
}
