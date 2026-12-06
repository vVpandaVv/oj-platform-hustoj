<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Problems\Application\{ProblemCategoryService,ProblemEditorService,ProblemEditCommand,ProblemXmlCodec,ProblemXmlMaterializer,ProblemXmlWriter,ProblemXmlPreviewService,ProblemXmlImportService,CodeCompletionTemplatePolicy};
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemCategoryStore;
use CodingPanda\OjPlatform\Modules\Problems\Domain\{ProblemCategory,ProblemCategoryTree,ProblemNumberRanges,ProblemId,CodeEntryMode,ProblemSearch,ProblemXmlItem,ProblemDraft};
use CodingPanda\OjPlatform\Modules\Problems\Presentation\{ProblemCategoryView,ProblemHtml,ProblemRequestFactory};
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress\WordPressProblemCategoryStore;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;

require __DIR__ . '/problems.php';
$initialAssertions = $assertions;

function categoryReject(callable $operation, string $message): void
{
    $rejected = false;
    try { $operation(); } catch (DomainException | InvalidArgumentException $error) { $rejected = true; }
    problemsAssert($rejected, $message);
}

foreach ([1000 => 1999, 1100 => 1199, 1110 => 1119, 1111 => 1111, 10000 => 19999, 2147483647 => 2147483647] as $start => $end) {
    problemsSame($end, (new ProblemCategory($start, '검증'))->end(), '끝 번호는 뒤쪽 0의 자리수로 계산합니다.');
}
foreach ([0, -1000, 2000000000, 2147483648] as $start) {
    categoryReject(fn () => new ProblemCategory($start, '범위'), '잘못되거나 넘치는 범위를 거부합니다.');
}
$rootCategory = new ProblemCategory(1000, '기초');
$childCategory = new ProblemCategory(1100, '출력', 1000);
$tree = new ProblemCategoryTree([$rootCategory, $childCategory]);
problemsSame(1100, $tree->forProblem(1199)?->start(), '경계 끝은 하위 분류입니다.');
problemsSame(1000, $tree->forProblem(1200)?->start(), '하위 끝 다음은 상위 분류입니다.');
problemsSame(null, $tree->forProblem(2000), '범위 밖은 미분류입니다.');
problemsSame([[1000, 1099], [1200, 1999]], $tree->allocationRanges(1000), '상위 직접 배정은 하위 범위를 예약합니다.');
foreach ([
    [$rootCategory, new ProblemCategory(1100, '중복')],
    [$rootCategory, $childCategory, new ProblemCategory(1110, '3단계', 1100)],
    [$rootCategory, new ProblemCategory(2100, '범위 밖', 1000)],
    [$rootCategory, new ProblemCategory(1100, '없는 상위', 2000)],
    [$rootCategory, new ProblemCategory(1000, '중복 시작')],
] as $bad) {
    categoryReject(fn () => new ProblemCategoryTree($bad), '범위 겹침·없는 상위·3단계를 거부합니다.');
}
$ranges = new ProblemNumberRanges($tree->allocationRanges(1000));
problemsSame(1000, $ranges->nextAfter(null)->value(), '빈 카테고리는 시작 번호부터 배정합니다.');
problemsSame(1200, $ranges->nextAfter(1099)->value(), '배정은 하위 예약 구간을 건너뜁니다.');
problemsSame(1902, $ranges->nextAfter(1901)->value(), '빈 번호 재사용 대신 마지막 번호 다음을 배정합니다.');
categoryReject(fn () => $ranges->nextAfter(1999), '카테고리 번호 소진 시 넘겨 배정하지 않습니다.');
foreach ([[], [[0, 9]], [[1000, 999]], [[1100, 1199], [1000, 1099]], [[1000, 1100], [1100, 1200]]] as $bad) {
    categoryReject(fn () => new ProblemNumberRanges($bad), '잘못된 SQL 배정 범위를 거부합니다.');
}

