<?php

declare(strict_types=1);

// D-013 follow-up: problems added to classes and contests follow the sharing
// scope (legacy links stay), and shared problem books and quiz bank questions
// can be copied into the viewer's own material.

use CodingPanda\OjPlatform\Kernel\Integration\Learning\PlatformMaterialSharing;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ContentSharingRepository;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ContentSharingPanel;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassSaveCommand;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassStaffPolicy;
use CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\WordPressClassRepository;
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestService;
use CodingPanda\OjPlatform\Modules\Problems\Application\PlatformContentShares;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemAccessPolicy;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemBookService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCatalogService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemCodePolicyService;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemContextAccessRegistry;
use CodingPanda\OjPlatform\Modules\Problems\Application\ProblemSubmissionProvider;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizBankService;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizKeyFactory;
use CodingPanda\OjPlatform\Modules\Problems\Application\QuizService;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ContextProblemLinking;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAiAvailability;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemAssignmentRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemBookRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemGateway;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemMetadataRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemShareRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizBankRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\CollaboratorRole;
use CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemAssignment;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemBook;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemBookVisibility;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemDraft;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemMetadata;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemSearch;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemShare;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemStatistics;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemVisibility;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizBankQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizChoice;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizQuestion;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\ProblemBookAdminPageHandler;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\Console\QuizBankEditPageHandler;
use CodingPanda\OjPlatform\Modules\Problems\Presentation\ProblemHtml;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Selection\ChoiceProvider;

require_once dirname(__DIR__) . '/Fixtures/d013-learning-scope.php';

final class FollowupAssignments implements ProblemAssignmentRepository
{
    /** @param array<int, int> $owners */
    public function __construct(public array $owners = [])
    {
    }

    public function find(ProblemId $problemId): ProblemAssignment { return new ProblemAssignment($problemId, $this->owners[$problemId->value()] ?? null, []); }
    public function assignOwner(ProblemId $problemId, int $ownerUserId, int $actorUserId): void { $this->owners[$problemId->value()] = $ownerUserId; }
    public function grant(ProblemId $problemId, int $userId, CollaboratorRole $role, int $actorUserId): void {}
    public function revoke(ProblemId $problemId, int $userId): void {}
    public function problemIdsForUser(int $userId): array
    {
        return array_values(array_keys(array_filter($this->owners, static fn (int $owner): bool => $owner === $userId)));
    }
}

final class FollowupShares implements ProblemShareRepository
{
    /** @param array<int, ProblemShare> $rows */
    public function __construct(public array $rows = [])
    {
    }

    public function find(ProblemId $problemId): ProblemShare { return $this->rows[$problemId->value()] ?? ProblemShare::legacy($problemId); }
    public function findMany(array $problemIds): array
    {
        $found = [];
        foreach ($problemIds as $id) {
            $found[$id] = $this->find(new ProblemId($id));
        }

        return $found;
    }
    public function save(ProblemId $problemId, ?int $storedSchoolId, string $scope, bool $published, int $actorUserId): void {}
    public function setPublished(ProblemId $problemId, bool $published): void {}
    public function publishedHiddenIds(): array { return []; }
    public function visiblePublishedHiddenIds(int $userId, array $memberSchoolKeys, array $managedSchoolKeys): array { return []; }
    public function idsOutsideSchools(array $schoolKeys): array { return []; }
    public function idsInSchools(array $schoolKeys): array { return []; }
}

/** Problems with their effective (platform) publish state, as ScopedProblemGateway returns them. */
final class FollowupProblems implements ProblemGateway
{
    /** @param array<int, JudgeProblem> $items */
    public function __construct(public array $items = [])
    {
    }

    public function search(ProblemSearch $search): array { return array_values($this->items); }
    public function count(ProblemSearch $search): int { return count($this->items); }
    public function find(ProblemId $problemId): ?JudgeProblem { return $this->items[$problemId->value()] ?? null; }
    public function findMany(array $problemIds): array
    {
        return array_values(array_filter(array_map(fn (ProblemId $id): ?JudgeProblem => $this->find($id), $problemIds)));
    }
    public function nextId(): ProblemId { return new ProblemId(9999); }
    public function createNext(ProblemDraft $draft): ProblemId { throw new LogicException(); }
    public function create(ProblemId $problemId, ProblemDraft $draft): void {}
    public function update(ProblemId $problemId, ProblemDraft $draft): void {}
    public function archive(ProblemId $problemId, bool $archived): void {}
    public function statistics(ProblemId $problemId): ProblemStatistics { return new ProblemStatistics($problemId, 0, 0, []); }
    public function ranking(ProblemId $problemId, int $limit = 100): array { return []; }
    public function availableColumns(): array { return []; }
}

