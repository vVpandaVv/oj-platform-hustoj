<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;

interface QuizDeletionRepository
{
    public function deleteUnused(ProblemId $problemId, QuizXmlState $expected, bool $draftOnly): void;
}
