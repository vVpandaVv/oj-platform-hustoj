<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizPublicationService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;

require __DIR__ . '/quiz-deletion.php';
$publicationStart = $quizAssertions;
$repository = new MemoryQuizRepository();
$publicationAudit = new class implements \CodingPanda\OjPlatform\Modules\Problems\Contract\QuizPublicationAudit {
    public array $events = [];
    public bool $fail = false;
    public function record(int $actorUserId, QuizRevision $revision): void {
        if ($this->fail) { throw new RuntimeException('audit unavailable'); }
        $this->events[] = [$actorUserId, $revision->problemId()->value(), $revision->revisionNumber()];
    }
};
$publication = new QuizPublicationService($repository, $xmlCatalog, $quizAccess, $xmlLock, $xmlErrors, $publicationAudit);
$id = new ProblemId(1000);
$definition = quizDefinition('개념 <퀴즈>', 3);
$draft = $repository->saveDraft($id, $definition, 1);
$selection = [1000 => QuizXmlState::capture($draft, null)->fingerprint()];
quizXmlReject(fn () => $publication->process(2, $selection, true), '학습자의 일괄 게시를 거부합니다.');
foreach ([[], [0 => str_repeat('a', 64)], [1000 => 'bad'], [2147483648 => str_repeat('a', 64)], array_fill(1000, 51, str_repeat('a', 64))] as $bad) {
    quizXmlReject(fn () => $publication->process(1, $bad, true), '잘못된 대상·개수·해시를 거부합니다.');
}
$preview = $publication->process(1, $selection + [1001 => $selection[1000]], false);
quizSame(['ready', 'blocked'], array_column($preview, 'status'), '관리 가능 항목과 제외 대상을 구분합니다.');
quizSame(1, $preview[0]['questions'], '게시 전 문항 수를 표시합니다.');
quizSame(null, $repository->published($id), '검토 화면은 게시하지 않습니다.');
quizSame([], $publicationAudit->events, '검토는 게시 감사 이벤트를 남기지 않습니다.');
quizSame('published', $publication->process(1, $selection, true)[0]['status'], '저장된 초안을 게시합니다.');
$first = $repository->published($id);
quizSame(1, $first->revisionNumber(), '첫 버전은 v1입니다.');
quizSame([[1, 1000, 1]], $publicationAudit->events, '문제와 게시 버전을 감사 기록에 남깁니다.');
quizSame('blocked', $publication->process(1, $selection, true)[0]['status'], '이전 확인 요청의 재전송을 차단합니다.');
$current = [1000 => QuizXmlState::capture($repository->draft($id), $first)->fingerprint()];
quizSame('unchanged', $publication->process(1, $current, true)[0]['status'], '같은 내용을 중복 게시하지 않습니다.');
quizSame(1, count($repository->history($id)), '중복 요청으로 버전을 늘리지 않습니다.');

$learner = new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizService($repository, $xmlCatalog, $quizAccess, new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader());
$attempt = $learner->start(2, $id, str_repeat('a', 64));
$repository->saveDraft($id, quizDefinition('비활성', enabled: false), 1);
$state = [1000 => QuizXmlState::capture($repository->draft($id), $first)->fingerprint()];
quizSame('blocked', $publication->process(1, $state, true)[0]['status'], '비활성 초안을 몰래 활성화하지 않습니다.');
$repository->saveDraft($id, quizDefinition('변경 초안'), 1);
$state = [1000 => QuizXmlState::capture($repository->draft($id), $first)->fingerprint()];
$repository->beforePublish = fn () => $repository->saveDraft($id, quizDefinition('동시 수정'), 1);
quizSame('blocked', $publication->process(1, $state, true)[0]['status'], '권한 검사 뒤 발생한 동시 수정도 저장소에서 차단합니다.');
quizSame(1, count($repository->history($id)), '동시 수정된 초안을 게시하지 않습니다.');
$state = [1000 => QuizXmlState::capture($repository->draft($id), $first)->fingerprint()];
$xmlLock->active = true;
quizSame('blocked', $publication->process(1, $state, true)[0]['status'], '문제 번호 변경과 충돌하는 게시를 차단합니다.');
$xmlLock->active = false;
$publicationAudit->fail = true;
quizSame('published', $publication->process(1, $state, true)[0]['status'], '게시 후 감사 기록 장애를 게시 실패로 오인하지 않습니다.');
$publicationAudit->fail = false;
quizSame(2, $repository->published($id)->revisionNumber(), '변경 내용은 새 불변 버전으로 게시합니다.');
quizSame($attempt->revisionId(), $repository->attempt($attempt->id())->revisionId(), '기존 응시는 원래 버전을 유지합니다.');
quizSame($first->id(), $repository->revision($first->id())->id(), '이전 게시 버전도 보존합니다.');