$categoryStore = new class implements ProblemCategoryStore {
    public ProblemCategoryTree $value;
    public int $freshLoads = 0;
    public function __construct() { $this->value = new ProblemCategoryTree(); }
    public function load(bool $fresh = false): ProblemCategoryTree { if ($fresh) { ++$this->freshLoads; } return $this->value; }
    public function save(ProblemCategoryTree $tree): void { $this->value = $tree; }
};
$categoryLock = new MemoryProblemNumberChangeLock();
$categories = new ProblemCategoryService($categoryStore, $access, $categoryLock);
$revision = $categories->tree()->revision();
categoryReject(fn () => $categories->save(1, $rootCategory, $revision, true), '출제 권한만으로 범위를 관리할 수 없습니다.');
$categories->save(99, $rootCategory, $revision, true);
categoryReject(fn () => $categories->save(99, $childCategory, $revision, true), '오래된 수정 화면은 덮어쓰지 않습니다.');
$categories->save(99, $childCategory, $categories->tree()->revision(), true);
categoryReject(fn () => $categories->save(99, $rootCategory, $categories->tree()->revision(), true), '시작 번호 중복 생성은 거부합니다.');
categoryReject(fn () => $categories->delete(99, 1000, $categories->tree()->revision()), '하위가 있으면 상위를 지울 수 없습니다.');
$categories->save(99, new ProblemCategory(1100, '기초 출력', 1000), $categories->tree()->revision(), false);
problemsSame('기초 출력', $categories->tree()->find(1100)?->label(), '이름을 수정할 수 있습니다.');
problemsAssert($categoryStore->freshLoads >= 4, '수정 잠금 안에서 저장 캐시를 새로 읽습니다.');

$categoryGateway = new MemoryProblemGateway();
$categoryMetadata = new MemoryMetadata();
$categoryLinks = new MemoryTopicLinks();
$categoryAssignments = new MemoryAssignments();
$categoryTopics = new MemoryTopics();
$categoryEditor = new ProblemEditorService($categoryGateway, $categoryMetadata, $categoryLinks, $categoryTopics,
    $categoryAssignments, new DirectProblemTransaction(), $access, new CodeCompletionTemplatePolicy(),
    $categoryLock, $judgeLanguages, null, null, $categories);
$makeCommand = static fn (?int $start): ProblemEditCommand => new ProblemEditCommand(
    problemDraft(), null, [], CodeEntryMode::FullCode, null, '', categoryStart: $start
);
$categoryGateway->create(new ProblemId(9000), problemDraft());
problemsSame(1100, $categoryEditor->create(1, $makeCommand(1100))->value(), '전체 최대값이 커도 선택 범위 시작부터 만듭니다.');
problemsSame(1101, $categoryEditor->create(1, $makeCommand(1100))->value(), '같은 범위의 다음 요청은 뒤 번호를 받습니다.');
problemsSame(1000, $categoryEditor->create(1, $makeCommand(1000))->value(), '상위 직접 문제는 하위 문제의 뒤 번호를 빼앗지 않습니다.');
$categoryGateway->create(new ProblemId(1099), problemDraft());
problemsSame(1200, $categoryEditor->create(1, $makeCommand(1000))->value(), '상위 배정은 하위 구간을 건너뛰고 기존 문제를 보존합니다.');
$categoryGateway->create(new ProblemId(1199), problemDraft());
$before = count($categoryGateway->items);
categoryReject(fn () => $categoryEditor->create(1, $makeCommand(1100)), '하위 범위 소진은 저장 전에 거부합니다.');
problemsSame($before, count($categoryGateway->items), '소진 시 문제를 만들지 않습니다.');
categoryReject(fn () => $categoryEditor->create(1, $makeCommand(3000)), '삭제·미등록 카테고리는 거부합니다.');
categoryReject(fn () => $categoryEditor->update(1, new ProblemId(1100), $makeCommand(1000)), '일반 수정으로 문제를 이동하거나 재번호하지 않습니다.');
problemsSame(9001, $categoryEditor->create(1, $makeCommand(null))->value(), '카테고리 미지정은 기존 생성 방식을 유지합니다.');
$categoryLock->active = true;
categoryReject(fn () => $categoryEditor->create(1, $makeCommand(1000)), '번호 변경 중 새 문제를 만들 수 없습니다.');
$categoryLock->active = false;

