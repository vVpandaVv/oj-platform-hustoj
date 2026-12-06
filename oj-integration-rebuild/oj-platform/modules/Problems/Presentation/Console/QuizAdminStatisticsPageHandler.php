<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\QuizHtml;
use DomainException;

final class QuizAdminStatisticsPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly WordPressUserGateway $users,
        private readonly QuizService $quizzes,
        private readonly QuizHtml $html
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $problemId = new ProblemId((int) ($route->parameters()['problem_id'] ?? 0));
        $userId = $this->accounts->current()->identity()?->userId() ?? 0;
        $revisionId = max(0, (int) $request->queryString('revision_id'));
        try {
            $phase = $request->queryString('assessment');
            if ($phase === 'report-sheets') {
                return $this->reportSheets($userId, $problemId, $revisionId, $request->queryString('attempts'), $request->queryString('include_work') === '1', $request->queryString('snapshots'));
            }
            if ($phase !== '') {
                if (!in_array($phase,['overview','receipts'],true)) { throw new DomainException(); }
                $attempt = (int)$request->queryString('attempt');
                $list = $phase === 'receipts';
                $data = $this->quizzes->teacherReceipts($userId,$problemId,$list,(int)$request->queryString('receipt_page'),$attempt);
                $names = [];
                if ($data['rows']) {
                    foreach ($this->users->findMany(array_values(array_unique(array_map('intval',array_column($data['rows'],'user_id'))))) as $person) {
                        $names[$person->userId()] = $person;
                    }
                }
                return $this->pages->respond($list ? '퀴즈 제출 현황' : '퀴즈 개요',
                    QuizAssessmentReceipts::render($problemId->value(),$data,$names,$list,$attempt,$userId).$this->html->participationMonitor($this->quizzes->participationConfiguration($userId,$problemId,'monitor')),'problems.quiz',$request);
            }
            $this->quizzes->managed($userId, $problemId);
            $context = $this->quizzes->statistics(
                $userId,
                $problemId,
                $revisionId > 0 ? $revisionId : null
            );
        } catch (DomainException) {
            return $this->pages->respond(
                '퀴즈 통계',
                '<div class="ojp-empty-state"><h1>퀴즈 통계를 열 수 없습니다.</h1>'
                    . '<a class="ojp-button" href="/oj-console/quizzes">퀴즈 목록</a></div>',
                'problems.quiz',
                $request,
                404
            );
        }
        $statistics = $context['statistics'];
        $userIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) ($row['user_id'] ?? 0),
            $statistics['attempt_rows']
        )));
        $userMap = [];
        foreach ($this->users->findMany($userIds) as $identity) {
            $userMap[$identity->userId()] = $identity;
        }
        $content = '<header class="ojp-page-header"><div><p class="ojp-eyebrow">'
            . '게시 버전 v' . $context['revision']->revisionNumber()
            . '</p><h1>' . $this->html->escape(
                $context['revision']->definition()->title()
            ) . ' 통계</h1><p>응시 결과를 읽기 전용으로 분석합니다.</p></div>'
            . '<a class="ojp-button" href="/oj-console/quizzes/'
            . $problemId->value() . '/edit">퀴즈 편집</a>'.\CodingPanda\OjPlatform\Ui\View\AssessmentShell::button($userId).'</header>'
            . QuizAssessmentReceipts::phases($problemId->value(),true,'보고서')
            . '<div class="ojp-notice ojp-notice--warning"><strong>'
            . '학습자 답안과 점수는 수정하지 않습니다.</strong><p>'
            . '오류가 있으면 초안을 교정해 새 불변 버전을 게시합니다.</p></div>'
            . $this->revisionFilter($problemId, $context['history'], $context['revision'])
            . '<div class="ojp-metric-grid"><div class="ojp-metric"><span>완료 응시</span>'
            . '<strong>' . number_format($statistics['attempt_count']) . '</strong></div>'
            . '<div class="ojp-metric"><span>평균 점수</span><strong>'
            . $this->html->score($statistics['average_score']) . '</strong></div>'
            . '<div class="ojp-metric"><span>총점</span><strong>'
            . $this->html->score($context['revision']->definition()->maxScore())
            . '</strong></div></div>'
            . $this->questionTable($statistics['question_rows'])
            . $this->attemptTable(
                $statistics['attempt_rows'],
                $userMap,
                $problemId,
                $context['revision']
            );

        return $this->pages->respond(
            '퀴즈 통계',
            $content.$this->html->participationMonitor($this->quizzes->participationConfiguration($userId,$problemId,'monitor')),
            'problems.quiz',
            $request
        );
    }

    /**
     * @param list<QuizRevision> $history
     */
    private function revisionFilter(
        ProblemId $problemId,
        array $history,
        QuizRevision $selected
    ): string {
        $options = '';
        foreach ($history as $revision) {
            $options .= '<option value="' . $revision->id() . '"'
                . ($revision->id() === $selected->id() ? ' selected' : '')
                . '>v' . $revision->revisionNumber()
                . ($revision->isCurrentPublished() ? ' · 현재' : '')
                . '</option>';
        }

        return '<form class="ojp-filter-bar" method="get" action="/oj-console/quizzes/'
            . $problemId->value() . '/statistics"><label class="ojp-field">'
            . '<span class="ojp-label">게시 버전</span><select class="ojp-select"'
            . ' name="revision_id">' . $options . '</select></label>'
            . '<button class="ojp-button" type="submit">보기</button></form>';
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function questionTable(array $rows): string
    {
        $html = '';
        foreach ($rows as $index => $row) {
            $answers = (int) ($row['answer_count'] ?? 0);
            $correct = (int) ($row['correct_count'] ?? 0);
            $rate = $answers > 0 ? round(($correct / $answers) * 100, 1) : 0;
            $html .= '<tr><td>' . ($index + 1) . '</td><td>'
                . $this->html->escape((string) ($row['title'] ?? ''))
                . '</td><td>' . number_format($answers) . '</td><td>'
                . number_format($correct) . '</td><td>' . $rate . '%</td></tr>';
        }
        if ($html === '') {
            $html = '<tr><td colspan="5">집계할 문항이 없습니다.</td></tr>';
        }

        return '<section class="ojp-content-section"><h2>문항별 정답률</h2>'
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr>'
            . '<th>문항</th><th>제목</th><th>답안</th><th>정답</th><th>정답률</th>'
            . '</tr></thead><tbody>' . $html . '</tbody></table></div></section>';
    }

    /** D-016: printable sheets for the requested attempts, rendered only after the managed-quiz check. */
    private function reportSheets(int $userId, ProblemId $problemId, int $revisionId, string $attempts, bool $includeWork = false, string $snapshotText = ''): HttpResponse
    {
        $headers = ['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'];
        if ($revisionId < 1 || preg_match('/^\d{1,18}(,\d{1,18}){0,99}$/', $attempts) !== 1) {
            return new HttpResponse(400, $headers, json_encode(['sheets'=>[]], JSON_THROW_ON_ERROR));
        }
        $snapshots = [];
        if ($includeWork) {
            if (preg_match('/^[1-9]\d{0,17}:[a-f0-9]{64}(,[1-9]\d{0,17}:[a-f0-9]{64}){0,99}$/', $snapshotText) !== 1) {
                return new HttpResponse(400, $headers, '{"sheets":[]}');
            }
            foreach (explode(',', $snapshotText) as $pair) { [$id,$token] = explode(':',$pair); $snapshots[(int)$id] = $token; }
        }
        try {
            $records = $this->quizzes->reportAttempts($userId, $problemId, $revisionId, array_map('intval', explode(',', $attempts)), $includeWork);
        } catch (DomainException) {
            return new HttpResponse(403, $headers, json_encode(['sheets'=>[]], JSON_THROW_ON_ERROR));
        }
        $loaded = [];
        $identities = [];
        if ($includeWork) {
            if (count($records) !== count(array_unique(explode(',', $attempts)))) { return new HttpResponse(409, $headers, '{"sheets":[]}'); }
            foreach ($records as $record) {
                $attempt = $record['attempt'];
                $token = QuizAssessmentReceipts::reportToken($attempt->id(),$attempt->userId(),$attempt->revisionId(),$attempt->score(),$attempt->maxScore(),$attempt->startedAt(),$attempt->submittedAt());
                if (!isset($snapshots[$attempt->id()]) || !hash_equals($token,$snapshots[$attempt->id()])) { return new HttpResponse(409, $headers, '{"sheets":[]}'); }
                $loaded[$attempt->id()] = QuizAssessmentReceipts::workSnapshot($attempt,$record['revision']);
                $identities[] = $attempt->id().':'.$token;
            }
        }
        $people = [];
        if ($records) {
            foreach ($this->users->findMany(array_values(array_unique(array_map(static fn(array $r): int => $r['attempt']->userId(), $records)))) as $person) {
                $people[$person->userId()] = $person;
            }
        }
        $today = $this->html->date(gmdate('Y-m-d H:i:s'), 'Y-m-d');
        $sheets = [];
        $work = [];
        foreach ($records as $record) {
            $person = $people[$record['attempt']->userId()] ?? null;
            $student = $person ? $person->displayName().' ('.$person->userLogin().')' : '사용자 #'.$record['attempt']->userId();
            $sheets[] = QuizAssessmentReceipts::sheet($record['attempt'], $record['revision'],
                $student,
                $today, $this->html->date($record['attempt']->submittedAt()), fn(float $v): string => $this->html->score($v));
            if ($includeWork) { $work[] = QuizAssessmentReceipts::studentWork($record['attempt'], $record['revision'], $student); }
        }
        if ($includeWork) {
            try { $latest = $this->quizzes->reportAttempts($userId,$problemId,$revisionId,array_keys($loaded),true); }
            catch (DomainException) { return new HttpResponse(403, $headers, '{"sheets":[]}'); }
            if (count($latest) !== count($loaded)) { return new HttpResponse(409, $headers, '{"sheets":[]}'); }
            foreach ($latest as $record) {
                $id = $record['attempt']->id();
                if (!isset($loaded[$id]) || !hash_equals($loaded[$id],QuizAssessmentReceipts::workSnapshot($record['attempt'],$record['revision']))) {
                    return new HttpResponse(409, $headers, '{"sheets":[]}');
                }
            }
        }
        return new HttpResponse(200, $headers, json_encode(['sheets'=>$sheets] + ($includeWork ? ['work'=>$work,'snapshots'=>$identities] : []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, UserIdentity> $users
     */
    private function attemptTable(
        array $rows,
        array $users,
        ProblemId $problemId,
        QuizRevision $revision
    ): string {
        $html = '';
        $latest = [];
        foreach ($rows as $row) {
            $userId = (int) ($row['user_id'] ?? 0);
            $identity = $users[$userId] ?? null;
            $userLabel = $identity === null
                ? '사용자 #' . $userId
                : $identity->displayName() . ' (' . $identity->userLogin() . ')';
            // Rows are newest first: without a selection, print each student's latest attempt once.
            $first = !isset($latest[$userId]);
            $latest[$userId] = true;
            $html .= '<tr><td><label class="ojp-check"><input type="checkbox" value="' . (int) ($row['id'] ?? 0)
                . '" data-report-snapshot="'.QuizAssessmentReceipts::reportToken((int)$row['id'],$userId,$revision->id(),(float)$row['score'],(float)$row['max_score'],(string)$row['started_at'],$row['submitted_at'] ?? null)
                . '" data-report-pick' . ($first ? ' data-print-default' : '') . '> '
                . $this->html->escape($userLabel) . '</label></td><td>'
                . $this->html->score((float) ($row['score'] ?? 0)) . ' / '
                . $this->html->score((float) ($row['max_score'] ?? 0))
                . '</td><td>' . (int) ($row['correct_count'] ?? 0) . ' / '
                . (int) ($row['question_count'] ?? 0) . '</td><td>'
                . $this->html->duration(
                    (string) ($row['started_at'] ?? ''),
                    is_string($row['submitted_at'] ?? null)
                        ? $row['submitted_at']
                        : null
                ) . '</td><td>'
                . $this->html->escape($this->html->date(
                    is_string($row['submitted_at'] ?? null)
                        ? $row['submitted_at']
                        : null
                ))
                . '</td><td><a class="ojp-button ojp-button--small" href="/quizzes/'
                . $problemId->value() . '/attempts/' . (int) ($row['id'] ?? 0)
                . '">결과</a></td></tr>';
        }
        if ($html === '') {
            $html = '<tr><td colspan="6">완료된 응시가 없습니다.</td></tr>';
        }

        $source = '/oj-console/quizzes/' . $problemId->value() . '/statistics?assessment=report-sheets&revision_id=' . $revision->id();
        return '<section class="ojp-content-section" data-ojp-report data-report-source="' . $this->html->escape($source)
            . '" data-report-title="' . $this->html->escape($revision->definition()->title() . ' 학생별 보고서') . '"><div class="ojp-section-heading">'
            . '<div><h2>응시자 결과</h2><p>최근 500건까지 표시합니다. 자동 채점 결과라 승인 단계가 없습니다.</p></div></div>'
            . '<div class="ojp-bulk-approve" role="toolbar" aria-label="일괄 처리">'
            . '<button class="ojp-button" type="button" data-report-print>학생별 보고서 출력</button>'
            . '<label class="ojp-check"><input type="checkbox" data-report-include-work> 학생 작성 내용 포함</label>'
            . '<span class="ojp-bulk-approve__count" data-bulk-count>선택 0명 / 전체 ' . count($rows) . '명</span></div>'
            . '<p>체크한 응시를 한 장씩 출력합니다. 체크하지 않으면 학생마다 가장 최근 응시를 출력합니다.</p>'
            . '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr>'
            . '<th>사용자</th><th>점수</th><th>정답</th><th>풀이 시간</th><th>제출</th>'
            . '<th>보기</th>'
            . '</tr></thead><tbody>' . $html . '</tbody></table></div>'
            . '<script src="' . $this->html->escape(\CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\QuizReportAssets::script()) . '" defer></script></section>';
    }
}
