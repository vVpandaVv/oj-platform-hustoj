<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemCategoryStore;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemNumberChangeLock;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemCategory;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemCategoryTree;
use DomainException;

final class ProblemCategoryService
{
    public function __construct(
        private readonly ProblemCategoryStore $store,
        private readonly ProblemAccessPolicy $access,
        private readonly ProblemNumberChangeLock $lock
    ) {}

    public function tree(bool $fresh = false): ProblemCategoryTree { return $this->store->load($fresh); }

    public function save(int $actor, ProblemCategory $category, string $revision, bool $create): void
    {
        $this->assertManager($actor);
        $this->lock->withExclusiveLock([$category->start()], function () use ($category, $revision, $create): void {
            $tree = $this->tree(true);
            $this->assertRevision($tree, $revision);
            if ($create === ($tree->find($category->start()) !== null)) {
                throw new DomainException('카테고리 시작 번호가 이미 있거나 수정할 카테고리가 없습니다.');
            }
            $this->store->save($tree->with($category));
        });
    }

    public function delete(int $actor, int $start, string $revision): void
    {
        $this->assertManager($actor);
        $this->lock->withExclusiveLock([$start], function () use ($start, $revision): void {
            $tree = $this->tree(true);
            $this->assertRevision($tree, $revision);
            if ($tree->find($start) === null) { throw new DomainException('삭제할 카테고리가 없습니다.'); }
            $this->store->save($tree->without($start));
        });
    }

    /** XML definitions are additive; existing local definitions are never overwritten.
     * @param list<ProblemCategory> $path
     */
    public function validateXmlPath(array $path, bool $fresh = false): ProblemCategoryTree
    {
        $tree = $this->tree($fresh);
        foreach ($path as $category) {
            $existing = $tree->find($category->start());
            if ($existing !== null && $existing->toArray() !== $category->toArray()) {
                throw new DomainException('XML 카테고리가 기존 설정과 다릅니다. 카테고리 이름·시작 번호·상위를 확인해 주세요.');
            }
            $tree = $tree->with($category);
        }
        return $tree;
    }

    /** Called only inside the XML writer's existing exclusive number lock.
     * @param list<ProblemCategory> $path
     */
    public function importXmlPath(int $actor, array $path): void
    {
        if ($path === []) { return; }
        $tree = $this->validateXmlPath($path, true);
        if ($tree->revision() !== $this->tree()->revision()) {
            $this->assertManager($actor);
            $this->store->save($tree);
        }
    }

    private function assertManager(int $actor): void
    {
        if (! $this->access->canManageCategories($actor)) {
            throw new DomainException('문제 카테고리를 관리할 권한이 없습니다.');
        }
    }

    private function assertRevision(ProblemCategoryTree $tree, string $revision): void
    {
        if (! hash_equals($tree->revision(), $revision)) {
            throw new DomainException('다른 요청에서 카테고리를 변경했습니다. 화면을 새로 연 뒤 다시 저장해 주세요.');
        }
    }
}
