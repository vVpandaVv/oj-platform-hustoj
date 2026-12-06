<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Problems\Application\QuizXmlCodec;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizXmlService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\ProblemPlatformDatabase;
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\WordPressQuizRepository;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftReference;

require __DIR__ . '/quizzes.php';
$initialXmlAssertions = $quizAssertions;

function quizXmlReject(callable $operation, string $message): void
{
    try { $operation(); }
    catch (DomainException | InvalidArgumentException $error) {
        quizAssert($error->getMessage() !== '', $message);
        return;
    }
    throw new RuntimeException($message);
}

$codec = new QuizXmlCodec();
$samplePath = $pluginRoot . '/resources/features/quizzes/sample.xml';
$sample = file_get_contents($samplePath);
$decoded = $codec->decode($sample);
quizSame([], $decoded['issues'], '샘플 XML을 오류 없이 읽습니다.');
quizSame(1, count($decoded['items']), '샘플은 퀴즈 한 개입니다.');
$item = $decoded['items'][0];
quizSame(1000, $item->problemId()->value(), '기존 문제 번호에 연결합니다.');
quizSame(3, $item->definition()->questionCount(), '세 문항 유형을 모두 읽습니다.');
quizSame(10.0, $item->definition()->maxScore(), '문항별 배점을 합산합니다.');
quizSame(['range', 'range()'], $item->definition()->questions()[2]->acceptedAnswers(), '단답형 인정 답안을 보존합니다.');
quizSame(2, count(array_filter($item->definition()->questions()[1]->choices(), fn ($choice) => $choice->isCorrect())), '복수 정답을 보존합니다.');
quizSame($item->definition()->contentHash(), $codec->decode($sample)['items'][0]->definition()->contentHash(), '키가 생략되어도 재분석 결과가 결정적입니다.');
$roundtrip = $codec->decode($codec->encode([$item]));
quizSame([], $roundtrip['issues'], '내보낸 XML을 다시 가져올 수 있습니다.');
quizSame($item->definition()->contentHash(), $roundtrip['items'][0]->definition()->contentHash(), '문항·선택지 키와 본문을 왕복 보존합니다.');
quizSame($item->definition()->questions()[2]->acceptedAnswers(), $roundtrip['items'][0]->definition()->questions()[2]->acceptedAnswers(), '정답도 왕복 보존합니다.');
quizXmlReject(fn () => $codec->encode([new \CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlItem(0, new ProblemId(1000), quizDefinition("제어문자\x01"))]), '기존 데이터에 XML 금지 문자가 있어도 잘못된 파일을 내보내지 않습니다.');

foreach (['', '<wrong/>', '<OJquizzes version="2.0"><item/></OJquizzes>', '<OJquizzes/>', '<OJquizzes>',
    '<!DOCTYPE OJquizzes [<!ENTITY test SYSTEM "file:///etc/passwd">]><OJquizzes><item>&test;</item></OJquizzes>',
    '<?xml version="1.0" encoding="ISO-8859-1"?><OJquizzes/>', "<item>\0</item>", "<item>\xff</item>",
    str_repeat('a', QuizXmlCodec::MAX_BYTES + 1), '<OJquizzes>' . str_repeat('<item/>', 51) . '</OJquizzes>',
] as $invalid) { quizXmlReject(fn () => $codec->decode($invalid), '잘못된 XML·외부 엔터티·용량 초과를 거부합니다.'); }

