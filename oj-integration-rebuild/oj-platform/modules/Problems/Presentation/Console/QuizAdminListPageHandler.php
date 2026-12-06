<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizService;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\QuizHtml;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;

final class QuizAdminListPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly QuizService $quizzes,
        private readonly QuizHtml $html,
        private readonly ActionUrlProvider $urls,
        private readonly ActionSecurity $security
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        unset($route);
        $userId = $this->accounts->current()->identity()?->userId() ?? 0;
        $page = max(1, min(100000, (int) $request->queryString('page', '1')));
        $result = $this->quizzes->overviewPage($userId, $page, true);
        $items = $result['items'];
        $rows = '';
        $dialogs = '';
        foreach ($items as $item) {
            $problem = $item['problem'];
            $overview = $item['quiz'];
            $draft = $overview->draft();
            $published = $overview->published();
            $problemId = $problem->id()->value();
            $state = $published === null
                ? '<span class="ojp-status-badge ojp-status-badge--warning">초안</span>'
                : '<span class="ojp-status-badge ojp-status-badge--success">게시 v'
                    . $published->revisionNumber() . '</span>';
            $downloadId = 'quiz-download-' . $problemId;
            $options = '';
            if ($draft !== null) {
                $options .= '<section class="ojp-quiz-file-choice"><h3>현재 초안</h3><p>지금 편집 중인 퀴즈입니다.</p>'
                    . \CodingPanda\OjPlatform\Shared\AssessmentShareButtons::download('oj-quiz', $problemId) . '</section>';
            }
            if ($published !== null) {
                $options .= '<section class="ojp-quiz-file-choice"><h3>게시 v' . $published->revisionNumber()
                    . '</h3><p>학생 응시에 사용한 고정된 게시 판입니다.</p>'
                    . \CodingPanda\OjPlatform\Shared\AssessmentShareButtons::download('oj-quiz', 'published:'.$problemId.':'.$published->id()) . '</section>';
            }
            $dialogs .= $this->dialog($downloadId, '퀴즈 다운로드', '<p>다른 설치로 옮기거나 복원할 OJ 평가파일(.ojeval.zip)의 판을 선택하세요. 문항·선택지·정답·배점·해설과 기반 문제 정보가 포함되며 학생 제출·응시 기록은 포함하지 않습니다.</p>' . $options);
            $rows .= '<tr><td><label class="ojp-quiz-manager__select"><input type="checkbox" data-ojp-select-item name="selected_quizzes[' . $problemId
                . ']" value="' . QuizXmlState::capture($draft, $published)->fingerprint() . '" aria-label="' . $problemId
                . '번 퀴즈 선택"></label></td><td>' . $problemId . '</td><td><strong><a class="ojp-table-title" href="/oj-console/quizzes/'.$problemId.'/statistics?assessment=overview">'
                . $this->html->escape(
                    $draft?->definition()->title()
                        ?? $published?->definition()->title()
                        ?? $problem->title()
                )
                . '</a></strong><span class="ojp-table-subvalue">'
                . $this->html->escape($problem->title()) . '</span><span class="ojp-quiz-manager__mobile-meta">문제 '.$problemId.' · '
                . ($draft?->definition()->questionCount() ?? $published?->definition()->questionCount() ?? 0).'문항</span>'
                . '<span class="ojp-quiz-manager__mobile-meta">'.$state.'</span></td><td>'
                . $state . '</td><td>'
                . ($draft?->definition()->questionCount()
                    ?? $published?->definition()->questionCount()
                    ?? 0)
                . '</td><td><a class="ojp-action-link" href="/oj-console/quizzes/'.$problemId.'/statistics?assessment=receipts">'
                . (isset($item['receipts']) ? number_format($item['receipts']['attempts']).'회' : '접수 보기').'</a>'
                . '</td><td><div class="ojp-command-group">'
                . '<button type="button" class="ojp-button ojp-button--small" data-ojp-dialog-open="'.$downloadId.'" aria-haspopup="dialog">다운로드</button>'
                . '<a class="ojp-button ojp-button--small" href="/oj-console/quizzes/'
                . $problemId . '/edit">편집</a>'
                . ($published === null
                    ? ''
                    : '<a class="ojp-button ojp-button--small"'
                        . ' href="/oj-console/quizzes/' . $problemId
                        . '/statistics">통계</a>')
                . '</div></td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7">관리할 퀴즈가 없습니다.</td></tr>';
        }
        $content = '<section class="ojp-quiz-manager"><header class="ojp-page-header ojp-quiz-manager__header"><div><p class="ojp-eyebrow">'
            . '문제</p><h1>퀴즈 관리</h1><p>퀴즈마다 한 행에서 관리합니다. 초안을 고쳐 새 판으로 게시해도 기존 게시 판과 학생 응시는 보존됩니다.</p>'
            . '</div><div class="ojp-quiz-manager__actions"><button type="button" class="ojp-button" data-ojp-dialog-open="quiz-file-tools" aria-haspopup="dialog">파일 가져오기·내보내기</button>'
            . '<form method="post" action="' . $this->html->escape($this->urls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_quiz_publish') . '<input type="hidden" name="intent" value="preview_all">'
            . '<button type="submit" class="ojp-button">전체 초안 게시 검토</button></form>'
            . '<a class="ojp-button ojp-button--primary" href="/oj-console/quizzes/new">퀴즈 추가</a>'
            . \CodingPanda\OjPlatform\Ui\View\AssessmentShell::button($userId).'</div></header>'
            . '<div data-ojp-bulk-select>'
            . '<div class="ojp-bulk-bar ojp-quiz-bulk-bar" data-ojp-bulk-bar hidden><span><strong data-ojp-selected-count>0</strong>개 선택</span>'
            . '<form method="post" action="' . $this->html->escape($this->urls->actionUrl()) . '" data-ojp-bulk-copy>'
            . $this->security->hiddenFields('oj_quiz_publish') . '<input type="hidden" name="intent" value="preview">'
            . '<button type="submit" class="ojp-button ojp-button--primary">선택 게시 검토</button></form>'
            . '<form class="ojp-command-group" method="post" action="' . $this->html->escape($this->urls->actionUrl()) . '" data-ojp-bulk-copy>'
            . $this->security->hiddenFields('oj_quiz_delete') . '<input type="hidden" name="intent" value="preview">'
            . '<label class="ojp-field"><span class="ojp-label">삭제 범위</span><select class="ojp-select" name="mode">'
            . '<option value="draft">초안만 삭제</option><option value="unused">응시 기록 없는 퀴즈 전체 삭제</option></select></label>'
            . '<button type="submit" class="ojp-button ojp-button--danger">선택 삭제 검토</button></form></div>'
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr>'
            . '<th><label class="ojp-quiz-manager__select"><input type="checkbox" data-ojp-select-all aria-label="현재 페이지 전체 선택"></label></th>'
            . '<th>문제</th><th>퀴즈</th><th>상태</th><th>문항</th>'
            . '<th>제출 현황</th><th>작업</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div></div>'
            . $this->html->pageLinks('/oj-console/quizzes', $page, $result['has_next'])
            . $this->dialog('quiz-file-tools', '퀴즈 파일 가져오기·내보내기', '<section class="ojp-quiz-file-choice"><h3>OJ 평가파일 (.ojeval.zip)</h3>'
                . '<p>다른 설치로 옮기거나 복원할 때 사용합니다. 퀴즈 문항·선택지·정답·배점·해설과 기반 문제 정보가 포함됩니다. 학생 제출·응시 기록은 포함하지 않습니다.</p>'
                . \CodingPanda\OjPlatform\Shared\AssessmentShareButtons::upload('oj-quiz')
                . '<p class="ojp-form-note">내보내기는 각 퀴즈 행의 다운로드에서 초안 또는 게시 판을 선택하세요.</p></section>'
                . '<section class="ojp-quiz-file-choice"><h3>퀴즈 XML</h3><p>기존 퀴즈 XML 자료와 호환하는 가져오기·내보내기를 계속 사용할 수 있습니다.</p>'
                . '<a class="ojp-button" href="/oj-console/quizzes/xml">XML 도구 열기</a></section>')
            . $dialogs . '</section>';

        return $this->pages->respond(
            '퀴즈 관리',
            $content,
            'problems.quiz',
            $request
        );
    }

    private function dialog(string $id, string $title, string $body): string
    {
        return '<dialog id="'.$id.'" class="ojp-dialog ojp-quiz-file-dialog" aria-labelledby="'.$id.'-title">'
            . '<header class="ojp-dialog__header"><h2 id="'.$id.'-title">'.$this->html->escape($title).'</h2>'
            . '<button type="button" class="ojp-button" data-ojp-dialog-close aria-label="닫기">닫기</button></header>'
            . '<div class="ojp-dialog__body">'.$body.'</div></dialog>';
    }
}
