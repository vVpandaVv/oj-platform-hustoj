<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

/**
 * D-013 follow-up: which problems a teacher may add to a 수업 (class) or 대회 (contest).
 *
 * Optional extension of SubmissionProblemProvider. A problem can be added when
 * the teacher may view it under the sharing rules and, unless it is published
 * to the whole site, when it belongs to the school of that 수업 or 대회.
 * Problems already linked are not re-checked; learners keep reaching them
 * through the 수업 or 대회.
 */
interface ContextProblemLinking
{
    /**
     * @param list<int> $problemIds
     * @return list<int> the ids among $problemIds that may be added
     */
    public function linkableProblemIds(int $actorUserId, array $problemIds, int $schoolKey): array;
}