foreach ([
    str_replace('<problem_id>1000</problem_id>', '<problem_id>0</problem_id>', $sample),
    str_replace('<problem_id>1000</problem_id>', '<problem_id>2147483648</problem_id>', $sample),
    str_replace('<problem_id>1000</problem_id>', '', $sample),
    str_replace('<problem_id>1000</problem_id>', '<problem_id>1000</problem_id><problem_id>1000</problem_id>', $sample),
    str_replace('type="single_choice"', 'type="essay"', $sample),
    str_replace('points="2"', 'points="0"', $sample),
    str_replace('points="2"', 'points="2.001"', $sample),
    str_replace('attempt_limit="2"', 'attempt_limit="0"', $sample),
    str_replace('correct="1"', 'correct="maybe"', $sample),
    str_replace('type="single_choice"', 'key="invalid" type="single_choice"', $sample),
    str_replace('<body>12</body>', '<body><p>12</p></body>', $sample),
    str_replace('result_policy="full"', 'result_policy="after_end"', $sample),
    str_replace('result_policy="full"', 'result_policy="after_end" results_available_at="2026-02-30T01:00:00Z"', $sample),
] as $invalidItem) {
    $bad = $codec->decode($invalidItem);
    quizSame(0, count($bad['items']), '잘못된 퀴즈 항목은 저장 대상에서 제외합니다.');
    quizSame(1, count($bad['issues']), '문제 번호·항목 위치와 함께 오류를 표시합니다.');
}
$timed = $codec->decode(str_replace('result_policy="full"', 'result_policy="after_end" results_available_at="2026-11-19T09:00:00Z"', $sample));
quizSame('2026-11-19 09:00:00', $timed['items'][0]->definition()->resultsAvailableAt(), 'XML의 명시적 UTC 시각을 저장 형식으로 변환합니다.');
$labelZero = $codec->decode(str_replace('label="A"', 'label="0"', $sample));
quizSame('0', $labelZero['items'][0]->definition()->questions()[0]->choices()[0]->label(), '숫자 0 선택지 이름도 유지합니다.');
$document = new DOMDocument();
$document->loadXML($sample);
$singleItem = $document->saveXML($document->getElementsByTagName('item')[0]);
quizSame(1, count($codec->decode($singleItem)['items']), '단일 item 문서도 읽습니다.');
$mixed = '<OJquizzes version="1.0"><item><problem_id>1001</problem_id><title>잘못된 퀴즈</title></item>' . $singleItem . '</OJquizzes>';
$mixedDecoded = $codec->decode($mixed);
quizSame(1, $mixedDecoded['items'][0]->index(), '잘못된 앞 항목을 건너뛰어도 XML 원래 위치를 유지합니다.');
quizSame(1001, $mixedDecoded['issues'][0]->problemId(), '실패한 문제 번호를 표시합니다.');

$xmlRepository = new MemoryQuizRepository();
$xmlGateway = new QuizProblemGateway($problem);
$xmlCatalog = new ProblemCatalogService($xmlGateway, new QuizMetadata(), $assignments, $problemAccess, $permissions);
$xmlVault = new QuizJobVault();
$xmlLock = new class implements \CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemNumberChangeLock {
    public bool $active = false;
    public array $locked = [];
    public function withExclusiveLock(array $problemIds, callable $operation): mixed {
        if ($this->active) { throw new DomainException('문제 번호 변경 중입니다.'); }
        $this->locked[] = $problemIds;
        return $operation();
    }
    public function hasActiveChange(): bool { return $this->active; }
    public function isLocked(ProblemId $problemId): bool { return $this->active; }
};
$xmlErrors = new class implements \CodingPanda\OjPlatform\Kernel\Error\ErrorReporter {
    public array $errors = [];
    public function report(Throwable $error): void { $this->errors[] = $error; }
};
$xmlService = new QuizXmlService($codec, $xmlRepository, $xmlCatalog, $quizAccess, $xmlVault, $xmlLock, $xmlErrors);
quizXmlReject(fn () => $xmlService->createPreview(2, $sample), '일반 학습자는 가져오기를 실행할 수 없습니다.');
$preview = $xmlService->createPreview(1, $sample);
quizSame(false, $preview['rows'][0]['blocked'], '관리 권한이 있는 문제의 새 퀴즈를 선택할 수 있습니다.');
quizSame(null, $xmlRepository->draft(new ProblemId(1000)), '미리보기는 초안을 쓰지 않습니다.');
quizXmlReject(fn () => $xmlService->preview(3, $preview['reference']), '다른 교사는 업로드 내용을 열 수 없습니다.');
quizXmlReject(fn () => $xmlService->apply(1, $preview['reference'], []), '빈 선택을 거부합니다.');
quizXmlReject(fn () => $xmlService->apply(1, $preview['reference'], [1]), '미리보기에 없는 항목 선택을 거부합니다.');
$resultReference = $xmlService->apply(1, $preview['reference'], [0, 0]);
$results = $xmlService->result(1, $resultReference);
quizSame(1, count($results), '중복 선택 요청도 한 번만 처리합니다.');
quizSame('saved', $results[0]['status'], '선택 항목을 초안으로 저장합니다.');
quizSame(null, $xmlRepository->published(new ProblemId(1000)), '가져오기는 자동 게시하지 않습니다.');
quizXmlReject(fn () => $xmlService->apply(1, $preview['reference'], [0]), '완료한 미리보기를 재사용하지 않습니다.');
$blocked = $xmlService->createPreview(1, $sample);
quizSame(true, $blocked['rows'][0]['blocked'], '명시적 허용 없이 기존 초안을 덮어쓸 수 없습니다.');
quizSame('failed', $xmlService->result(1, $xmlService->apply(1, $blocked['reference'], [0]))[0]['status'], '차단 항목의 강제 선택도 실패로 표시합니다.');
$missing = $xmlService->createPreview(1, str_replace('<problem_id>1000</problem_id>', '<problem_id>9999</problem_id>', $sample));
quizSame(true, $missing['rows'][0]['blocked'], '존재하지 않는 문제에 퀴즈를 만들지 않습니다.');
$duplicates = $xmlService->createPreview(1, '<OJquizzes>' . $singleItem . $singleItem . '</OJquizzes>', true);
quizSame([true, true], array_column($duplicates['rows'], 'blocked'), '동일 문제 번호가 중복된 파일을 차단합니다.');

