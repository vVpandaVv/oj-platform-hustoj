<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Problems\Application\QuizDeletionService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;

require __DIR__ . '/quiz-xml.php';
$start = $quizAssertions;
$failedRead = new \CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\ProblemPlatformDatabase(new class {
    public string $last_error = 'test query failure';
    public function get_row(string $sql, string $mode): mixed { return null; }
    public function get_results(string $sql, string $mode): mixed { return false; }
});
foreach ([fn () => $failedRead->checkedRow('SELECT 1'), fn () => $failedRead->checkedRows('SELECT 1')] as $read) {
    try { $read(); throw new LogicException('조회 장애를 누락으로 처리했습니다.'); }
    catch (RuntimeException $error) { quizAssert(str_contains($error->getMessage(), 'test query failure'), '조회 오류이면 삭제 보호가 실패 닫힘으로 동작합니다.'); }
}
$repository = new MemoryQuizRepository();
$audit = new class implements \CodingPanda\OjPlatform\Modules\Problems\Contract\QuizDeletionAudit {
    public array $events = [];
    public function record(int $actorUserId, int $problemId, bool $draftOnly): void { $this->events[] = [$actorUserId, $problemId, $draftOnly]; }
};
$deletion = new QuizDeletionService($repository, $xmlCatalog, $quizAccess, $xmlLock, $xmlErrors, $audit);
$id = new ProblemId(1000);
$draft = $repository->saveDraft($id, quizDefinition('개념 <퀴즈>'), 1);
$selection = [1000 => QuizXmlState::capture($draft, null)->fingerprint()];
quizXmlReject(fn () => $deletion->process(2, $selection, 'draft', true), '학습자는 삭제할 수 없습니다.');
foreach ([[], [0 => str_repeat('a', 64)], [1000 => 'bad'], array_fill(0, 51, str_repeat('a', 64))] as $bad) {
    quizXmlReject(fn () => $deletion->process(1, $bad, 'draft', true), '선택 누락·초과·잘못된 상태를 거부합니다.');
}
quizXmlReject(fn () => $deletion->process(1, $selection, 'everything', true), '알 수 없는 삭제 범위를 거부합니다.');
quizSame('ready', $deletion->process(1, $selection, 'draft', false)[0]['status'], '미리보기에서 삭제 대상을 확인합니다.');
quizSame($draft->id(), $repository->draft($id)->id(), '확인 전에는 삭제하지 않습니다.');
quizSame('blocked', $deletion->process(1, [1001 => $selection[1000]], 'unused', true)[0]['status'], '관리할 수 없는 문제를 제외합니다.');
quizSame('deleted', $deletion->process(1, $selection, 'draft', true)[0]['status'], '확인된 초안을 삭제합니다.');
quizSame(null, $repository->draft($id), '삭제한 초안은 목록에서 사라집니다.');
quizSame([[1, 1000, true]], $audit->events, '실제 삭제에만 감사 기록을 남깁니다.');
quizSame('blocked', $deletion->process(1, $selection, 'draft', true)[0]['status'], '재전송으로 이미 삭제한 초안을 다시 삭제하지 않습니다.');
$draft = $repository->saveDraft($id, quizDefinition('초기'), 1);
$old = [1000 => QuizXmlState::capture($draft, null)->fingerprint()];
$repository->saveDraft($id, quizDefinition('다른 관리자 수정'), 1);
quizSame('blocked', $deletion->process(1, $old, 'unused', true)[0]['status'], '확인 뒤 변경된 퀴즈를 지우지 않습니다.');
$published = $repository->publishDraft($id, quizDefinition('게시 버전'), 1);
$learner = new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizService($repository, $xmlCatalog, $quizAccess, new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader());
$attempt = $learner->start(2, $id, str_repeat('c', 64));
$selection = [1000 => QuizXmlState::capture($repository->draft($id), $published)->fingerprint()];
quizSame('blocked', $deletion->process(1, $selection, 'unused', true)[0]['status'], '진행 중 응시도 전체 삭제를 차단합니다.');
quizSame('deleted', $deletion->process(1, $selection, 'draft', true)[0]['status'], '응시가 있어도 사용하지 않는 초안만 삭제할 수 있습니다.');
quizSame($published->id(), $repository->published($id)->id(), '게시 버전을 보존합니다.');
quizSame($attempt, $repository->attempt($attempt->id()), '진행 중 응시를 보존합니다.');
$learner->submit(2, $id, $attempt->id(), []);
quizSame('blocked', $deletion->process(1, [1000 => QuizXmlState::capture(null, $published)->fingerprint()], 'unused', true)[0]['status'], '완료 응시도 전체 삭제를 차단합니다.');

