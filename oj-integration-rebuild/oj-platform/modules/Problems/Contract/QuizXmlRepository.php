<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizDefinition;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;

interface QuizXmlRepository
{
    /** Compare the current revisions and save only the draft in one transaction. */
    public function saveImportedDraft(
        ProblemId $problemId,
        QuizDefinition $definition,
        int $actorUserId,
        QuizXmlState $expected
    ): QuizRevision;
}