$beforeImport = $xmlRepository->publishDraft(new ProblemId(1000), quizDefinition('기존 게시 버전', 2), 1);
$learnerService = new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizService($xmlRepository, $xmlCatalog, $quizAccess, new \CodingPanda\OjPlatform\Modules\Problems\Application\QuizGrader());
$attempt = $learnerService->start(2, new ProblemId(1000), str_repeat('a', 64));
$graded = $learnerService->submit(2, new ProblemId(1000), $attempt->id(), []);
$overwrite = $xmlService->createPreview(1, $sample, true);
$savedReference = $xmlService->apply(1, $overwrite['reference'], [0]);
quizSame('saved', $xmlService->result(1, $savedReference)[0]['status'], '덮어쓰기 허용 후 초안만 교체합니다.');
quizSame($beforeImport->id(), $xmlRepository->published(new ProblemId(1000))->id(), '현재 게시 버전을 유지합니다.');
quizSame('기존 게시 버전', $xmlRepository->published(new ProblemId(1000))->definition()->title(), '게시 내용도 유지합니다.');
quizSame($graded, $xmlRepository->attempt($graded->id()), '기존 응시의 점수·답안·버전 연결을 변경하지 않습니다.');
$latest = $codec->decode($xmlService->export(1, '1000, 1000', 'latest'));
quizSame($item->definition()->title(), $latest['items'][0]->definition()->title(), '초안 우선 내보내기를 지원합니다.');
quizSame('기존 게시 버전', $codec->decode($xmlService->export(1, '1000', 'published'))['items'][0]->definition()->title(), '게시 버전만 내보낼 수 있습니다.');
foreach (['', '1000-1050', '1001-1000', '0', '2147483648', '1000;1001', '1001'] as $selection) {
    quizXmlReject(fn () => $xmlService->export(1, $selection, 'latest'), '잘못된 범위·없는 퀴즈를 거부합니다.');
}
quizXmlReject(fn () => $xmlService->export(2, '1000', 'latest'), '학습자에게 정답이 담긴 XML을 노출하지 않습니다.');
quizXmlReject(fn () => $xmlService->export(1, '1000', 'history'), '지원하지 않는 버전 선택을 거부합니다.');
$stale = $xmlService->createPreview(1, $sample, true);
$xmlRepository->saveDraft(new ProblemId(1000), quizDefinition('다른 교사 수정'), 1);
quizSame(true, $xmlService->preview(1, $stale['reference'])['rows'][0]['blocked'], '미리보기 이후 변경을 화면에 표시합니다.');
quizSame('failed', $xmlService->result(1, $xmlService->apply(1, $stale['reference'], [0]))[0]['status'], '동시 수정된 초안을 덮어쓰지 않습니다.');
$raced = $xmlService->createPreview(1, $sample, true);
$xmlRepository->beforeXmlSave = fn () => $xmlRepository->saveDraft(new ProblemId(1000), quizDefinition('저장 직전 변경'), 1);
quizSame('failed', $xmlService->result(1, $xmlService->apply(1, $raced['reference'], [0]))[0]['status'], '서비스 확인 직후의 수정도 저장소 CAS에서 차단합니다.');
quizSame('저장 직전 변경', $xmlRepository->draft(new ProblemId(1000))->definition()->title(), '동시 요청의 최신 수정이 보존됩니다.');
$providerError = $xmlService->createPreview(1, $sample, true);
$xmlRepository->beforeXmlSave = static function (): void { throw new RuntimeException('SQL secret connection detail'); };
$failure = $xmlService->result(1, $xmlService->apply(1, $providerError['reference'], [0]))[0];
quizSame('failed', $failure['status'], 'DB 오류는 개별 항목 실패로 기록합니다.');
quizAssert(! str_contains($failure['message'], 'secret'), 'DB 내부 내용을 화면에 노출하지 않습니다.');
quizSame(1, count($xmlErrors->errors), '기술 오류는 서버 보고기로 전달합니다.');
$mixedPreview = $xmlService->createPreview(1, $mixed, true);
quizSame('saved', $xmlService->result(1, $xmlService->apply(1, $mixedPreview['reference'], [1]))[0]['status'], '일부 형식 오류가 있어도 정상 항목을 선택해 저장합니다.');
$xmlLock->active = true;
quizXmlReject(fn () => $xmlService->createPreview(1, $sample), '문제 번호 변경 중에는 새 분석을 차단합니다.');
$xmlLock->active = false;
quizAssert($xmlLock->locked !== [], '실제 저장과 내보내기가 번호 변경 잠금에 참여합니다.');
quizXmlReject(fn () => $xmlService->previewUpload(1, 'quiz.txt', $samplePath, strlen($sample), false), '확장자가 다른 파일을 거부합니다.');
quizXmlReject(fn () => $xmlService->previewUpload(1, 'quiz.xml', $samplePath, 1, false), '신고 크기와 실제 크기가 다른 업로드를 거부합니다.');
quizSame(1, count($xmlService->previewUpload(1, 'QUIZ.XML', $samplePath, strlen($sample), true)['rows']), '정상 업로드 파일을 분석합니다.');