$shortA = $codec->decode($sample)['items'][0]->definition();
$keyedSample = $codec->encode($codec->decode($sample)['items']);
$shortB = $codec->decode(str_replace('<answer>range</answer>', '<answer>changed</answer>', $keyedSample))['items'][0]->definition();
quizSame($shortA->contentHash(), $shortB->contentHash(), '기존 해시는 단답형 답안을 포함하지 않는 호환 구조입니다.');
quizSame(false, $shortA->hasSameContent($shortB), '중복 게시 비교에는 단답형 정답까지 포함합니다.');
quizSame(true, $shortA->hasSameContent($codec->decode($codec->encode($codec->decode($sample)['items']))['items'][0]->definition()), '저장 행 번호와 무관하게 동일한 내용을 비교합니다.');

if (isset($sql, $dbRepository)) {
    $dbDraft = $dbRepository->saveDraft($id, $shortA, 1);
    $beforeQuestionIds = array_map(fn ($question) => $question->id(), $dbDraft->definition()->questions());
    $dbPublished = $dbRepository->publishStoredDraft($id, QuizXmlState::capture($dbDraft, null), 1);
    quizSame(1, $dbPublished->revisionNumber(), '실제 DB의 저장된 초안을 게시합니다.');
    quizSame($beforeQuestionIds, array_map(fn ($question) => $question->id(), $dbRepository->draft($id)->definition()->questions()), '게시 때문에 초안 문항을 다시 쓰지 않습니다.');
    $state = QuizXmlState::capture($dbRepository->draft($id), $dbPublished);
    quizSame($dbPublished->id(), $dbRepository->publishStoredDraft($id, $state, 1)->id(), '실제 저장소도 같은 내용의 중복 버전을 만들지 않습니다.');
    $changed = $dbRepository->saveDraft($id, $shortB, 1);
    quizXmlReject(fn () => $dbRepository->publishStoredDraft($id, $state, 1), '실제 저장소가 변경된 초안을 거부합니다.');
    quizSame('ROLLBACK', end($sql->queries), '변경된 기준 상태는 롤백합니다.');
    $state = QuizXmlState::capture($changed, $dbPublished);
    $sql->pdo->exec("CREATE TRIGGER fail_publish BEFORE INSERT ON quiz_revisions WHEN NEW.status = 'published' BEGIN SELECT RAISE(ABORT, 'publish failure'); END");
    try { $dbRepository->publishStoredDraft($id, $state, 1); throw new LogicException('게시 실패가 필요합니다.'); }
    catch (PDOException $error) { quizAssert(str_contains($error->getMessage(), 'publish failure'), 'DB 쓰기 실패를 확인합니다.'); }
    quizSame('ROLLBACK', end($sql->queries), '부분 게시를 롤백합니다.');
    quizSame($dbPublished->id(), $dbRepository->published($id)->id(), '실패한 게시 후 기존 게시 슬롯을 복원합니다.');
    $sql->pdo->exec('DROP TRIGGER fail_publish');
    quizSame(2, $dbRepository->publishStoredDraft($id, $state, 1)->revisionNumber(), '단답형 정답만 바뀌어도 새 버전으로 게시합니다.');
}