final class FollowupNoMetadata implements ProblemMetadataRepository
{
    public function find(ProblemId $problemId): ?ProblemMetadata { return null; }
    public function findMany(array $problemIds): array { return []; }
    public function save(ProblemMetadata $metadata): void {}
    public function move(ProblemId $from, ProblemId $to): void {}
}

final class FollowupClock implements Clock
{
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-11-25 09:00:00'); }
}

final class FollowupNoGroups implements ChoiceProvider
{
    public function isAvailable(): bool { return false; }
    public function choicesFor(int $userId, array $includedIds = []): array { return []; }
}

function followupProblem(int $id, ProblemVisibility $visibility): JudgeProblem
{
    return new JudgeProblem(new ProblemId($id), '문제 ' . $id, '', '', '', '', '', '', '', 1, 128, false, $visibility, 0, 0, '', '', '', '', null);
}

/** Runs a private method (or initialises a readonly property) inside the object's class scope. */
function followupInScope(object $target, Closure $action): mixed
{
    return Closure::bind($action, $target, $target::class)();
}

// People. School 5: teachers 11 and 16, student 30. School 6: teacher 20.
// Teacher 15 belongs to schools 5 and 6. Default school: teacher 50.
$schools = new D013Schools([11 => [5], 16 => [5], 30 => [5], 20 => [6], 15 => [5, 6]], [], []);
$permissions = new D013Authorization([
    11 => ['oj_create_problems', 'oj_create_classes', 'oj_manage_problem_books', 'oj_manage_quizzes'],
    15 => ['oj_create_classes', 'oj_create_contests'],
    16 => ['oj_manage_problem_books', 'oj_manage_quizzes'],
    20 => ['oj_create_classes', 'oj_manage_problem_books', 'oj_manage_quizzes'],
    30 => [],
    50 => ['oj_create_classes', 'oj_view_hidden_problems'],
]);
$ai = new class implements ProblemAiAvailability {
    public function isAvailable(string $taskType): bool { return false; }
};

// 1000 legacy published (사이트 공개), 1001 legacy hidden (default school, owner 50),
// 1002/1003/1004 school 5 학교 내부/나만/사이트 공개 (owner 11), 1005 school 6 학교 내부 (owner 20).
$problems = new FollowupProblems();
foreach ([1000, 1002, 1003, 1004, 1005] as $id) {
    $problems->items[$id] = followupProblem($id, ProblemVisibility::Published);
}
$problems->items[1001] = followupProblem(1001, ProblemVisibility::Archived);
$assignments = new FollowupAssignments([1001 => 50, 1002 => 11, 1003 => 11, 1004 => 11, 1005 => 20]);
$shares = new FollowupShares([
    1002 => new ProblemShare(new ProblemId(1002), 5, ProblemShare::SCHOOL, true),
    1003 => new ProblemShare(new ProblemId(1003), 5, ProblemShare::PRIVATE, true),
    1004 => new ProblemShare(new ProblemId(1004), 5, ProblemShare::SITE, true),
    1005 => new ProblemShare(new ProblemId(1005), 6, ProblemShare::SCHOOL, true),
]);
$access = new ProblemAccessPolicy($permissions, $assignments, $ai, new ProblemContextAccessRegistry(), $schools, $shares);
$canLink = static fn (int $user, int $id, int $school): bool =>
    $access->canLinkInSchool($user, new ProblemId($id), $problems->items[$id]->visibility(), $school);

d013Check($canLink(11, 1002, 5) && $canLink(11, 1003, 5) && $canLink(16, 1002, 5), '같은 학교의 학교 내부 문제와 내 나만 문제는 수업에 추가할 수 있습니다.');
d013Check(! $canLink(16, 1003, 5), '볼 수 없는 남의 나만 문제는 추가할 수 없습니다.');
d013Check($canLink(20, 1004, 6) && $canLink(20, 1000, 6), '사이트 공개 문제는 어느 학교 수업에도 추가할 수 있습니다.');
d013Check(! $canLink(20, 1002, 6), '다른 학교의 학교 내부 문제는 볼 수 없어 추가할 수 없습니다.');
d013Check($canLink(15, 1005, 6) && ! $canLink(15, 1005, 5),
    '두 학교 교사도 학교 내부 문제는 그 문제의 학교 수업에만 추가합니다.');