$codec = new ProblemXmlCodec();
$path = $categories->tree()->pathFor(1100);
$xmlItem = new ProblemXmlItem(0, new ProblemId(1100), problemDraft(), true, null, [], CodeEntryMode::FullCode, null, [], null, $path);
$xmlWithCategories = $codec->encode([$xmlItem], true, false);
$decoded = $codec->decode($xmlWithCategories);
problemsSame([], $decoded->issues(), '선택적 카테고리를 포함한 XML을 읽습니다.');
problemsSame('기초 출력', $decoded->items()[0]->categoryPath()[1]->label(), 'XML 왕복에서 이름과 2단계를 보존합니다.');
problemsSame(1000, $decoded->items()[0]->categoryPath()[1]->parentStart(), 'XML 왕복에서 상위 시작 번호를 보존합니다.');
problemsAssert(! str_contains($codec->encode([$xmlItem], false, false), '<category'), '메타데이터 미포함 내보내기는 기존 형식입니다.');
problemsSame([], $codec->decode('<item><title>기존 XML</title></item>')->items()[0]->categoryPath(), '기존 XML은 카테고리가 없어도 읽습니다.');
$invalidXml = str_replace('parent_start="1000"', 'parent_start="9000"', $xmlWithCategories);
problemsSame(1, count($codec->decode($invalidXml)->issues()), '잘못된 경로를 항목 오류로 표시합니다.');
categoryReject(fn () => $categories->validateXmlPath([new ProblemCategory(1000, '다른 이름')]), 'XML이 기존 설정을 덮어쓰지 않습니다.');
$newPath = [new ProblemCategory(2000, '응용'), new ProblemCategory(2100, '반복', 2000)];
categoryReject(fn () => $categories->importXmlPath(1, $newPath), 'XML 가져오기 권한만으로 새 분류를 추가할 수 없습니다.');
$categoryLock->withExclusiveLock([2100], fn () => $categories->importXmlPath(99, $newPath));
problemsSame(2100, $categories->tree()->forProblem(2100)?->start(), '권한 있는 XML 가져오기는 새 분류만 병합합니다.');
$categories->importXmlPath(1, $newPath);

$files = $fileManager;
$materializer = new ProblemXmlMaterializer($categoryGateway, $categoryMetadata, $categoryLinks, $categoryTopics,
    $files, new CodeCompletionTemplatePolicy(), null, $categories);
$previews = new ProblemXmlPreviewService($categoryGateway, $categoryTopics, $categoryLock, $access,
    $codec, $materializer, new MemoryProblemFormDrafts());
$writer = new ProblemXmlWriter($categoryGateway, $categoryMetadata, $categoryLinks, $categoryAssignments,
    new DirectProblemTransaction(), $files, $materializer, $categories);
$imports = new ProblemXmlImportService($categoryGateway, $categoryLock, $materializer, $previews, $writer);
$import = static function (string $xml, bool $includeMetadata = true) use ($previews, $imports) {
    $temp = tempnam(sys_get_temp_dir(), 'oj-category-');
    try {
        file_put_contents($temp, $xml);
        $preview = $previews->previewUpload(99, 'test.xml', $temp, strlen($xml), '', false, $includeMetadata, false);
        problemsSame(1, $preview->selectableCount(), 'XML 미리보기에서 가져올 문제를 선택할 수 있습니다.');
        return $imports->apply(99, $preview->reference(), [0]);
    } finally { unlink($temp); }
};
$newItem = new ProblemXmlItem(0, null, problemDraft(), true, null, [], CodeEntryMode::FullCode, null, [], null, $newPath);
$result = $import($codec->encode([$newItem], true, false));
problemsSame(1, $result->createdCount(), 'XML 미리보기·적용 흐름을 통해 카테고리 문제를 생성합니다.');
problemsSame(2100, $result->rows()[0]->problemId()?->value(), '번호 없는 카테고리 XML은 선택 범위의 시작 번호를 받습니다.');
$result = $import($codec->encode([$newItem], true, false));
problemsSame(2101, $result->rows()[0]->problemId()?->value(), 'XML 연속 가져오기도 범위 끝에 이어 붙입니다.');
$revisionBeforeLegacy = $categories->tree()->revision();
$result = $import('<item><title>카테고리 없는 문제</title></item>');
problemsSame(1, $result->createdCount(), '카테고리 없는 기존 XML의 실제 적용을 유지합니다.');
problemsSame($revisionBeforeLegacy, $categories->tree()->revision(), '기존 XML은 카테고리 설정을 지우지 않습니다.');
$exported = $materializer->exportItem(new ProblemId(2100), false);
problemsSame(2100, $exported->categoryPath()[1]->start(), '실제 내보내기에서 번호 범위의 경로를 포함합니다.');

