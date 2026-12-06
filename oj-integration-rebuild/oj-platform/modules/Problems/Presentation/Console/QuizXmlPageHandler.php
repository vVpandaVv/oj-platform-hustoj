<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizXmlService;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml;
use DomainException;

final class QuizXmlPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly QuizXmlService $xml,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly ProblemHtml $html,
        private readonly string $samplePath
    ) {}

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        try { $this->xml->assertAccess($actor); }
        catch (DomainException $error) {
            return $this->pages->respond('퀴즈 XML', '<h1>접근할 수 없습니다.</h1><p>' . $this->html->escape($error->getMessage()) . '</p>', 'problems.quiz_xml', $request, 403);
        }
        if ($request->queryString('sample') === '1') {
            $sample = file_get_contents($this->samplePath);
            if (! is_string($sample)) { throw new \RuntimeException('퀴즈 XML 샘플 파일을 읽지 못했습니다.'); }
            return new HttpResponse(200, ['Content-Type' => 'application/xml; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="oj-quiz-example.xml"', 'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff'], $sample);
        }
        $preview = null;
        $results = [];
        $notice = '';
        try {
            if ($request->queryString('draft') !== '') { $preview = $this->xml->preview($actor, $request->queryString('draft')); }
            if ($request->queryString('result') !== '') { $results = $this->xml->result($actor, $request->queryString('result')); }
        } catch (DomainException $error) {
            $notice = '<div class="ojp-notice ojp-notice--danger"><p>' . $this->html->escape($error->getMessage()) . '</p></div>';
        }
        $content = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">퀴즈</p><h1>퀴즈 XML</h1></div>'
            . '<div class="ojp-command-group"><a class="ojp-button" href="/oj-console/quizzes/xml?sample=1">샘플 XML</a>'
            . '<a class="ojp-button" href="/oj-console/quizzes">퀴즈 목록</a></div></header>' . $notice;
        if ($results !== []) { $content .= $this->results($results); }
        $content .= '<div class="ojp-xml-tools"><section class="ojp-section ojp-xml-tool"><h2>XML 가져오기</h2>'
            . $this->form('preview', true)
            . '<label class="ojp-field"><span class="ojp-label">퀴즈 XML 파일</span><input class="ojp-input" type="file" name="quiz_xml_file" accept=".xml,text/xml,application/xml" required>'
            . '<span class="ojp-field-help">UTF-8 · 최대 20MB · 퀴즈 50개 · 퀴즈당 문항 50개</span></label>'
            . '<label class="ojp-check"><input type="checkbox" name="allow_overwrite" value="1"><span>기존 퀴즈의 초안 덮어쓰기 허용</span></label>'
            . '<p class="ojp-form-note">기존 문제 번호에 연결해 초안으로 저장합니다. 게시된 버전과 학생 응시 기록은 유지됩니다.</p>'
            . '<button class="ojp-button ojp-button--primary" type="submit">분석 및 미리보기</button></form></section>'
            . '<section class="ojp-section ojp-xml-tool"><h2>XML 내보내기</h2>' . $this->form('export')
            . '<label class="ojp-field"><span class="ojp-label">연결 문제 번호</span><textarea class="ojp-textarea" name="problem_selection" rows="3" placeholder="1000-1005, 1010" required></textarea></label>'
            . '<label class="ojp-field"><span class="ojp-label">내보낼 버전</span><select class="ojp-select" name="source">'
            . '<option value="latest">초안 우선 · 없으면 게시 버전</option><option value="published">현재 게시 버전</option></select></label>'
            . '<button class="ojp-button" type="submit">XML 내려받기</button></form></section></div>';
        if ($preview !== null) { $content .= $this->preview($preview); }
        return $this->pages->respond('퀴즈 XML', $content, 'problems.quiz_xml', $request);
    }

    private function form(string $operation, bool $upload = false): string
    {
        return '<form class="ojp-form-stack" method="post" action="' . $this->html->escape($this->actionUrls->actionUrl()) . '"'
            . ($upload ? ' enctype="multipart/form-data"' : '') . '>' . $this->security->hiddenFields('oj_quiz_xml')
            . '<input type="hidden" name="operation" value="' . $operation . '">';
    }

    private function preview(array $preview): string
    {
        $issues = '';
        foreach ($preview['issues'] as $issue) {
            $issues .= '<tr><td>' . ($issue->index() + 1) . '</td><td>' . ($issue->problemId() ?? '-') . '</td><td>'
                . $this->html->escape($issue->title()) . '</td><td>' . $this->html->escape($issue->message()) . '</td></tr>';
        }
        $content = '<section class="ojp-section"><h2>가져오기 미리보기</h2>';
        if ($issues !== '') { $content .= '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>XML 항목</th><th>문제 번호</th><th>제목</th><th>오류</th></tr></thead><tbody>' . $issues . '</tbody></table></div>'; }
        $rows = '';
        $count = 0;
        foreach ($preview['rows'] as $row) {
            $blocked = $row['blocked'];
            if (! $blocked) { $count++; }
            $rows .= '<tr><td><input type="checkbox" name="selected_indexes[]" value="' . $row['index'] . '"'
                . ($blocked ? ' disabled' : ' checked') . ' aria-label="XML ' . ($row['index'] + 1) . '번 퀴즈 선택"></td>'
                . '<td>' . $row['problem_id'] . '</td><td><strong>' . $this->html->escape($row['title']) . '</strong>'
                . '<span class="ojp-table-subvalue">' . ($row['existing'] ? '기존 퀴즈 초안 교체' : '새 퀴즈 초안') . '</span></td>'
                . '<td>' . $row['questions'] . '</td><td>' . $row['score'] . '</td><td><span class="ojp-status-badge ojp-status-badge--'
                . ($blocked ? 'danger' : 'success') . '">' . ($blocked ? '적용 불가' : '적용 가능') . '</span>'
                . ($row['message'] === '' ? '' : '<p>' . $this->html->escape($row['message']) . '</p>') . '</td></tr>';
        }
        if ($rows === '') { return $content . '<p>가져올 수 있는 퀴즈 항목이 없습니다.</p></section>'; }
        return $content . $this->form('apply') . '<input type="hidden" name="draft_reference" value="' . $this->html->escape($preview['reference']) . '">'
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>선택</th><th>문제 번호</th><th>퀴즈 제목</th><th>문항</th><th>총점</th><th>검사 결과</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div><button class="ojp-button ojp-button--primary" type="submit"'
            . ($count === 0 ? ' disabled' : '') . '>선택한 퀴즈를 초안으로 저장</button></form></section>';
    }

    private function results(array $results): string
    {
        $rows = '';
        foreach ($results as $row) {
            $rows .= '<tr><td>' . $row['problem_id'] . '</td><td>' . $this->html->escape($row['title']) . '</td><td>'
                . $this->html->escape($row['message']) . '</td><td>'
                . ($row['status'] === 'saved' ? '<a class="ojp-button ojp-button--small" href="/oj-console/quizzes/' . $row['problem_id'] . '/edit">초안 편집</a>' : '-') . '</td></tr>';
        }
        return '<section class="ojp-section"><h2>가져오기 결과</h2><div class="ojp-table-wrap"><table class="ojp-table"><thead><tr><th>문제 번호</th><th>퀴즈 제목</th><th>결과</th><th>작업</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div></section>';
    }
}