d013Check(! $canLink(11, 1002, 6), '소유자라도 학교 내부 문제를 다른 학교 수업에 넣을 수 없습니다.');
d013Check($canLink(50, 1001, 0) && ! $canLink(11, 1001, 5), '기본 학교의 옛 숨김 문제는 예전처럼 소유자와 숨김 문제 권한자만 추가합니다.');

$catalog = new ProblemCatalogService($problems, new FollowupNoMetadata(), $assignments, $access, $permissions);
$codePolicies = (new ReflectionClass(ProblemCodePolicyService::class))->newInstanceWithoutConstructor();
$provider = new ProblemSubmissionProvider($catalog, $codePolicies);
d013Check($provider instanceof ContextProblemLinking, '문제 제공자는 수업·대회 추가 규칙을 제공합니다.');
d013Check($provider->linkableProblemIds(15, [1002, 1005, 1004, 0, -3, 1002], 5) === [1002, 1004],
    '추가 가능한 문제 번호만 돌려주고 잘못된 번호는 무시합니다.');

// A default-school-only site: the same rules as before phase 5.
$single = new D013Schools([], [], []);
$singleAccess = new ProblemAccessPolicy($permissions, $assignments, $ai, new ProblemContextAccessRegistry(), $single, new FollowupShares());
foreach ([[50, 1001, true], [11, 1001, false], [16, 1000, true], [16, 1003, true]] as [$user, $id, $expected]) {
    $visibility = $problems->items[$id]->visibility();
    d013Check(
        $singleAccess->canLinkInSchool($user, new ProblemId($id), $visibility, 0) === $singleAccess->canView($user, new ProblemId($id), $visibility)
            && $singleAccess->canView($user, new ProblemId($id), $visibility) === $expected,
        '기본 학교만 쓰는 사이트에서는 추가 규칙이 열람 규칙과 같습니다: ' . $id
    );
}
$plain = new ProblemAccessPolicy($permissions, $assignments, $ai, new ProblemContextAccessRegistry());
d013Check($plain->canLinkInSchool(20, new ProblemId(1002), ProblemVisibility::Published, 6), '학교 범위가 연결되지 않으면 예전 규칙을 씁니다.');

// Classes: only newly added problems are checked; legacy links stay.
$pdo = d013Pdo();
$pdo->exec("INSERT INTO classes (id, name, slug, description, visibility, owner_user_id, school_id) VALUES (301, '5학교 수업', 'class-five', '', 'private', 11, 5)");
// A link saved before scopes: school 6's 학교 내부 problem inside a school 5 class.
$pdo->exec("INSERT INTO class_problem_links (class_id, problem_id, sort_order, is_visible) VALUES (301, 1005, 0, 1)");
$classRepository = new WordPressClassRepository(new D013Database($pdo), new FollowupClock());
$classes = new ClassService(
    $classRepository,
    new ClassStaffPolicy($classRepository, $permissions, $schools),
    new D013Users([11 => 't11', 15 => 't15', 16 => 't16', 20 => 't20', 50 => 't50']),
    $provider,
    new D013Submissions(),
    new FollowupNoGroups(),
    new FollowupClock()
);
$classCommand = static fn (int $id, string $slug, array $problemIds, ?int $school = null): ClassSaveCommand =>
    new ClassSaveCommand($id, '수업 ' . $slug, $slug, '', 'private', 'private', true, null, null, null, null, [], [], $problemIds, [], false, $school);
$linked = static fn (int $classId): array => array_map(static fn ($problem): int => $problem->problemId(), $classRepository->problems($classId));

$classes->save(11, $classCommand(301, 'class-five', [1005, 1002, 1003]));
d013Check($linked(301) === [1005, 1002, 1003], '이미 연결된 옛 문제는 그대로 두고 새 문제를 추가합니다.');
d013Fails(static fn () => $classes->save(11, $classCommand(301, 'class-five', [1005, 1002, 1003, 1001])),
    '연결할 권한이 없는 문제 번호: 1001', '볼 수 없는 문제는 수업에 추가할 수 없습니다.');
