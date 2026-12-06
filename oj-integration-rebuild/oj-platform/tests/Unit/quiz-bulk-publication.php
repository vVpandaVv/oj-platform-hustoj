<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Jobs\Application\IdempotencyKeyFactory;
use CodingPanda\OjPlatform\Modules\Jobs\Application\JobManager;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\ClaimedJobItem;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftReference;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobDefinition;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobWorkItem;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizBulkPublicationService;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizDraftPublishJobHandler;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizPublicationService;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizService;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemGateway;
use CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemDraft;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemSearch;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemStatistics;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemVisibility;

require __DIR__ . '/quiz-publication.php';
$bulkStart = $quizAssertions;

$bulkGateway = new class implements ProblemGateway {
    public array $removed = [];
    public function search(ProblemSearch $search): array { return []; }
    public function count(ProblemSearch $search): int { return 0; }
    public function find(ProblemId $id): ?JudgeProblem {
        return isset($this->removed[$id->value()]) ? null : new JudgeProblem($id, '문제 ' . $id->value(),
            '기존 본문', '입력', '출력', '샘플 입력', '샘플 출력', '', '', 1, 128, false,
            ProblemVisibility::Published, 0, 0, '', '', '', '', null);
    }
    public function findMany(array $ids): array { return array_values(array_filter(array_map($this->find(...), $ids))); }
    public function nextId(): ProblemId { return new ProblemId(2000); }
    public function createNext(ProblemDraft $draft): ProblemId { throw new LogicException('문제를 생성하면 안 됩니다.'); }
    public function create(ProblemId $id, ProblemDraft $draft): void { throw new LogicException('문제를 생성하면 안 됩니다.'); }
    public function update(ProblemId $id, ProblemDraft $draft): void { throw new LogicException('문제를 수정하면 안 됩니다.'); }
    public function archive(ProblemId $id, bool $archived): void { throw new LogicException('문제를 수정하면 안 됩니다.'); }
    public function statistics(ProblemId $id): ProblemStatistics { return new ProblemStatistics($id, 0, 0, []); }
    public function ranking(ProblemId $id, int $limit = 100): array { return []; }
    public function availableColumns(): array { return []; }
};
$bulkCatalog = new ProblemCatalogService($bulkGateway, new QuizMetadata(), $assignments, $problemAccess, $permissions);
$bulkRepository = new MemoryQuizRepository();
for ($n = 1000; $n < 1117; ++$n) {
    $bulkRepository->saveDraft(new ProblemId($n), quizDefinition('개념 <퀴즈> ' . $n), 1);
}
$bulkRepository->saveDraft(new ProblemId(1115), quizDefinition('비활성', enabled: false), 1);
$bulkRepository->publishDraft(new ProblemId(1116), $bulkRepository->draft(new ProblemId(1116))->definition(), 1);
$bulkService = new QuizService($bulkRepository, $bulkCatalog, $quizAccess, new QuizGrader());
$bulkPublication = new QuizPublicationService($bulkRepository, $bulkCatalog, $quizAccess, $xmlLock, $xmlErrors, $publicationAudit);
$bulkVault = new QuizJobVault();
$bulkQueue = new QuizJobQueue();
$bulkDefinitions = new DefinitionRegistry('quiz-bulk-jobs', JobDefinition::class);
$bulkDefinitions->register(JobDefinition::fromArray(['key' => 'quiz_draft_publish', 'owner_module' => 'problems',
    'definition_version' => '1', 'max_attempts' => 1, 'uses_steps' => false]));
$bulk = new QuizBulkPublicationService($bulkRepository, $bulkService, $bulkPublication, $quizAccess, $bulkVault,
    new JobManager($bulkDefinitions, new IdempotencyKeyFactory(), $bulkVault, $bulkQueue));

