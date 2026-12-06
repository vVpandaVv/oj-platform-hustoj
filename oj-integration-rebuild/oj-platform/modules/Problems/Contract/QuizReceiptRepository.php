<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;

interface QuizReceiptRepository
{
    public const PAGE_SIZE = 50;

    /** @param list<int> $ids @return array<int,array{attempts:int,people:int}> */
    public function receiptCounts(array $ids): array;

    /** Completed student submissions, without scores or answers. */
    public function receiptRows(ProblemId $problem, int $page): array;
}