d013Fails(static fn () => $classes->save(15, $classCommand(0, 'class-both', [1005], 5)),
    '다른 학교의 학교 내부·나만 문제는 이 수업에 추가할 수 없습니다: 1005', '다른 학교 수업에 학교 내부 문제를 넣을 수 없습니다.');
$classSix = $classes->save(15, $classCommand(0, 'class-six', [1005, 1004], 6));
d013Check($linked($classSix) === [1005, 1004], '문제의 학교 수업에는 추가할 수 있습니다.');
$classes->save(11, $classCommand(301, 'class-five', [1002]));
d013Check($linked(301) === [1002], '옛 연결 문제를 빼는 것은 언제나 됩니다.');
d013Fails(static fn () => $classes->save(11, $classCommand(301, 'class-five', [1002, 1005])),
    '연결할 권한이 없는 문제 번호: 1005', '한 번 뺀 옛 연결 문제를 다시 넣을 때는 새 규칙을 따릅니다.');

// Contests: the same check (run inside the service with only the problem provider).
$contests = (new ReflectionClass(ContestService::class))->newInstanceWithoutConstructor();
followupInScope($contests, function () use ($provider): void {
    $this->problems = $provider;
});
$validateContest = static fn (int $actor, array $ids, array $current, int $school): mixed => followupInScope(
    $contests,
    function () use ($actor, $ids, $current, $school): void {
        $this->validateProblemSelection($actor, $ids, $current, $school);
    }
);
$validateContest(15, [1005, 1004], [], 6);
$validateContest(15, [1005, 1002], [1005], 5);
d013Fails(static fn () => $validateContest(15, [1005, 1002], [], 5), '이 대회에 추가할 수 없습니다: 1005', '대회에도 다른 학교의 학교 내부 문제를 새로 넣을 수 없습니다.');
d013Fails(static fn () => $validateContest(20, [1003], [], 6), '연결할 권한이 없는 문제 번호: 1003', '볼 수 없는 문제는 대회에 넣을 수 없습니다.');

// Copy: shared materials.
$contentRepo = new class implements ContentSharingRepository {
    public array $shares = [];
    public array $editors = [];
    private function key(string $o, string $t, int $i): string { return "$o|$t|$i"; }
    public function find(string $owner, string $itemType, int $itemId): ?ContentShare { return $this->shares[$this->key($owner, $itemType, $itemId)] ?? null; }
    public function save(ContentShare $share): void { $this->shares[$this->key($share->owner(), $share->itemType(), $share->itemId())] = $share; }
    public function delete(string $owner, string $itemType, int $itemId): void { unset($this->shares[$this->key($owner, $itemType, $itemId)]); }
    public function editors(string $owner, string $itemType, int $itemId): array { return array_values($this->editors[$this->key($owner, $itemType, $itemId)] ?? []); }
    public function addEditor(string $owner, string $itemType, int $itemId, int $userId, int $grantedBy): void { $this->editors[$this->key($owner, $itemType, $itemId)][$userId] = $userId; }
    public function removeEditor(string $owner, string $itemType, int $itemId, int $userId): void { unset($this->editors[$this->key($owner, $itemType, $itemId)][$userId]); }
    public function visibleItemIds(string $owner, string $itemType, int $userId, array $schoolKeys, int $limit, int $offset): array { return []; }
    public function createdBy(int $userId, int $schoolKey, ?string $owner = null): array { return []; }
};
$contentSharing = new ContentSharingService($contentRepo, $schools);
$panel = (new ReflectionClass(ContentSharingPanel::class))->newInstanceWithoutConstructor();
$platformShares = new PlatformContentShares(new PlatformMaterialSharing($contentSharing, $panel, $schools));

