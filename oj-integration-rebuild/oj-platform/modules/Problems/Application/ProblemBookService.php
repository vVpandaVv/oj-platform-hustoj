<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemBookRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\JudgeProblem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\PersonalProblemBookItem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemBook;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemBookVisibility;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\SharedMaterial;
use DomainException;

/**
 * Public problem books.
 *
 * D-013 phase 5 mapping: the book's own visibility stays the publish switch
 * (members = listed on the 문제집 page, private = kept in the console only).
 * The content-sharing scope decides who sees the book at all: 사이트 공개
 * everyone, 학교 내부 the book's school, 나만 the creator and co-editors.
 * Only the creator and co-editors edit or delete it. Legacy books without a
 * share row count as 사이트 공개 when members and 나만 when private.
 */
final class ProblemBookService
{
    public function __construct(
        private readonly ProblemBookRepository $books,
        private readonly ProblemCatalogService $catalog,
        private readonly Authorization $permissions,
        private readonly ?PlatformContentShares $shares = null
    ) {
    }

    /** The book's sharing state (derived for legacy books); null when sharing is not wired. */
    public function shareOf(ProblemBook $book): ?SharedMaterial
    {
        return $this->shares?->shareOf(
            PlatformContentShares::PROBLEM_BOOK,
            $book->id(),
            $book->createdByUserId(),
            $this->legacyScope($book)
        );
    }

    public function canEditBook(int $userId, ProblemBook $book): bool
    {
        $share = $this->shareOf($book);
        if ($share === null || $this->shares === null) {
            return $this->permissions->can($userId, 'oj_manage_problem_books');
        }

        return $this->shares->canEdit($userId, $share);
    }

    private function canViewBook(int $userId, ProblemBook $book): bool
    {
        $share = $this->shareOf($book);

        return $share === null || $this->shares?->canView($userId, $share) === true;
    }

    /** The "공개 범위 · 편집 권한" panel; empty when sharing is not wired. */
    public function sharingPanel(SharedMaterial $share, int $viewerUserId, string $returnPath): string
    {
        return $this->shares?->renderPanel($share, $viewerUserId, $returnPath) ?? '';
    }

    private function legacyScope(ProblemBook $book): string
    {
        return $book->visibility() === ProblemBookVisibility::Members ? SharedMaterial::SITE : SharedMaterial::PRIVATE;
    }

    /**
     * @return array{
     *     public:list<array{book:ProblemBook, problems:list<JudgeProblem>}>,
     *     personal:list<array{item:PersonalProblemBookItem, problem:JudgeProblem}>
     * }
     */
    public function publicView(int $userId): array
    {
        $public = [];
        foreach ($this->books->publicBooks() as $book) {
            if (! $this->canViewBook($userId, $book)) {
                continue;
            }
            $public[] = [
                'book' => $book,
                'problems' => $this->visibleProblems($userId, $book->problemIds()),
            ];
        }
        $personal = [];
        foreach ($this->books->personalItems($userId) as $item) {
            $problem = $this->catalog->findVisible($userId, $item->problemId());
            if ($problem !== null) {
                $personal[] = ['item' => $item, 'problem' => $problem];
            }
        }

        return ['public' => $public, 'personal' => $personal];
    }