quizXmlReject(fn () => $bulk->createPreview(2), '학생은 전체 게시를 검토할 수 없습니다.');
$scoped = $bulk->createPreview(3);
quizSame(1, $scoped['ready'], '문제 담당자는 자신이 관리하는 초안만 선택합니다.');
quizSame(1000, $scoped['rows'][0]['problem_id'], '권한 없는 나머지 문제는 확인 목록에도 노출하지 않습니다.');
$preview = $bulk->createPreview(1);
$reference = $preview['reference'];
quizSame(117, $preview['total'], '50개와 100개를 넘는 전체 초안을 조회합니다.');
quizSame(115, $preview['ready'], '활성 변경 초안 전체를 선택합니다.');
quizSame(1, $preview['blocked'], '비활성 초안은 자동 활성화하지 않습니다.');
quizSame(1, $preview['unchanged'], '이미 같은 내용이 게시된 초안은 제외합니다.');
quizSame(100, count($preview['rows']), '확인 목록만 100개씩 표시합니다.');
quizSame(17, count($bulk->preview(1, $reference, 2)['rows']), '다음 페이지에서 나머지 확인 목록을 표시합니다.');
quizSame(115, $bulk->preview(1, $reference, 2)['ready'], '페이지 이동으로 전체 선택이 줄어들지 않습니다.');
quizSame(2, $bulk->preview(1, $reference, 999)['page'], '잘못된 페이지 번호는 마지막 페이지로 제한합니다.');
quizSame(null, $bulkRepository->published(new ProblemId(1000)), '검토 전후에 초안을 게시하지 않습니다.');
quizXmlReject(fn () => $bulk->preview(3, $reference), '다른 관리자는 확인 참조를 재사용할 수 없습니다.');
quizXmlReject(fn () => $bulk->preview(1, 'invalid'), '잘못된 확인 참조를 거부합니다.');
$snapshot = $bulkVault->find(new FormDraftReference($reference), 1)->payload();
quizAssert(! str_contains(json_encode($snapshot, JSON_THROW_ON_ERROR), 'question_key'), '확인 스냅샷에 문항·정답 본문을 복제하지 않습니다.');
$bulkRepository->saveDraft(new ProblemId(1200), quizDefinition('검토 후 추가'), 1);
$bulkRepository->saveDraft(new ProblemId(1001), quizDefinition('검토 후 수정'), 1);
quizSame(77, $bulk->enqueue(1, $reference)->jobId(), '한 번 확인으로 전체 게시 Jobs를 등록합니다.');
quizSame('quiz_draft_publish', $bulkQueue->plan->jobType(), '전용 게시 작업을 등록합니다.');
quizSame(115, count($bulkQueue->items), '페이지 크기와 무관하게 모든 대상 항목을 큐에 등록합니다.');
quizSame(false, in_array(1200, $bulkQueue->plan->targetSummary()['problem_ids'], true), '검토 후 새로 생긴 초안은 게시 대상에 넣지 않습니다.');
quizSame(null, $bulkRepository->published(new ProblemId(1000)), '등록 요청에서 직접 전체 게시를 실행하지 않습니다.');
$payloads = [];
foreach ($bulkQueue->items as $item) {
    $payload = $bulkVault->find($item->payloadReference(), 1)->payload();
    $payloads[$payload['problem_id']] = $payload;
}
$handler = new QuizDraftPublishJobHandler($bulk);
$claim = new ClaimedJobItem(77, 1, 'quiz_draft_publish', 'problem', '1001', null, null, str_repeat('a', 64),
    $bulkQueue->items[1]->payloadReference(), 1, 1, 1, str_repeat('b', 64));
quizSame('needs_attention', $handler->handle(new JobWorkItem($claim, $payloads[1001]))->outcome(),
    '확인 후 수정된 초안은 항목별 확인 필요로 남깁니다.');