if (isset($sql, $dbRepository)) {
    $current = $dbRepository->draft($id);
    $dbRepository->deleteUnused($id, QuizXmlState::capture($current, null), true);
    quizSame(null, $dbRepository->draft($id), '실제 DB에서 초안을 삭제합니다.');
    foreach (['quiz_questions', 'quiz_choices'] as $table) { quizSame(0, (int) $sql->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(), '종속 문항과 선택지까지 정리합니다.'); }
    $publishedDb = $dbRepository->publishDraft($id, quizDefinition('DB 게시'), 1);
    $dbState = QuizXmlState::capture($dbRepository->draft($id), $publishedDb);
    $sql->pdo->exec('INSERT INTO quiz_attempt_summaries (problem_id,quiz_revision_id,status) VALUES (1000,' . $publishedDb->id() . ',\'in_progress\')');
    quizXmlReject(fn () => $dbRepository->deleteUnused($id, $dbState, false), '실제 DB에서 응시 기록을 보호합니다.');
    quizSame('ROLLBACK', end($sql->queries), '차단한 전체 삭제는 롤백합니다.');
    $dbRepository->deleteUnused($id, $dbState, true);
    quizSame($publishedDb->id(), $dbRepository->published($id)->id(), '초안 삭제 뒤 실제 게시 버전을 유지합니다.');
    $sql->pdo->exec('DELETE FROM quiz_attempt_summaries');
    $sql->pdo->exec("CREATE TRIGGER fail_delete BEFORE DELETE ON quiz_revisions BEGIN SELECT RAISE(ABORT, 'test failure'); END");
    try { $dbRepository->deleteUnused($id, QuizXmlState::capture(null, $publishedDb), false); throw new RuntimeException('삭제 실패가 발생해야 합니다.'); }
    catch (PDOException $error) { quizAssert(str_contains($error->getMessage(), 'test failure'), 'SQL 삭제 실패를 확인합니다.'); }
    quizSame('ROLLBACK', end($sql->queries), '부분 삭제도 트랜잭션으로 롤백합니다.');
    quizAssert((int) $sql->pdo->query('SELECT COUNT(*) FROM quiz_questions')->fetchColumn() > 0, '실패 시 문항을 복원합니다.');
    $sql->pdo->exec('DROP TRIGGER fail_delete');
    $dbRepository->deleteUnused($id, QuizXmlState::capture(null, $publishedDb), false);
    quizSame(null, $dbRepository->published($id), '응시 없는 전체 버전을 삭제합니다.');
}

$html = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\QuizHtml(new \CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml($topics));
$deleteAction = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Action\DeleteQuizzesActionHandler($deletion, $guard, $pages, $urls, $security, $html, $xmlErrors);
$repository->saveDraft($id, quizDefinition('확인 <script>alert(1)</script>'), 1);
$selection = [1000 => QuizXmlState::capture($repository->draft($id), $repository->published($id))->fingerprint()];
$request = new HttpRequest('POST', '/oj-action', [], ['intent' => 'preview', 'selected_quizzes' => $selection]);
$guard->nonce = false;
quizSame(400, $deleteAction->handle($request)->status(), '삭제 액션에서도 nonce를 검사합니다.');
$guard->nonce = true;
$confirmation = $deleteAction->handle($request);
quizAssert(str_contains($confirmation->body(), '퀴즈 삭제 확인') && str_contains($confirmation->body(), 'confirm_delete'), '별도의 확인 단계와 체크박스를 제공합니다.');
quizAssert(!str_contains($confirmation->body(), '<script>alert(1)</script>'), '삭제 제목도 HTML 이스케이프합니다.');
quizSame(400, $deleteAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'delete', 'selected_quizzes' => $selection]))->status(), '명시적 삭제 확인이 없으면 거부합니다.');

$repository->saveDraft($id, quizDefinition('개념 퀴즈'), 1);
$listService = new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizService($repository, $xmlCatalog, $quizAccess, new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader());
$list = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\QuizAdminListPageHandler($pages, $accounts, $listService, $html, $urls, $security);
$listResponse = $list->handle($route, new HttpRequest('GET', '/oj-console/quizzes'));
quizAssert(str_contains($listResponse->body(), 'data-ojp-select-all') && str_contains($listResponse->body(), 'selected_quizzes[1000]'), '목록에서 현재 페이지 선택과 상태 해시를 제공합니다.');
foreach (['list' => $listResponse, 'confirmation' => $confirmation] as $screen => $response) {
    if (in_array('--render-delete=' . $screen, $argv, true)) {
        echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
            . file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css')
            . '</style><body class="ojp-app"><main style="max-width:1200px;padding:24px 16px;margin:auto">' . $response->body() . '</main></body></html>';
    }
}
printf("Quiz deletion: %d additional checks passed.\n", $quizAssertions - $start);
