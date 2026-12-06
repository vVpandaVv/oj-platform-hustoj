<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizBankQuestion;

/**
 * D-013 phase 5: lists only the quiz bank questions a person may open, in
 * SQL. Questions without a share row are legacy questions and count as
 * 사이트 공개.
 */
interface QuizBankSharedSearch
{
    /**
     * @param array{member:list<int>, managed:list<int>}|null $schools null: every school (site operator)
     * @return list<QuizBankQuestion>
     */
    public function searchVisible(string $keyword, int $userId, ?array $schools): array;
}