$publicationAction = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Action\PublishQuizzesActionHandler($publication, $guard, $pages, $urls, $security, $html, $xmlErrors);
$repository->saveDraft($id, quizDefinition('검토 <script>alert(1)</script>'), 1);
$state = [1000 => QuizXmlState::capture($repository->draft($id), $repository->published($id))->fingerprint()];
$request = new HttpRequest('POST', '/oj-action', [], ['intent' => 'preview', 'selected_quizzes' => $state]);
$guard->nonce = false;
quizSame(400, $publicationAction->handle($request)->status(), '게시용 nonce를 검사합니다.');
$guard->nonce = true;
$confirmation = $publicationAction->handle($request);
quizAssert(str_contains($confirmation->body(), 'confirm_publish') && str_contains($confirmation->body(), '게시 예정 1개'), '별도 검토와 명시적 게시 확인을 제공합니다.');
quizAssert(! str_contains($confirmation->body(), '<script>alert(1)</script>'), '확인·결과 화면의 제목을 이스케이프합니다.');
quizSame('oj_quiz_publish', end($guard->verified), '삭제와 별도의 게시 보안 토큰을 사용합니다.');
quizSame(400, $publicationAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'publish', 'selected_quizzes' => $state]))->status(), '게시 확인 없이는 쓰지 않습니다.');
$applied = $publicationAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'publish', 'confirm_publish' => '1', 'selected_quizzes' => $state]));
quizAssert(str_contains($applied->body(), '게시 완료 1개') && ! str_contains($applied->body(), 'confirm_publish'), '완료 화면에는 항목별 게시 결과를 표시합니다.');
$list = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\QuizAdminListPageHandler($pages, $accounts, new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizService($repository, $xmlCatalog, $quizAccess, new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader()), $html, $urls, $security);
$listHtml = $list->handle($route, new HttpRequest('GET', '/oj-console/quizzes'))->body();
quizAssert(str_contains($listHtml, '선택 게시 검토') && substr_count($listHtml, 'data-ojp-bulk-copy') === 2, '공통 선택을 복사하는 별도의 게시·삭제 폼을 제공합니다.');
quizSame(1,substr_count($listHtml,'data-ojp-dialog-open="quiz-download-1000"'),'퀴즈 한 행에는 다운로드 진입을 하나만 둡니다.');
quizSame(1,substr_count($listHtml,'data-ojp-dialog-open="quiz-file-tools"'),'상단 파일 가져오기·내보내기 진입을 하나로 통합합니다.');
quizAssert(str_contains($listHtml,'현재 초안')&&str_contains($listHtml,'고정된 게시 판')&&str_contains($listHtml,'학생 제출·응시 기록은 포함하지 않습니다.'),'실제 내보내기 판과 파일의 포함·제외 범위를 안내합니다.');
$configuredMenus=require $pluginRoot.'/config/menus.php';$configuredLocalNav=require $pluginRoot.'/config/console-local-nav.php';
quizAssert(!in_array('problems.quiz_xml',array_column($configuredMenus,0),true)&&!str_contains(json_encode($configuredLocalNav,JSON_THROW_ON_ERROR),'problems.quiz_xml'),'중복 XML 메뉴·탭을 제거하고 파일 도구 안에서 연결합니다.');
$configuredRoutes=require $pluginRoot.'/config/routes.php';
quizSame(1,count(array_filter($configuredRoutes,static fn(array $row):bool=>$row['name']==='console.quizzes.xml'&&$row['path']==='/oj-console/quizzes/xml')),'기존 XML 실제 경로는 유지합니다.');
echo 'Quiz publication checks: ' . ($quizAssertions - $publicationStart) . ' passed.' . PHP_EOL;
foreach (['list' => $listHtml, 'confirmation' => $confirmation->body(), 'result' => $applied->body()] as $screen => $body) {
    if (in_array('--render-publish=' . $screen, $argv, true)) {
        echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
            . file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css')
            . '</style><body class="ojp-app"><main style="max-width:1200px;padding:24px 16px;margin:auto">' . $body . '</main></body></html>';
    }
}
