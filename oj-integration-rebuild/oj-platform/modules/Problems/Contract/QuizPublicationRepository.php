<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;

interface QuizPublicationRepository
{
    /**
     * Draft-bearing problems after the cursor, ordered by problem ID, at most 100.
     * @return list<\CodingPanda\OjPlatform\Modules\Problems\Domain\QuizOverview>
     */
    public function publicationCandidates(int $afterProblemId, int $limit): array;

    public function publishStoredDraft(ProblemId $problemId, QuizXmlState $expected, int $actorUserId): QuizRevision;
}
