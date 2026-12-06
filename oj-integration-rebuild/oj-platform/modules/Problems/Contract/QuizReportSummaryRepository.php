<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizAttempt;

interface QuizReportSummaryRepository
{
    /** Scores and answer presence only; no written answers or selected choice identifiers. */
    public function summaryAttempt(int $attemptId): ?QuizAttempt;
}