$validPreview = $xmlService->createPreview(1, $sample, true);
$valuesProperty = new ReflectionProperty($xmlVault, 'values');
$values = $valuesProperty->getValue($xmlVault);
$originalDraft = $values[$validPreview['reference']];
$tampered = $originalDraft->payload();
$tampered['baselines'][0]['quiz'] = [];
$values[$validPreview['reference']] = new \CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraft(
    $originalDraft->reference(), $originalDraft->draftType(), 1, $originalDraft->targetType(), $originalDraft->targetKey(),
    $tampered, $originalDraft->createdAt(), $originalDraft->expiresAt());
$valuesProperty->setValue($xmlVault, $values);
quizXmlReject(fn () => $xmlService->preview(1, $validPreview['reference']), '손상된 저장 기준 정보를 안전하게 거부합니다.');

$expiredPreview = $xmlService->createPreview(1, $sample, true);
$values = $valuesProperty->getValue($xmlVault);
$originalDraft = $values[$expiredPreview['reference']];
$values[$expiredPreview['reference']] = new \CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraft(
    $originalDraft->reference(), $originalDraft->draftType(), 1, $originalDraft->targetType(), $originalDraft->targetKey(),
    $originalDraft->payload(), time() - 7200, time() - 3600);
$valuesProperty->setValue($xmlVault, $values);
quizXmlReject(fn () => $xmlService->preview(1, $expiredPreview['reference']), '만료된 업로드 자료를 다시 열지 않습니다.');