quizSame(null, $bulkRepository->published(new ProblemId(1001)), '변경된 초안을 의도치 않게 게시하지 않습니다.');
$publishedCount = 0;
foreach ($payloads as $id => $payload) {
    if ($id === 1001) { continue; }
    quizSame('published', $bulk->execute(1, $payload)['status'], '큐의 저장된 초안을 게시합니다.');
    ++$publishedCount;
}
quizSame(114, $publishedCount, '50개 초과 대상이 모두 처리됩니다.');
$attemptBefore = $bulkService->start(2, new ProblemId(1000), str_repeat('c', 64));
quizSame('unchanged', $bulk->execute(1, $payloads[1000])['status'], '작업 재전송은 같은 버전을 또 만들지 않습니다.');
quizSame(1, count($bulkRepository->history(new ProblemId(1000))), '중복 실행으로 게시 버전이 증가하지 않습니다.');
quizSame($attemptBefore->revisionId(), $bulkRepository->attempt($attemptBefore->id())->revisionId(), '기존 응시가 원래 버전을 유지합니다.');
quizXmlReject(fn () => $bulk->execute(3, $payloads[1002]), '실행 시점의 문제별 관리 권한도 확인합니다.');
quizXmlReject(fn () => $bulk->execute(1, ['problem_id' => 1000, 'state' => 'bad']), '손상된 작업 입력을 거부합니다.');
$bulkGateway->removed[1002] = true;
quizXmlReject(fn () => $bulk->execute(1, $payloads[1002]), '실행 전에 삭제된 문제를 게시하지 않습니다.');
unset($bulkGateway->removed[1002]);

$wholeAction = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Action\PublishQuizzesActionHandler(
    $bulkPublication, $guard, $pages, $urls, $security, $html, $xmlErrors, $bulk);
$guard->nonce = false;
quizSame(400, $wholeAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'preview_all']))->status(), '전체 게시 검토도 nonce를 검사합니다.');
$guard->nonce = true;
$confirmAll = $wholeAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'page_all',
    'publication_reference' => $reference, 'preview_page' => '2']));
quizAssert(str_contains($confirmAll->body(), '게시 예정 115개 전체') && str_contains($confirmAll->body(), '2 / 2페이지'), '현재 확인 페이지와 전체 게시 수를 구분합니다.');
quizAssert(! str_contains($confirmAll->body(), 'name="selected_quizzes['), '수천 개 hidden 입력 대신 서버 측 확인 참조만 전송합니다.');
quizAssert(! str_contains($confirmAll->body(), '개념 <퀴즈>') && str_contains($confirmAll->body(), '개념 &lt;퀴즈&gt;'), '전체 확인 화면도 제목을 이스케이프합니다.');
quizSame(400, $wholeAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'enqueue_all',
    'publication_reference' => $reference]))->status(), '명시적 전체 게시 확인 없이는 등록하지 않습니다.');
$queuedResponse = $wholeAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'enqueue_all',
    'publication_reference' => $reference, 'confirm_publish' => '1']));
quizSame(302, $queuedResponse->status(), '게시 등록 후 진행 상황으로 이동합니다.');
quizSame('/oj-console/jobs/77', $queuedResponse->headers()['Location'], '등록된 작업 상세 주소를 제공합니다.');

$tampered = $snapshot;
unset($tampered['targets'][1000]);
$badRef = $bulkVault->store('quiz_bulk_publication', 1, 'quiz_publication', 'test', $tampered);
quizXmlReject(fn () => $bulk->preview(1, $badRef->value()), '목록과 대상이 다른 확인 정보를 거부합니다.');
$expired = $bulkVault->store('quiz_bulk_publication', 1, 'quiz_publication', 'test', $snapshot);
$vaultValues = new ReflectionProperty($bulkVault, 'values');
$values = $vaultValues->getValue($bulkVault);
$values[$expired->value()] = new \CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraft($expired,
    'quiz_bulk_publication', 1, 'quiz_publication', 'test', $snapshot, time() - 100, time() - 1);
$vaultValues->setValue($bulkVault, $values);
quizXmlReject(fn () => $bulk->enqueue(1, $expired->value()), '만료된 확인으로 게시를 등록하지 않습니다.');
$wrongType = $bulkVault->store('quiz_xml_import', 1, 'quiz_publication', 'test', $snapshot);
quizXmlReject(fn () => $bulk->preview(1, $wrongType->value()), '다른 기능의 확인 참조를 재사용하지 않습니다.');