$wpStore = new WordPressProblemCategoryStore();
$wpStore->save($categories->tree());
problemsSame($categories->tree()->revision(), $wpStore->load()->revision(), 'WordPress 옵션에서 분류를 복원합니다.');
$view = new ProblemCategoryView($categories, new ProblemHtml($categoryTopics));
problemsSame('기초 / 기초 출력', $view->label(1101), '문제 화면에서 전체 분류 경로를 표시합니다.');
$select = $view->selector('problem_category_start', '카테고리', 1100);
problemsAssert(str_contains($select, 'value="1100" selected') && str_contains($select, '1100~1199'), '선택값과 실제 범위를 표시합니다.');
$where = (new ReflectionClass(\CodingPanda\OjPlatform\Modules\Problems\Infrastructure\Judge\MysqliProblemGateway::class))->getMethod('where');
$gatewayObject = (new ReflectionClass(\CodingPanda\OjPlatform\Modules\Problems\Infrastructure\Judge\MysqliProblemGateway::class))->newInstanceWithoutConstructor();
[$sql, $types, $values] = $where->invoke($gatewayObject, new ProblemSearch(category: $childCategory));
problemsAssert(str_contains($sql, '`problem_id` BETWEEN ? AND ?'), '목록·집계에 인덱스를 사용할 번호 조건을 전달합니다.');
problemsSame([1100, 1199], array_slice($values, -2), '목록과 집계의 범위 끝을 포함합니다.');

$categoryCatalog = new \CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService(
    $categoryGateway, $categoryMetadata, $categoryAssignments, $access, $permissions
);
problemsSame(3, $categoryCatalog->publicCount('', $childCategory), '카테고리 목록의 전체 개수와 범위가 일치합니다.');
problemsSame([1100, 1101, 1199], array_map(static fn ($p) => $p->id()->value(),
    $categoryCatalog->managedPage(99, '', null, 50, 0, null, $childCategory)), '권한 있는 목록에서도 선택 범위만 반환합니다.');
$handlerReflection = new ReflectionClass(\CodingPanda\OjPlatform\Modules\Problems\Presentation\Action\GenerateProblemMetadataActionHandler::class);
$filteredHandler = $handlerReflection->newInstanceWithoutConstructor();
$handlerReflection->getProperty('catalog')->setValue($filteredHandler, $categoryCatalog);
$handlerReflection->getProperty('categories')->setValue($filteredHandler, $categories);
$filteredIds = $handlerReflection->getMethod('filteredProblemIds');
$ids = $filteredIds->invoke($filteredHandler, new HttpRequest('POST', '/oj-action', [], ['category' => '1100']), 99);
problemsSame([1100, 1101, 1199], array_map(static fn ($id) => $id->value(), $ids), '검색 결과 메타데이터 생성은 선택한 카테고리 밖 문제를 포함하지 않습니다.');
categoryReject(fn () => $filteredIds->invoke($filteredHandler, new HttpRequest('POST', '/oj-action', [], ['category' => '3000']), 99), '삭제된 카테고리 필터를 전체 문제로 바꾸지 않습니다.');
for ($id = 1300; $id < 1451; $id++) { $categoryGateway->create(new ProblemId($id), problemDraft()); }
$ids = $filteredIds->invoke($filteredHandler, new HttpRequest('POST', '/oj-action', [], ['category' => '1000']), 99);
problemsSame($categoryCatalog->managedCount(99, '', null, null, $rootCategory), count($ids), '100개를 넘는 카테고리 검색 결과는 페이지 단위로 모두 모읍니다.');