$guard = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard {
    public bool $nonce = true;
    public int $actorId = 1;
    public array $verified = [];
    public function verifyNonce(string $actionKey, \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request): void {
        $this->verified[] = $actionKey;
        if (! $this->nonce) { throw new DomainException('보안 토큰이 만료되었습니다.'); }
    }
    public function authenticatedActor(string $actionKey, \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request): \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity {
        $this->verifyNonce($actionKey, $request);
        return new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity($this->actorId, 'teacher', 'teacher@example.test', '교사', []);
    }
    public function actor(string $actionKey, \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request, string $capability): \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity { return $this->authenticatedActor($actionKey, $request); }
    public function throttle(string $scope, string $identifier, int $limit, int $windowSeconds): void {}
};
$responses = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse {
    public ?\CodingPanda\OjPlatform\Ui\Message\UiMessage $lastMessage = null;
    public function redirect(string $path, \CodingPanda\OjPlatform\Ui\Message\UiMessage $message, int $userId = 0): HttpResponse {
        $this->lastMessage = $message;
        return HttpResponse::redirect($path);
    }
};
$action = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Action\QuizXmlActionHandler($xmlService, $guard, $responses, $xmlErrors);
$uploadRequest = new HttpRequest('POST', '/oj-action', [], ['operation' => 'preview', 'allow_overwrite' => '1'], [], [
    'quiz_xml_file' => new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\UploadedFile('quiz.xml', $samplePath, strlen($sample), UPLOAD_ERR_OK),
]);
$guard->nonce = false;
quizSame('/oj-console/quizzes/xml', $action->handle($uploadRequest)->headers()['Location'], '잘못된 보안 토큰은 분석 전에 차단합니다.');
$guard->nonce = true;
$guard->actorId = 2;
quizSame('/oj-console/quizzes/xml', $action->handle($uploadRequest)->headers()['Location'], '액션에서도 퀴즈 관리 권한을 검사합니다.');
$guard->actorId = 1;
$redirect = $action->handle($uploadRequest);
parse_str(parse_url($redirect->headers()['Location'], PHP_URL_QUERY), $query);
quizAssert(isset($query['draft']), '실제 업로드 액션이 소유자 미리보기로 이동합니다.');
quizSame('oj_quiz_xml', end($guard->verified), '퀴즈 XML 전용 nonce를 사용합니다.');
$actionApply = $action->handle(new HttpRequest('POST', '/oj-action', [], [
    'operation' => 'apply', 'draft_reference' => $query['draft'], 'selected_indexes' => ['0'],
]));
parse_str(parse_url($actionApply->headers()['Location'], PHP_URL_QUERY), $appliedQuery);
quizSame('saved', $xmlService->result(1, $appliedQuery['result'])[0]['status'], '브라우저의 0번 선택 항목을 실제 저장 액션으로 처리합니다.');
$download = $action->handle(new HttpRequest('POST', '/oj-action', [], ['operation' => 'export', 'problem_selection' => '1000', 'source' => 'latest']));
quizSame('application/xml; charset=UTF-8', $download->headers()['Content-Type'], '내보내기는 XML 다운로드로 응답합니다.');
quizAssert(str_contains($download->headers()['Cache-Control'], 'no-store'), '정답 내보내기를 공개 캐시에 남기지 않습니다.');
quizSame(1, count($codec->decode($download->body())['items']), '다운로드한 실제 XML을 다시 읽을 수 있습니다.');
quizSame('/oj-console/quizzes/xml', $action->handle(new HttpRequest('POST', '/oj-action', [], ['operation' => 'preview']))->headers()['Location'], '업로드 파일 누락을 사용자 오류로 처리합니다.');