$bookRepo = new class implements ProblemBookRepository {
    /** @var array<int, ProblemBook> */
    public array $books = [];
    public function publicBooks(): array { return array_values($this->books); }
    public function managedBooks(): array { return array_values($this->books); }
    public function find(int $bookId): ?ProblemBook { return $this->books[$bookId] ?? null; }
    public function save(?int $bookId, ?int $parentId, string $name, string $slug, string $description, ProblemBookVisibility $visibility, int $sortOrder, array $problemIds, int $actorUserId): ProblemBook
    {
        $id = $bookId ?? (max(array_merge([0], array_keys($this->books))) + 1);
        $creator = isset($this->books[$id]) ? $this->books[$id]->createdByUserId() : $actorUserId;

        return $this->books[$id] = new ProblemBook($id, $parentId, $name, $slug, $description, $visibility, $sortOrder, $creator, '', '', $problemIds);
    }
    public function delete(int $bookId): void { unset($this->books[$bookId]); }
    public function personalItems(int $userId): array { return []; }
    public function hasPersonalItem(int $userId, ProblemId $problemId): bool { return false; }
    public function addPersonalItem(int $userId, ProblemId $problemId, string $note): void {}
    public function removePersonalItem(int $userId, ProblemId $problemId): void {}
};
$books = new ProblemBookService($bookRepo, $catalog, $permissions, $platformShares);
$source = $books->save(11, null, null, '5학교 기초', 'basic-five', '설명', ProblemBookVisibility::Members, 3, [1003, 1002, 1004]);
d013Check(! $books->canEditBook(16, $source) && $books->managedView(16, $source->id())['can_edit'] === false, '다른 교사에게 학교 내부 문제집은 보기 전용입니다.');
$copied = $books->copy(16, $source->id());
$copy = $copied['book'];
$copyShare = $contentSharing->find('platform', 'problem_book', $copy->id());
d013Check($copy->id() !== $source->id() && $copy->createdByUserId() === 16 && $books->canEditBook(16, $copy), '복제본은 복제한 교사의 문제집이고 바로 고칠 수 있습니다.');
d013Check($copy->name() === '5학교 기초 (복사본)' && $copy->description() === '설명' && $copy->parentId() === null
    && $copy->visibility() === ProblemBookVisibility::Private && $copy->sortOrder() === 3, '복제본은 이름에 (복사본)을 붙이고 게시하지 않은 상태로 만듭니다.');
d013Check(preg_match('/^basic-five-copy-[0-9a-f]{8}$/', $copy->slug()) === 1, '복제본 주소 키는 원본 키에 고유한 꼬리를 붙입니다.');
d013Check(array_map(static fn (ProblemId $id): int => $id->value(), $copy->problemIds()) === [1002, 1004] && $copied['skipped'] === 1,
    '문제 목록을 복제하고 복제하는 교사가 볼 수 없는 문제는 뺍니다.');
d013Check($copyShare !== null && $copyShare->scope() === ContentShare::SCHOOL && $copyShare->schoolKey() === 5 && $copyShare->creatorUserId() === 16,
    '복제본은 복제한 교사의 학교, 학교 내부로 공유 범위에 등록합니다.');
d013Check(array_map(static fn (ProblemId $id): int => $id->value(), $bookRepo->books[$source->id()]->problemIds()) === [1003, 1002, 1004]
    && $books->canEditBook(11, $bookRepo->books[$source->id()]), '원본 문제집은 그대로입니다.');
d013Fails(static fn () => $books->copy(20, $source->id()), '복제할 문제집을 찾을 수 없습니다', '볼 수 없는 문제집은 복제할 수 없습니다.');
d013Fails(static fn () => $books->copy(30, $source->id()), '권한', '문제집 관리 권한이 없으면 복제할 수 없습니다.');
d013Check(ProblemBookService::copyName(str_repeat('가', 70), 191) === str_repeat('가', 59) . ' (복사본)'
    && strlen(ProblemBookService::copyName(str_repeat('가', 70), 191)) <= 191, '긴 이름은 글자를 자르지 않고 줄여서 (복사본)을 붙입니다.');