$guard = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard {
    public bool $nonce = true;
    public int $actorId = 99;
    public function verifyNonce(string $actionKey, HttpRequest $request): void {
        if (! $this->nonce) { throw new DomainException('인증 요청을 확인해 주세요.'); }
    }
    public function authenticatedActor(string $actionKey, HttpRequest $request): \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity {
        $this->verifyNonce($actionKey, $request);
        return new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity($this->actorId, 'teacher', 'teacher@example.test', '교사', []);
    }
    public function actor(string $actionKey, HttpRequest $request, string $capability): \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity { return $this->authenticatedActor($actionKey, $request); }
    public function throttle(string $scope, string $identifier, int $limit, int $windowSeconds): void {}
};
$responses = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse {
    public function redirect(string $path, \CodingPanda\OjPlatform\Ui\Message\UiMessage $message, int $userId = 0): \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse {
        return \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::redirect($path);
    }
};
$categoryErrors = new class implements \CodingPanda\OjPlatform\Kernel\Error\ErrorReporter {
    public function report(Throwable $error): void { throw $error; }
};
$categoryAction = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Action\SaveProblemCategoryActionHandler($categories, $guard, $responses, $categoryErrors);
$body = ['operation' => 'create', 'category_start' => '3000', 'category_label' => '새 분류', 'category_revision' => $categories->tree()->revision()];
$guard->nonce = false;
$categoryAction->handle(new HttpRequest('POST', '/oj-action', [], $body));
problemsSame(null, $categories->tree()->find(3000), 'nonce 검사 실패 시 카테고리를 저장하지 않습니다.');
$guard->nonce = true;
$guard->actorId = 1;
$categoryAction->handle(new HttpRequest('POST', '/oj-action', [], $body));
problemsSame(null, $categories->tree()->find(3000), '범위 관리 권한이 없으면 실제 저장 액션도 차단합니다.');
$guard->actorId = 99;
$categoryAction->handle(new HttpRequest('POST', '/oj-action', [], $body));
problemsSame(3999, $categories->tree()->find(3000)?->end(), '권한 있는 저장 액션이 카테고리를 만듭니다.');
$categoryAction->handle(new HttpRequest('POST', '/oj-action', [], [
    'operation' => 'delete', 'category_start' => '3000', 'category_revision' => $categories->tree()->revision()
]));
problemsSame(null, $categories->tree()->find(3000), '삭제 액션은 문제를 지우지 않고 분류만 제거합니다.');