// Run the production repository against a SQL adapter; SQLite omits only MySQL row-lock syntax.
if (class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $sql = new class {
        public PDO $pdo;
        public int $insert_id = 0;
        public array $queries = [];
        public function __construct() {
            $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            foreach ([
                'quiz_revisions' => 'problem_id,revision_no,published_slot,status,enabled,config,content_hash,created_by_user_id,published_by_user_id,published_at,created_at,updated_at',
                'quiz_questions' => 'revision_id,question_key,title,body,question_type,correct_answer,grading_rubric,points,sort_order,enabled,created_at,updated_at',
                'quiz_choices' => 'question_id,choice_key,label,body,is_correct,sort_order,enabled,updated_at',
                'quiz_attempt_summaries' => 'problem_id,quiz_revision_id,status',
            ] as $table => $columns) {
                $columns = implode(', ', array_map(fn ($column) => '`' . $column . '` TEXT', explode(',', $columns)));
                $this->pdo->exec('CREATE TABLE `' . $table . '` (id INTEGER PRIMARY KEY AUTOINCREMENT, ' . $columns . ')');
            }
        }
        public function prepare(string $sql, mixed ...$values): string {
            foreach ($values as $value) {
                $replacement = is_int($value) || is_float($value) ? (string) $value : $this->pdo->quote((string) $value);
                $sql = preg_replace_callback('/%[sdf]/', fn () => $replacement, $sql, 1);
            }
            return $sql;
        }
        private function normalize(string $sql): string { return str_replace(' FOR UPDATE', '', $sql); }
        public function get_row(string $sql, string $mode): ?array { $this->queries[] = $sql; return $this->pdo->query($this->normalize($sql))->fetch(PDO::FETCH_ASSOC) ?: null; }
        public function get_results(string $sql, string $mode): array { $this->queries[] = $sql; return $this->pdo->query($this->normalize($sql))->fetchAll(PDO::FETCH_ASSOC); }
        public function query(string $sql): int|false {
            $this->queries[] = $sql;
            if ($sql === 'START TRANSACTION') { return $this->pdo->beginTransaction() ? 0 : false; }
            if ($sql === 'COMMIT') { return $this->pdo->commit() ? 0 : false; }
            if ($sql === 'ROLLBACK') { return $this->pdo->rollBack() ? 0 : false; }
            if (preg_match('/^DELETE c FROM .* = ([0-9]+)$/', $sql, $match)) {
                $sql = 'DELETE FROM quiz_choices WHERE question_id IN (SELECT id FROM quiz_questions WHERE revision_id = ' . $match[1] . ')';
            }
            return $this->pdo->exec($this->normalize($sql));
        }
        public function insert(string $table, array $data, mixed $formats): int {
            $statement = $this->pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($data)) . '`) VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')');
            $statement->execute(array_values($data));
            $this->insert_id = (int) $this->pdo->lastInsertId();
            return 1;
        }
        public function delete(string $table, array $where, mixed $formats): int {
            $statement = $this->pdo->prepare('DELETE FROM `' . $table . '` WHERE `id` = ?');
            $statement->execute([$where['id']]);
            return $statement->rowCount();
        }
    };
    $dbRepository = new WordPressQuizRepository(new ProblemPlatformDatabase($sql));
    $id = new ProblemId(1000);
    $first = $dbRepository->saveImportedDraft($id, $item->definition(), 1, QuizXmlState::capture(null, null));
    quizSame(3, $first->definition()->questionCount(), '실제 저장소가 XML 세 유형을 저장·복원합니다.');
    quizSame(['range', 'range()'], $first->definition()->questions()[2]->acceptedAnswers(), '실제 DB의 단답형 답안이 보존됩니다.');
    $baseline = QuizXmlState::capture($first, null);
    $second = $dbRepository->saveImportedDraft($id, quizDefinition('DB 초안 변경'), 1, $baseline);
    quizSame($first->id(), $second->id(), '기존 초안 번호를 유지해 교체합니다.');
    quizXmlReject(fn () => $dbRepository->saveImportedDraft($id, $item->definition(), 1, $baseline), '실제 저장소가 이전 상태의 재적용을 차단합니다.');
    quizSame('ROLLBACK', end($sql->queries), '상태 불일치 시 트랜잭션을 롤백합니다.');
    quizSame('DB 초안 변경', $dbRepository->draft($id)->definition()->title(), '롤백 후 최신 데이터가 유지됩니다.');
    $shortBaseline = $dbRepository->saveImportedDraft($id, $item->definition(), 1, QuizXmlState::capture($second, null));
    $expected = QuizXmlState::capture($shortBaseline, null);
    $sql->pdo->exec("UPDATE quiz_questions SET correct_answer = '[\"changed\"]' WHERE question_type = 'short_answer'");
    quizXmlReject(fn () => $dbRepository->saveImportedDraft($id, $item->definition(), 1, $expected), '기존 내용 해시에 없는 단답형 답안 변경도 캐시를 비우고 검사합니다.');
    quizAssert(count(array_filter($sql->queries, fn ($query) => str_contains($query, 'FOR UPDATE'))) >= 6, '실제 DB 경로는 비교와 저장 전에 행 잠금을 요청합니다.');
}

