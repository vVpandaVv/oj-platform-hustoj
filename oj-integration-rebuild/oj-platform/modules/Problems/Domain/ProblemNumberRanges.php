<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

use DomainException;

final class ProblemNumberRanges
{
    /** @param list<array{0:int,1:int}> $ranges */
    public function __construct(private readonly array $ranges)
    {
        if ($ranges === [] || count($ranges) > 201 || ! array_is_list($ranges)) {
            throw new DomainException('문제를 배정할 카테고리 번호 범위가 없습니다.');
        }
        $previous = 0;
        foreach ($ranges as $range) {
            if (! is_array($range) || array_keys($range) !== [0, 1]
                || ! is_int($range[0]) || ! is_int($range[1])
                || $range[0] <= $previous || $range[1] < $range[0] || $range[1] > 2147483647) {
                throw new DomainException('문제 번호 배정 범위가 올바르지 않습니다.');
            }
            $previous = $range[1];
        }
    }

    /** @return list<array{0:int,1:int}> */
    public function all(): array { return $this->ranges; }

    public function nextAfter(?int $maximum): ProblemId
    {
        $next = ($maximum ?? ($this->ranges[0][0] - 1)) + 1;
        foreach ($this->ranges as [$start, $end]) {
            if ($next <= $end) { return new ProblemId(max($start, $next)); }
        }
        throw new DomainException('선택한 카테고리의 문제 번호가 가득 찼습니다. 다른 카테고리를 선택해 주세요.');
    }
}