    /**
     * @return array{
     *     books:list<ProblemBook>,
     *     selected:?ProblemBook,
     *     problems:list<JudgeProblem>,
     *     can_edit:bool,
     *     share:?SharedMaterial
     * }
     */
    public function managedView(int $userId, ?int $selectedBookId): array
    {
        $this->assertManage($userId);
        $books = array_values(array_filter(
            $this->books->managedBooks(),
            fn (ProblemBook $book): bool => $this->canViewBook($userId, $book)
        ));
        $selected = null;
        if ($selectedBookId !== null) {
            foreach ($books as $book) {
                if ($book->id() === $selectedBookId) {
                    $selected = $book;
                    break;
                }
            }
            if ($selected === null) {
                throw new DomainException('편집할 공용 문제집을 찾을 수 없습니다.');
            }
        }

        $canEdit = $selected === null || $this->canEditBook($userId, $selected);
        $share = null;
        if ($selected !== null && $this->shares !== null) {
            $share = $this->shareOf($selected);
            if ($share !== null && $this->shares->isCreator($userId, $share)) {
                // The creator opens a legacy book: store its derived share so the panel can change it.
                $share = $this->shares->ensure(
                    PlatformContentShares::PROBLEM_BOOK,
                    $selected->id(),
                    $selected->createdByUserId(),
                    $this->legacyScope($selected)
                );
            }
        }

        return [
            'books' => $books,
            'selected' => $selected,
            'problems' => $canEdit ? $this->availableProblems($userId) : [],
            'can_edit' => $canEdit,
            'share' => $share,
        ];
    }

    /**
     * @param list<int> $problemIdValues
     */
    public function save(
        int $userId,
        ?int $bookId,
        ?int $parentId,
        string $name,
        string $slug,
        string $description,
        ProblemBookVisibility $visibility,
        int $sortOrder,
        array $problemIdValues
    ): ProblemBook {
        $this->assertManage($userId);
        if ($bookId !== null) {
            $this->assertEditable($userId, $bookId);
        }
        $problemIds = array_map(
            static fn (int $problemId): ProblemId => new ProblemId($problemId),
            array_values(array_unique($problemIdValues))
        );
        foreach ($problemIds as $problemId) {
            if (
                $this->catalog->findVisible($userId, $problemId) === null
                && $this->catalog->findManaged($userId, $problemId) === null
            ) {
                throw new DomainException(
                    '문제집에 추가할 수 없는 문제 번호가 포함되어 있습니다.'
                );
            }
        }

        $book = $this->books->save(
            $bookId,
            $parentId,
            trim($name),
            strtolower(trim($slug)),
            $description,
            $visibility,
            $sortOrder,
            $problemIds,
            $userId
        );
        if ($bookId === null) {
            $this->shares?->register($userId, PlatformContentShares::PROBLEM_BOOK, $book->id());
        }

        return $book;
    }

    /**
     * D-013 follow-up: "복제해서 내 자료로". A person who may view a shared
     * book and create books gets a new, unpublished book of their own with
     * the same problem list (the problems themselves are not copied). Problems
     * the person may not open are left out. The copy is 학교 내부 in the
     * person's home school.
     *
     * @return array{book:ProblemBook, skipped:int}
     */
    public function copy(int $userId, int $bookId): array
    {
        $this->assertManage($userId);
        $source = $this->books->find($bookId);
        if ($source === null || ! $this->canViewBook($userId, $source)) {
            throw new DomainException('복제할 문제집을 찾을 수 없습니다.');
        }
        $visible = $this->catalog->findVisibleMany($userId, $source->problemIds());
        $problemIds = array_values(array_filter(
            $source->problemIds(),
            static fn (ProblemId $problemId): bool => isset($visible[$problemId->value()])
        ));
        $slug = rtrim(substr($source->slug(), 0, 170), '-');
        $book = $this->books->save(
            null,
            null,
            self::copyName($source->name(), 191),
            ($slug === '' ? 'book' : $slug) . '-copy-' . bin2hex(random_bytes(4)),
            $source->description(),
            ProblemBookVisibility::Private,
            $source->sortOrder(),
            $problemIds,
            $userId
        );
        $this->shares?->register($userId, PlatformContentShares::PROBLEM_BOOK, $book->id());

        return ['book' => $book, 'skipped' => count($source->problemIds()) - count($problemIds)];
    }