$combined = new ProblemCategory(1100, '통합', 1000, [1200, 1100, 1100]);
problemsSame([1100, 1200], $combined->starts(), '여러 시작 번호는 정렬하고 중복을 제거합니다.');
problemsSame([[1100, 1299]], $combined->ranges(), '인접한 두 기본 구간을 하나로 합칩니다.');
problemsSame([[1100, 1399]], (new ProblemCategory(1100, '세 구간', null, [1100, 1200, 1300]))->ranges(), '세 개 이상의 인접 구간도 함께 통합합니다.');
problemsSame('1100~1299', $combined->rangeLabel(), '합쳐진 구간을 정확히 표시합니다.');
problemsAssert($combined->contains(1100) && $combined->contains(1299) && ! $combined->contains(1300), '통합 범위 양 끝과 초과 번호를 구분합니다.');
$separated = new ProblemCategory(1100, '분리 구간', null, [1100, 1300]);
problemsSame([[1100, 1199], [1300, 1399]], $separated->ranges(), '떨어진 구간 사이의 번호를 임의로 포함하지 않습니다.');
problemsAssert(! $separated->contains(1200), '목록 분류에서 지정하지 않은 중간 구간을 제외합니다.');
problemsSame(1300, (new ProblemNumberRanges($separated->ranges()))->nextAfter(1199)->value(), '번호 배정은 지정하지 않은 구간을 건너뜁니다.');
problemsSame([1100, 1200, 1300], ProblemCategory::parseStarts('1300, 1100, 1200, 1100'), '화면과 XML이 같은 번호 목록을 해석합니다.');
foreach (['', '1100;1200', '1100, -1200', '1100, 2147483648', implode(',', array_fill(0, 101, '1100'))] as $invalidStarts) {
    categoryReject(fn () => ProblemCategory::parseStarts($invalidStarts), '잘못된 번호 목록은 저장 전에 거부합니다.');
}
categoryReject(fn () => new ProblemCategory(1100, '잘못된 기준', null, [1200, 1300]), '기존 분류의 기준 번호를 목록에서 빼지 못합니다.');
categoryReject(fn () => new ProblemCategory(1100, '넘침', null, [1100, 2000000000]), '추가 구간의 끝 번호도 최대값을 검사합니다.');
$separatedParent = new ProblemCategory(1000, '여러 범위 상위', null, [1000, 3000]);
$complexTree = new ProblemCategoryTree([
    $separatedParent,
    new ProblemCategory(1100, '여러 범위 하위', 1000, [1100, 1500]),
    new ProblemCategory(1200, '중간 하위', 1000),
    new ProblemCategory(2000, '별도 상위'),
]);
problemsSame([[1000, 1099], [1300, 1499], [1600, 1999], [3000, 3999]], $complexTree->allocationRanges(1000), '여러 하위 범위가 섞여 있어도 예약 구간을 번호순으로 뺍니다.');
categoryReject(fn () => new ProblemCategoryTree([$separatedParent, new ProblemCategory(2100, '빈 중간 범위', 1000)]), '하위 범위는 상위의 실제 구간에 포함되어야 합니다.');
problemsSame(2, count((new ProblemCategoryTree([$separated, new ProblemCategory(1200, '사이 분류')]))->all()), '빈 중간 구간을 별도 카테고리에서 사용할 수 있습니다.');
categoryReject(fn () => new ProblemCategoryTree([$separated, new ProblemCategory(1300, '실제 겹침')]), '실제로 겹치는 구간은 계속 거부합니다.');
[$multiSql, $multiTypes, $multiValues] = $where->invoke($gatewayObject, new ProblemSearch(category: $separated));
problemsAssert(str_contains($multiSql, ' OR '), '목록·집계 쿼리는 떨어진 구간을 OR로 제한합니다.');
problemsSame([1100, 1199, 1300, 1399], array_slice($multiValues, -4), '조회 쿼리에는 실제 구간만 바인딩합니다.');
$multiItem = new ProblemXmlItem(0, new ProblemId(1288), problemDraft(), true, null, [], CodeEntryMode::FullCode,
    null, [], null, [$rootCategory, $combined]);
$multiXml = $codec->encode([$multiItem], true, false);
problemsAssert(str_contains($multiXml, 'starts="1100,1200"'), 'XML에 선택적인 시작 번호 묶음을 기록합니다.');
$multiDecoded = $codec->decode($multiXml);
problemsSame([], $multiDecoded->issues(), '새 다중 범위 XML을 오류 없이 읽습니다.');
problemsSame([[1100, 1299]], $multiDecoded->items()[0]->categoryPath()[1]->ranges(), 'XML 왕복에서 통합 범위를 유지합니다.');
problemsSame(1, count($codec->decode(str_replace('starts="1100,1200"', 'starts="1200,1300"', $multiXml))->issues()), '기준 번호가 바뀐 XML 묶음은 거부합니다.');
$singleXml = $codec->encode([new ProblemXmlItem(0, new ProblemId(1100), problemDraft(), true, null, [], CodeEntryMode::FullCode,
    null, [], null, [$rootCategory, $childCategory])], true, false);
