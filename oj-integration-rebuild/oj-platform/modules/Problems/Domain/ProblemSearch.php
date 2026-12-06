<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

use InvalidArgumentException;

final class ProblemSearch
{
    public function __construct(
        private readonly string $keyword = '',
        private readonly ?ProblemVisibility $visibility = ProblemVisibility::Published,
        private readonly int $limit = 50,
        private readonly int $offset = 0,
        private readonly ?array $problemIds = null,
        private readonly ?bool $specialJudge = null,
        private readonly ?ProblemCategory $category = null,
        private readonly ?array $publishedHiddenIds = null,
        private readonly ?array $excludedProblemIds = null
    ) {
        if ($this->limit < 1 || $this->limit > 100 || $this->offset < 0) {
            throw new InvalidArgumentException('문제 목록 범위가 올바르지 않습니다.');
        }
        if ($this->problemIds !== null) {
            foreach ($this->problemIds as $problemId) {
                if (! is_int($problemId) || $problemId < 1) {
                    throw new InvalidArgumentException('문제 목록의 담당 범위가 올바르지 않습니다.');
                }
            }
        }
    }

    public function keyword(): string
    {
        return trim($this->keyword);
    }

    public function visibility(): ?ProblemVisibility
    {
        return $this->visibility;
    }

    public function limit(): int
    {
        return $this->limit;
    }

    public function offset(): int
    {
        return $this->offset;
    }

    /**
     * @return list<int>|null
     */
    public function problemIds(): ?array
    {
        return $this->problemIds === null
            ? null
            : array_values(array_unique($this->problemIds));
    }

    public function specialJudge(): ?bool
    {
        return $this->specialJudge;
    }

    public function category(): ?ProblemCategory { return $this->category; }

    /**
     * D-013: published problems the judge DB stores as hidden because they are
     * not site-public. A Published filter also matches these ids; an Archived
     * filter skips them. Null lets the scoped gateway fill in every such id.
     *
     * @return list<int>|null
     */
    public function publishedHiddenIds(): ?array
    {
        return $this->publishedHiddenIds === null
            ? null
            : array_values(array_unique(array_map('intval', $this->publishedHiddenIds)));
    }

    /** @return list<int> problems left out (other schools' problems for school-scoped managers) */
    public function excludedProblemIds(): array
    {
        return $this->excludedProblemIds === null
            ? []
            : array_values(array_unique(array_map('intval', $this->excludedProblemIds)));
    }

    /** @param list<int> $problemIds */
    public function withPublishedHiddenIds(array $problemIds): self
    {
        return new self(
            $this->keyword, $this->visibility, $this->limit, $this->offset, $this->problemIds,
            $this->specialJudge, $this->category, array_values($problemIds), $this->excludedProblemIds
        );
    }
}