$context = new class implements \CodingPanda\OjPlatform\Modules\Jobs\Contract\JobAccessContext {
    public array $ids = [1000, 1002];
    public string $type = 'quiz_draft_publish';
    public function id(): int { return 77; }
    public function jobType(): string { return $this->type; }
    public function ownerModule(): string { return 'problems'; }
    public function accessPolicyKey(): string { return 'problems.quiz_draft_publish'; }
    public function accessPolicyVersion(): string { return '1'; }
    public function createdByUserId(): int { return 1; }
    public function targetSummary(): array { return ['problem_ids' => $this->ids]; }
};
$jobAccess = new \CodingPanda\OjPlatform\Modules\Problems\Application\ProblemJobAccessRule($permissions, $problemAccess, $quizAccess);
quizSame(true, $jobAccess->canView(1, $context), '관리자는 전체 게시 진행 상황을 확인합니다.');
quizSame(false, $jobAccess->canView(2, $context), '학생에게 관리 작업을 노출하지 않습니다.');
quizSame(false, $jobAccess->canControl(3, $context), '일부 문제만 담당하는 사용자는 전체 작업을 제어하지 않습니다.');
$context->ids = [1000];
quizSame(true, $jobAccess->canControl(3, $context), '담당 범위 안의 작업만 제어할 수 있습니다.');
$context->type = 'quiz_revision_reapply';
quizSame(false, $jobAccess->canView(1, $context), '다른 종류의 작업에 게시 정책을 재사용하지 않습니다.');
$revoked = $bulkVault->store('quiz_bulk_publication', 3, 'quiz_publication', 'test', $snapshot);
quizXmlReject(fn () => $bulk->enqueue(3, $revoked->value()), '등록 직전에 문제별 권한도 다시 확인합니다.');
$emptyRepository = new MemoryQuizRepository();
$emptyBulk = new QuizBulkPublicationService($emptyRepository, new QuizService($emptyRepository, $bulkCatalog, $quizAccess, new QuizGrader()),
    new QuizPublicationService($emptyRepository, $bulkCatalog, $quizAccess, $xmlLock, $xmlErrors, $publicationAudit),
    $quizAccess, $bulkVault, new JobManager($bulkDefinitions, new IdempotencyKeyFactory(), $bulkVault, $bulkQueue));
$empty = $emptyBulk->createPreview(1);
quizSame(0, $empty['ready'], '전체 초안이 없으면 빈 상태를 제공합니다.');
quizXmlReject(fn () => $emptyBulk->enqueue(1, $empty['reference']), '빈 게시 작업은 만들지 않습니다.');

if (isset($dbRepository)) {
    $dbRepository->saveDraft(new ProblemId(1002), quizDefinition('DB 초안'), 1);
    $dbRepository->saveDraft(new ProblemId(1003), quizDefinition('DB 초안 2'), 1);
    $batch = $dbRepository->publicationCandidates(1000, 1);
    quizSame([1002], array_map(fn ($row) => $row->problemId()->value(), $batch), '실제 저장소는 문제 번호 커서와 제한으로 초안을 조회합니다.');
    quizSame([1003], array_map(fn ($row) => $row->problemId()->value(), $dbRepository->publicationCandidates(1002, 100)), '다음 묶음은 중복 없이 이어집니다.');
    quizSame([], $dbRepository->publicationCandidates(9999, 100), '마지막 묶음 이후에는 종료합니다.');
}

echo 'Quiz whole-draft publication checks: ' . ($quizAssertions - $bulkStart) . ' passed.' . PHP_EOL;
if (in_array('--render-all-publish', $argv, true)) {
    echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
        . file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css')
        . '</style><body class="ojp-app"><main style="max-width:1200px;padding:24px 16px;margin:auto">' . $confirmAll->body() . '</main></body></html>';
}
if (in_array('--render-all-publish-first', $argv, true)) {
    $firstConfirmation = $wholeAction->handle(new HttpRequest('POST', '/oj-action', [], ['intent' => 'page_all',
        'publication_reference' => $reference, 'preview_page' => '1']));
    echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
        . file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css')
        . '</style><body class="ojp-app"><main style="max-width:1200px;padding:24px 16px;margin:auto">' . $firstConfirmation->body() . '</main></body></html>';
}