$accounts = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider {
    public int $actor = 1;
    public function current(): \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount {
        return new \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount(new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity($this->actor, 'teacher', 'teacher@example.test', '교사', []), null);
    }
};
$pages = new class implements \CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder {
    public function respond(string $title, string $content, string $currentMenu, HttpRequest $request, int $status = 200): HttpResponse { return HttpResponse::html($content, $status); }
};
$urls = new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider {
    public function actionUrl(): string { return '/oj-action'; }
    public function ajaxUrl(): string { return '/oj-ajax'; }
};
$security = new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity {
    public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '"><input type="hidden" name="_wpnonce" value="test-nonce">'; }
    public function verify(string $actionKey, HttpRequest $request): bool { return true; }
};
$topics = new \CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\WordPressProblemTopicDictionary([]);
$page = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\QuizXmlPageHandler($pages, $accounts, $xmlService, $urls, $security,
    new \CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml($topics), $samplePath);
$route = new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch(
    new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition('console.quizzes.xml', new \CodingPanda\OjPlatform\Kernel\Module\ModuleId('problems'),
        'problems', '/oj-console/quizzes/xml', \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteArea::Console, ['GET'],
        \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\AuthenticationRequirement::Authenticated, 'html'), []);
$baseResponse = $page->handle($route, new HttpRequest('GET', '/oj-console/quizzes/xml'));
quizSame(200, $baseResponse->status(), '관리자가 XML 화면을 엽니다.');
quizAssert(str_contains($baseResponse->body(), 'multipart/form-data') && str_contains($baseResponse->body(), '_wpnonce'), '업로드 형식과 CSRF 토큰을 제공합니다.');
$previewForPage = $xmlService->createPreview(1, $mixed, true);
$previewResponse = $page->handle($route, new HttpRequest('GET', '/oj-console/quizzes/xml', ['draft' => $previewForPage['reference']]));
quizAssert(str_contains($previewResponse->body(), '1001') && str_contains($previewResponse->body(), 'selected_indexes[]'), '오류 번호와 정상 선택 항목을 함께 표시합니다.');
$resultResponse = $page->handle($route, new HttpRequest('GET', '/oj-console/quizzes/xml', ['result' => $savedReference]));
quizAssert(str_contains($resultResponse->body(), '/oj-console/quizzes/1000/edit'), '저장 직후 초안 편집으로 이동할 수 있습니다.');
$sampleResponse = $page->handle($route, new HttpRequest('GET', '/oj-console/quizzes/xml', ['sample' => '1']));
quizSame($sample, $sampleResponse->body(), '검증된 샘플을 내려받습니다.');
quizSame('private, no-store', $sampleResponse->headers()['Cache-Control'], '정답이 포함된 다운로드를 공개 캐시에 보관하지 않습니다.');
$accounts->actor = 2;
quizSame(403, $page->handle($route, new HttpRequest('GET', '/oj-console/quizzes/xml', ['sample' => '1']))->status(), '샘플 다운로드도 관리자 권한을 확인합니다.');
$accounts->actor = 1;

foreach (['base' => $baseResponse, 'preview' => $previewResponse, 'result' => $resultResponse] as $screen => $response) {
    if (in_array('--render=' . $screen, $argv, true)) {
        $css = file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css');
        echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
            . $css . '</style></head><body class="ojp-app"><main style="max-width:1200px;padding:24px 16px;margin:auto">' . $response->body() . '</main></body></html>';
    }
}
fwrite(STDOUT, sprintf("Quiz XML: %d additional checks passed.\n", $quizAssertions - $initialXmlAssertions));
