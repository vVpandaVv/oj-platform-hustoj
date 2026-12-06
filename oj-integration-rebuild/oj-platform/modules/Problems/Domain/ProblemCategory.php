<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

use DomainException;

final class ProblemCategory
{
    /** @var list<int> */
    private readonly array $starts;
    /** @var list<array{0:int,1:int}> */
    private readonly array $ranges;

    /** @param list<int> $rangeStarts */
    public function __construct(
        private readonly int $start,
        private readonly string $label,
        private readonly ?int $parentStart = null,
        array $rangeStarts = []
    ) {
        if ($start < 1 || $start > 2147483647 || trim($label) === ''
            || strlen($label) > 191 || preg_match('//u', $label) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $label) === 1) {
            throw new DomainException('카테고리 이름과 시작 번호(1~2147483647)를 확인해 주세요.');
        }
        $rangeStarts = $rangeStarts === [] ? [$start] : $rangeStarts;
        if (! array_is_list($rangeStarts) || count($rangeStarts) > 100) {
            throw new DomainException('카테고리 시작 번호는 최대 100개까지 입력할 수 있습니다.');
        }
        foreach ($rangeStarts as $value) {
            if (! is_int($value) || $value < 1 || $value > 2147483647) {
                throw new DomainException('카테고리 시작 번호 목록이 올바르지 않습니다.');
            }
        }
        $rangeStarts = array_values(array_unique($rangeStarts));
        sort($rangeStarts, SORT_NUMERIC);
        if ($rangeStarts[0] !== $start) {
            throw new DomainException('기존 카테고리의 첫 시작 번호는 유지해야 합니다. 추가 범위는 그 뒤에 지정해 주세요.');
        }
        $ranges = [];
        foreach ($rangeStarts as $value) {
            $end = self::endFor($value);
            if ($end > 2147483647) {
                throw new DomainException('카테고리 끝 번호가 문제 번호의 최대값을 넘습니다.');
            }
            $last = count($ranges) - 1;
            if ($last >= 0 && $value <= $ranges[$last][1] + 1) {
                $ranges[$last][1] = max($ranges[$last][1], $end);
            } else {
                $ranges[] = [$value, $end];
            }
        }
        $this->starts = $rangeStarts;
        $this->ranges = $ranges;
    }

    public function start(): int { return $this->start; }
    public function label(): string { return $this->label; }
    public function parentStart(): ?int { return $this->parentStart; }

    private static function endFor(int $start): int
    {
        $size = 1;
        $value = $start;
        while ($value % 10 === 0) {
            $size *= 10;
            $value = intdiv($value, 10);
        }
        return $start + $size - 1;
    }

    public function end(): int { return $this->ranges[count($this->ranges) - 1][1]; }
    /** @return list<int> */
    public function starts(): array { return $this->starts; }
    /** @return list<array{0:int,1:int}> */
    public function ranges(): array { return $this->ranges; }

    public function rangeLabel(): string
    {
        return implode(', ', array_map(static fn (array $range): string => $range[0] . '~' . $range[1], $this->ranges));
    }

    /** @return non-empty-list<int> */
    public static function parseStarts(string $value): array
    {
        if (strlen($value) > 4096) { throw new DomainException('카테고리 시작 번호 목록이 너무 깁니다.'); }
        $parts = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === [] || count($parts) > 100) {
            throw new DomainException('시작 번호를 1개부터 100개까지 쉼표로 구분해 입력해 주세요.');
        }
        $starts = [];
        foreach ($parts as $part) {
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $part) !== 1 || (int) $part > 2147483647) {
                throw new DomainException('카테고리 시작 번호는 1부터 2147483647까지 입력해 주세요.');
            }
            $starts[] = (int) $part;
        }
        $starts = array_values(array_unique($starts));
        sort($starts, SORT_NUMERIC);
        return $starts;
    }

    public function contains(int $number): bool
    {
        foreach ($this->ranges as [$start, $end]) {
            if ($number >= $start && $number <= $end) { return true; }
        }
        return false;
    }

    public function covers(self $other): bool
    {
        foreach ($other->ranges as [$start, $end]) {
            $covered = false;
            foreach ($this->ranges as [$ownStart, $ownEnd]) {
                if ($ownStart <= $start && $ownEnd >= $end) { $covered = true; break; }
            }
            if (! $covered) { return false; }
        }
        return true;
    }

    public function overlaps(self $other): bool
    {
        foreach ($this->ranges as [$start, $end]) {
            foreach ($other->ranges as [$otherStart, $otherEnd]) {
                if ($start <= $otherEnd && $otherStart <= $end) { return true; }
            }
        }
        return false;
    }

    /** @return array{start:int,label:string,parent_start:?int,starts?:list<int>} */
    public function toArray(): array
    {
        return ['start' => $this->start, 'label' => $this->label, 'parent_start' => $this->parentStart]
            + (count($this->starts) > 1 ? ['starts' => $this->starts] : []);
    }
}
