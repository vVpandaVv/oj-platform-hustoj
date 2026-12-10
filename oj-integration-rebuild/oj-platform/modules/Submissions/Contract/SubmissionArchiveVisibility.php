<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Submissions\Contract;

/** Internal live visibility check for an assessment-bound judge submission. */
interface SubmissionArchiveVisibility
{
    public function studentMayViewSubmission(int $actorUserId, int $submissionId): bool;
}