    /** "이름 (복사본)", shortened so the stored name stays within the column's byte limit. */
    public static function copyName(string $name, int $maxBytes): string
    {
        $suffix = ' (복사본)';
        $room = $maxBytes - strlen($suffix);
        if (strlen($name) > $room) {
            $name = rtrim(mb_strcut($name, 0, $room, 'UTF-8'));
        }

        return $name . $suffix;
    }

    public function delete(int $userId, int $bookId): void
    {
        $this->assertManage($userId);
        if ($this->books->find($bookId) === null) {
            throw new DomainException('삭제할 공용 문제집을 찾을 수 없습니다.');
        }
        $this->assertEditable($userId, $bookId);
        $this->books->delete($bookId);
        $this->shares?->forget(PlatformContentShares::PROBLEM_BOOK, $bookId);
    }

    private function assertEditable(int $userId, int $bookId): void
    {
        $book = $this->books->find($bookId);
        if ($book === null) {
            throw new DomainException('편집할 공용 문제집을 찾을 수 없습니다.');
        }
        if (! $this->canEditBook($userId, $book)) {
            throw new DomainException('문제집은 만든 사람과 공동 편집자만 고칠 수 있습니다.');
        }
        $share = $this->shareOf($book);
        if ($share !== null && $this->shares !== null && ! $share->isStored()) {
            $this->shares->ensure(PlatformContentShares::PROBLEM_BOOK, $bookId, $book->createdByUserId(), $this->legacyScope($book));
        }
    }

    public function addPersonal(
        int $userId,
        ProblemId $problemId,
        string $note = ''
    ): void {
        if ($this->catalog->findVisible($userId, $problemId) === null) {
            throw new DomainException('개인 문제집에 추가할 수 없는 문제입니다.');
        }
        $this->books->addPersonalItem($userId, $problemId, $note);
    }

    public function removePersonal(int $userId, ProblemId $problemId): void
    {
        $this->books->removePersonalItem($userId, $problemId);
    }

    public function hasPersonal(int $userId, ProblemId $problemId): bool
    {
        return $this->books->hasPersonalItem($userId, $problemId);
    }

    /**
     * @param list<ProblemId> $problemIds
     * @return list<JudgeProblem>
     */
    private function visibleProblems(int $userId, array $problemIds): array
    {
        $problems = [];
        foreach ($problemIds as $problemId) {
            $problem = $this->catalog->findVisible($userId, $problemId);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * @return list<JudgeProblem>
     */
    private const CATALOG_PAGE_SIZE = 100;
    private const CATALOG_MAX_PROBLEMS = 5000;

    /**
     * @return list<JudgeProblem>
     */
    private function availableProblems(int $userId): array
    {
        $items = [];
        foreach ($this->catalogPages(
            fn (int $limit, int $offset): array =>
                $this->catalog->publicPage('', $limit, $offset, null, $userId)
        ) as $problem) {
            $items[$problem->id()->value()] = $problem;
        }
        foreach ($this->catalogPages(
            fn (int $limit, int $offset): array =>
                $this->catalog->managedPage($userId, '', null, $limit, $offset)
        ) as $problem) {
            $items[$problem->id()->value()] = $problem;
        }
        ksort($items);

        return array_values($items);
    }

    /**
     * @param callable(int, int): list<JudgeProblem> $fetchPage
     * @return list<JudgeProblem>
     */
    private function catalogPages(callable $fetchPage): array
    {
        $items = [];
        $offset = 0;
        do {
            $batch = $fetchPage(self::CATALOG_PAGE_SIZE, $offset);
            array_push($items, ...$batch);
            $offset += count($batch);
        } while (
            count($batch) === self::CATALOG_PAGE_SIZE
            && $offset < self::CATALOG_MAX_PROBLEMS
        );

        return $items;
    }

    private function assertManage(int $userId): void
    {
        if (! $this->permissions->can($userId, 'oj_manage_problem_books')) {
            throw new DomainException('공용 문제집을 관리할 권한이 없습니다.');
        }
    }
}