problemsAssert(! str_contains($singleXml, ' starts='), '기존 단일 범위 XML 형식은 바꾸지 않습니다.');
$wpStore->save(new ProblemCategoryTree([$rootCategory, $combined]));
problemsSame([1100, 1200], $wpStore->load()->find(1100)?->starts(), 'WordPress 저장소가 다중 시작 번호를 보존합니다.');
$GLOBALS['oj_platform_test_options']['oj_platform_problem_categories'] = [$rootCategory->toArray(), $childCategory->toArray()];
problemsSame([1100], $wpStore->load()->find(1100)?->starts(), '이전 단일 범위 저장 자료를 별도 이전 없이 읽습니다.');

$newXmlCategory = new ProblemCategory(5100, 'XML 통합 범위', null, [5100, 5200]);
$newMultiItem = new ProblemXmlItem(0, null, problemDraft(), true, null, [], CodeEntryMode::FullCode,
    null, [], null, [$newXmlCategory]);
$result = $import($codec->encode([$newMultiItem], true, false));
problemsSame(5100, $result->rows()[0]->problemId()?->value(), '실제 XML 가져오기가 통합 카테고리를 만들고 첫 번호를 배정합니다.');
$categoryGateway->create(new ProblemId(5201), problemDraft());
$result = $import($codec->encode([$newMultiItem], true, false));
problemsSame(5202, $result->rows()[0]->problemId()?->value(), '가져온 통합 카테고리의 두 번째 구간에서도 마지막 번호를 이어갑니다.');
problemsSame([5100, 5200], $categories->tree()->find(5100)?->starts(), '가져오기 적용 후 다중 범위 정의가 저장됩니다.');
$categories->delete(99, 5100, $categories->tree()->revision());
$gapXmlCategory = new ProblemCategory(6100, 'XML 떨어진 범위', null, [6100, 6300]);
$gapItem = new ProblemXmlItem(0, null, problemDraft(), true, null, [], CodeEntryMode::FullCode,
    null, [], null, [$gapXmlCategory]);
$categoryGateway->create(new ProblemId(6199), problemDraft());
$result = $import($codec->encode([$gapItem], true, false));
problemsSame(6300, $result->rows()[0]->problemId()?->value(), '실제 XML 번호 배정도 지정하지 않은 중간 구간을 건너뜁니다.');
problemsSame(null, $categories->tree()->forProblem(6200), '가져오기 후에도 중간 구간은 카테고리에 포함되지 않습니다.');
$categories->delete(99, 6100, $categories->tree()->revision());

$allIdsBeforeMerge = array_keys($categoryGateway->items);
$categoryAction->handle(new HttpRequest('POST', '/oj-action', [], [
    'operation' => 'save', 'category_start' => '1100', 'category_starts' => '1100, 1200',
    'category_label' => '기초 출력', 'category_parent' => '1000', 'category_revision' => $categories->tree()->revision(),
]));
problemsSame(1299, $categories->tree()->find(1100)?->end(), '실제 수정 액션에서 여러 범위를 한 분류로 통합합니다.');
problemsSame($allIdsBeforeMerge, array_keys($categoryGateway->items), '통합해도 문제 번호·원문을 변경하지 않습니다.');
$categoryAction->handle(new HttpRequest('POST', '/oj-action', [], [
    'operation' => 'save', 'category_start' => '1100', 'category_label' => '기초 출력', 'category_parent' => '1000',
    'category_revision' => $categories->tree()->revision(),
]));
problemsSame([1100, 1200], $categories->tree()->find(1100)?->starts(), '이전 형식의 이름 수정 요청도 기존 묶음을 지우지 않습니다.');
problemsSame(1201, $categoryEditor->create(1, $makeCommand(1100))->value(), '통합 카테고리의 기존 마지막 문제 뒤에 번호를 배정합니다.');
$categories->save(99, new ProblemCategory(1300, '충돌 확인', 1000), $categories->tree()->revision(), true);
categoryReject(fn () => $categories->save(99, new ProblemCategory(1100, '기초 출력', 1000, [1100, 1200, 1300]),
    $categories->tree()->revision(), false), '다른 분류가 사용하는 구간을 통합할 때는 충돌을 막습니다.');
