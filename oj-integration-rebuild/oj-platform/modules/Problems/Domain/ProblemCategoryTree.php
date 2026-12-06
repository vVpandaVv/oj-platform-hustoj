<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

use DomainException;

final class ProblemCategoryTree
{
    /** @var array<int,ProblemCategory> */
    private array $categories = [];

    /** @param list<ProblemCategory> $categories */
    public function __construct(array $categories = [])
    {
        if (count($categories) > 200) {
            throw new DomainException('문제 카테고리는 최대 200개까지 설정할 수 있습니다.');
        }
        $rangeCount = 0;
        foreach ($categories as $category) {
            if (! $category instanceof ProblemCategory || isset($this->categories[$category->start()])) {
                throw new DomainException('카테고리 시작 번호가 중복되거나 올바르지 않습니다.');
            }
            $this->categories[$category->start()] = $category;
            $rangeCount += count($category->ranges());
        }
        if ($rangeCount > 200) {
            throw new DomainException('카테고리 번호 구간은 전체 200개까지 설정할 수 있습니다.');
        }
        ksort($this->categories, SORT_NUMERIC);
        foreach ($this->categories as $category) {
            if ($category->parentStart() !== null) {
                $parent = $this->find($category->parentStart());
                if ($parent === null || $parent->parentStart() !== null
                    || $parent->start() >= $category->start() || ! $parent->covers($category)) {
                    throw new DomainException('하위 카테고리는 상위 범위 안에 있어야 하며 2단계까지만 설정할 수 있습니다.');
                }
            }
            foreach ($this->categories as $other) {
                if ($category->start() >= $other->start() || ! $category->overlaps($other)) {
                    continue;
                }
                if ($other->parentStart() !== $category->start()) {
                    throw new DomainException(sprintf(
                        '카테고리 %d와 %d의 번호 범위가 겹칩니다. 다른 카테고리의 구간은 먼저 해당 분류에서 해제해 주세요.',
                        $category->start(), $other->start()
                    ));
                }
            }
        }
    }

    /** @return list<ProblemCategory> */
    public function all(): array { return array_values($this->categories); }
    public function find(int $start): ?ProblemCategory { return $this->categories[$start] ?? null; }

    public function forProblem(int $problemId): ?ProblemCategory
    {
        $found = null;
        foreach ($this->categories as $category) {
            if ($category->contains($problemId)) { $found = $category; }
        }
        return $found;
    }

    /** @return list<ProblemCategory> */
    public function pathFor(int $problemId): array
    {
        $category = $this->forProblem($problemId);
        if ($category === null) { return []; }
        return $category->parentStart() === null ? [$category]
            : [$this->categories[$category->parentStart()], $category];
    }

    /** @return list<array{0:int,1:int}> */
    public function allocationRanges(int $start): array
    {
        $category = $this->find($start);
        if ($category === null) { throw new DomainException('선택한 문제 카테고리가 없습니다.'); }
        $reserved = [];
        foreach ($this->categories as $child) {
            if ($child->parentStart() === $start) { array_push($reserved, ...$child->ranges()); }
        }
        usort($reserved, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $ranges = [];
        foreach ($category->ranges() as [$rangeStart, $rangeEnd]) {
            $cursor = $rangeStart;
            foreach ($reserved as [$childStart, $childEnd]) {
                if ($childEnd < $rangeStart || $childStart > $rangeEnd) { continue; }
                if ($cursor < $childStart) { $ranges[] = [$cursor, $childStart - 1]; }
                $cursor = $childEnd + 1;
            }
            if ($cursor <= $rangeEnd) { $ranges[] = [$cursor, $rangeEnd]; }
        }
        return $ranges;
    }

    public function with(ProblemCategory $category): self
    {
        $values = $this->categories;
        $values[$category->start()] = $category;
        return new self(array_values($values));
    }

    public function without(int $start): self
    {
        foreach ($this->categories as $category) {
            if ($category->parentStart() === $start) {
                throw new DomainException('하위 카테고리를 먼저 삭제해 주세요. 문제 원문과 제출은 삭제되지 않습니다.');
            }
        }
        $values = $this->categories;
        unset($values[$start]);
        return new self(array_values($values));
    }

    public function revision(): string
    {
        return hash('sha256', json_encode(array_map(static fn (ProblemCategory $c): array => $c->toArray(),
            $this->all()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