$bankRepo = new class implements QuizBankRepository {
    /** @var array<int, QuizBankQuestion> */
    public array $items = [];
    public function find(int $id): ?QuizBankQuestion { return $this->items[$id] ?? null; }
    public function search(string $keyword): array { return array_values($this->items); }
    public function save(?int $id, QuizQuestion $question, int $actorUserId): QuizBankQuestion
    {
        $id ??= max(array_merge([0], array_keys($this->items))) + 1;
        $creator = isset($this->items[$id]) ? $this->items[$id]->createdByUserId() : $actorUserId;

        return $this->items[$id] = new QuizBankQuestion($id, $question, $creator, '');
    }
    public function delete(int $id): void { unset($this->items[$id]); }
    public function usageCount(int $id): int { return 0; }
};
$keys = new QuizKeyFactory();
$question = new QuizQuestion(0, $keys->uuid(), '반복문 문항', '출력은?', 'single_choice', '해설', 2.0, 4, true, [
    new QuizChoice(0, $keys->uuid(), 'A', '1', false, 1),
    new QuizChoice(0, $keys->uuid(), 'B', '2', true, 2),
]);
$bank = new QuizBankService($bankRepo, $permissions, (new ReflectionClass(QuizService::class))->newInstanceWithoutConstructor(), $keys, $platformShares);
$original = $bank->save(11, null, $question);
d013Check(! $bank->canEdit(16, $original), '다른 교사에게 학교 내부 문항은 보기 전용입니다.');
$questionCopy = $bank->copy(16, $original->id());
$copied = $questionCopy->question();
d013Check($questionCopy->id() !== $original->id() && $questionCopy->createdByUserId() === 16 && $bank->canEdit(16, $questionCopy),
    '복제한 문항은 복제한 교사가 고칠 수 있습니다.');
d013Check($copied->title() === '반복문 문항 (복사본)' && $copied->body() === '출력은?' && $copied->explanation() === '해설'
    && $copied->points() === 2.0 && $copied->type() === 'single_choice', '문항 내용을 그대로 복제합니다.');
d013Check(array_map(static fn (QuizChoice $choice): array => [$choice->label(), $choice->body(), $choice->isCorrect()], $copied->choices())
    === [['A', '1', false], ['B', '2', true]], '선택지와 정답도 복제합니다.');
d013Check($copied->key() !== $question->key() && $copied->choices()[0]->key() !== $question->choices()[0]->key(), '복제본은 새 문항·선택지 키를 씁니다.');
d013Check($contentSharing->find('platform', 'quiz_bank_question', $questionCopy->id())?->scope() === ContentShare::SCHOOL
    && $contentSharing->find('platform', 'quiz_bank_question', $questionCopy->id())?->schoolKey() === 5, '복제한 문항은 학교 내부로 등록합니다.');
d013Check($bankRepo->items[$original->id()]->question()->title() === '반복문 문항', '원본 문항은 그대로입니다.');
d013Fails(static fn () => $bank->copy(20, $original->id()), '찾을 수 없습니다', '볼 수 없는 문항은 복제할 수 없습니다.');
d013Fails(static fn () => $bank->copy(30, $original->id()), '권한', '퀴즈 관리 권한이 없으면 복제할 수 없습니다.');

// The read-only screens offer the copy button.
$urls = new class implements ActionUrlProvider {
    public function actionUrl(): string { return '/wp-admin/admin-post.php'; }
    public function ajaxUrl(): string { return '/wp-admin/admin-ajax.php'; }
};
$security = new class implements ActionSecurity {
    public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '">'; }
    public function verify(string $actionKey, HttpRequest $request): bool { return true; }
};
$bookPage = (new ReflectionClass(ProblemBookAdminPageHandler::class))->newInstanceWithoutConstructor();
$html = (new ReflectionClass(ProblemHtml::class))->newInstanceWithoutConstructor();
$readOnly = followupInScope($bookPage, function () use ($urls, $security, $html, $source): string {
    $this->actionUrls = $urls;
    $this->security = $security;
    $this->html = $html;

    return $this->readOnly($source);
});
d013Check(str_contains($readOnly, 'value="oj_problem_book_copy"') && str_contains($readOnly, 'name="book_id" value="' . $source->id() . '"')
    && str_contains($readOnly, '복제해서 내 문제집으로'), '보기 전용 문제집 화면에 복제 버튼이 있습니다.');
$bankPage = (new ReflectionClass(QuizBankEditPageHandler::class))->newInstanceWithoutConstructor();
$copyForm = followupInScope($bankPage, function () use ($urls, $security, $original): string {
    $this->actionUrls = $urls;
    $this->security = $security;

    return $this->copyForm($original->id());
});
d013Check(str_contains($copyForm, 'value="oj_quiz_bank_copy"') && str_contains($copyForm, 'name="bank_id" value="' . $original->id() . '"')
    && str_contains($copyForm, '복제해서 내 문항으로'), '보기 전용 문항 화면에 복제 버튼이 있습니다.');

echo "D-013 후속(수업·대회 문제 범위, 자료 복제) 검사 통과: {$d013Checks}개 확인\n";