$categories->delete(99, 1300, $categories->tree()->revision());
$categoryAction->handle(new HttpRequest('POST', '/oj-action', [], [
    'operation' => 'create', 'category_starts' => '4100, 4200', 'category_label' => '새 통합',
    'category_revision' => $categories->tree()->revision(),
]));
problemsSame([[4100, 4299]], $categories->tree()->find(4100)?->ranges(), '추가 액션에서 쉼표 목록만으로 새 통합 분류를 만듭니다.');
$categories->delete(99, 4100, $categories->tree()->revision());
$view = new ProblemCategoryView($categories, new ProblemHtml($categoryTopics));

$accounts = new class implements \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider {
    public int $actor = 99;
    public function current(): \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount {
        return new \CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount(
            new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity($this->actor, 'teacher', 'teacher@example.test', '교사', []), null
        );
    }
};
$pages = new class implements \CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder {
    public function respond(string $title, string $content, string $currentMenu, HttpRequest $request, int $status = 200): \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse {
        return \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse::html($content, $status);
    }
};
$route = new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch(
    new \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteDefinition('console.problems.categories',
        new \CodingPanda\OjPlatform\Kernel\Module\ModuleId('problems'), 'problems', '/oj-console/problems/categories',
        \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteArea::Console, ['GET'],
        \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\AuthenticationRequirement::Authenticated, 'html'), []
);
$categoryPage = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\ProblemCategoriesPageHandler(
    $pages, $accounts, $access, $categories, new ProblemsActionUrls(), new ProblemsActionSecurity(), new ProblemHtml($categoryTopics)
);
$pageResponse = $categoryPage->handle($route, new HttpRequest('GET', '/oj-console/problems/categories'));
problemsSame(200, $pageResponse->status(), '관리자가 실제 카테고리 화면을 열 수 있습니다.');
problemsAssert(str_contains($pageResponse->body(), '1100~1299') && str_contains($pageResponse->body(), 'category_revision'), '관리 화면에 통합 범위와 저장 기준을 제공합니다.');
$accounts->actor = 1;
problemsSame(403, $categoryPage->handle($route, new HttpRequest('GET', '/oj-console/problems/categories'))->status(), '일반 출제자는 분류 설정을 열 수 없습니다.');
$accounts->actor = 99;
$categoryForm = new \CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\ProblemEditForm(
    $categoryTopics, new ProblemsActionUrls(), new ProblemsActionSecurity(), new ProblemHtml($categoryTopics), $judgeLanguages, $view
);
$newForm = $categoryForm->render(null, null, 9002);
problemsAssert(str_contains($newForm, 'name="problem_category_start"') && str_contains($newForm, '저장 시 자동 배정'), '문제 추가는 카테고리를 선택하며 확정 전 번호를 잘못 표시하지 않습니다.');
$editForm = $categoryForm->render($categoryGateway->find(new ProblemId(1100)), $categoryMetadata->find(new ProblemId(1100)), 1100);
problemsAssert(! str_contains($editForm, 'name="problem_category_start"') && str_contains($editForm, '기초 / 기초 출력'), '기존 문제는 번호에 따른 카테고리만 표시합니다.');
$request = new HttpRequest('POST', '/oj-action', [], ['problem_category_start' => '1100'] + $requestBody);
problemsSame(1100, (new ProblemRequestFactory($judgeLanguages))->editCommand($request)->categoryStart(), '선택 카테고리를 서버 저장 명령에 전달합니다.');

if (in_array('--render=categories', $argv, true) || in_array('--render=new', $argv, true) || in_array('--render=edit', $argv, true)) {
    $content = in_array('--render=new', $argv, true) ? $newForm : (in_array('--render=edit', $argv, true) ? $editForm : $pageResponse->body());
    $css = file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css');
    echo '<!doctype html><html lang="ko" data-ojp-scheme="light"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"><style>' . $css . '</style></head>'
        . '<body class="ojp-app"><main style="max-width:1200px;padding:24px 16px;margin:auto">'
        . $content . '</main></body></html>';
}

fwrite(STDOUT, sprintf("Problem categories: %d additional checks passed.\n", $assertions - $initialAssertions));
