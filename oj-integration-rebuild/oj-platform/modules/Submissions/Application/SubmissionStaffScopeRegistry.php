<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Submissions\Application;

use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionStaffScope;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionArchiveVisibility;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSummary;

final class SubmissionStaffScopeRegistry
{
    /**
     * @var list<SubmissionStaffScope>
     */
    private array $scopes = [];
    private ?\Closure $learnerVisibility = null;
    /** @var list<SubmissionArchiveVisibility> */
    private array $archiveVisibility = [];

    public function registerArchiveVisibility(SubmissionArchiveVisibility $visibility): void
    {
        $this->archiveVisibility[] = $visibility;
    }

    public function attachLearnerVisibility(\Closure $visibility): void
    {
        if ($this->learnerVisibility !== null) { throw new \LogicException('Learner submission visibility is already attached.'); }
        $this->learnerVisibility = $visibility;
    }

    public function learnerCanView(int $actor, SubmissionSummary $submission): bool
    {
        try {
            if ($this->learnerVisibility !== null && ($this->learnerVisibility)($actor, $submission) !== true) { return false; }
            foreach ($this->archiveVisibility as $visibility) {
                if (!$visibility->studentMayViewSubmission($actor, $submission->submissionId()->value())) { return false; }
            }
            return true;
        }
        catch (\Throwable) { return false; }
    }

    public function register(SubmissionStaffScope $scope): void
    {
        $this->scopes[] = $scope;
    }

    public function canView(
        int $actorUserId,
        SubmissionSummary $submission
    ): bool {
        foreach ($this->scopes as $scope) {
            if ($scope->canView($actorUserId, $submission)) {
                return true;
            }
        }

        return false;
    }
}
