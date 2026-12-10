<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Submissions\Application;

use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\PerformanceModePolicy;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionSchoolScope;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionAccessLevel;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSchoolFilter;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSummary;

final class SubmissionVisibilityPolicy
{
    public function __construct(
        private readonly Authorization $permissions,
        private readonly PerformanceModePolicy $performanceMode,
        private readonly SubmissionStaffScopeRegistry $staffScopes,
        private readonly ?SubmissionSchoolScope $schools = null
    ) {
    }

    public function decide(
        int $actorUserId,
        string $actorUserLogin,
        SubmissionSummary $submission
    ): SubmissionAccessLevel {
        if ($submission->belongsTo($actorUserLogin)) {
            $staff = $this->staffScopes->canView($actorUserId, $submission)
                || ($this->permissions->can($actorUserId, 'oj_manage_submissions')
                    && ($this->schools === null || $this->schools->outside($actorUserId, [$submission]) === []));
            if (!$staff && !$this->staffScopes->learnerCanView($actorUserId, $submission)) {
                return SubmissionAccessLevel::Denied;
            }
            return $this->performanceMode->restrictsOwnSubmissionDetails(
                $actorUserId
            )
                ? SubmissionAccessLevel::ResultOnly
                : SubmissionAccessLevel::Full;
        }

        $global = $this->permissions->can(
            $actorUserId,
            'oj_manage_submissions'
        );
        $context = $this->staffScopes->canView($actorUserId, $submission);
        if ($context) {
            return SubmissionAccessLevel::Full;
        }
        if (! $global) {
            return SubmissionAccessLevel::Denied;
        }
        // D-014 decision 2: the global path covers only the actor's schools.
        if ($this->schools !== null && $this->schools->outside($actorUserId, [$submission]) !== []) {
            return SubmissionAccessLevel::Denied;
        }
        if (
            $this->permissions->can($actorUserId, 'oj_view_submission_detail')
            && $this->permissions->can($actorUserId, 'oj_view_submission_code')
        ) {
            return SubmissionAccessLevel::Full;
        }

        return SubmissionAccessLevel::ResultOnly;
    }

    /**
     * Looks up the schools of many submissions at once so the per-row
     * decide() calls that follow need no further queries.
     *
     * @param list<SubmissionSummary> $submissions
     */
    public function prepare(int $actorUserId, array $submissions): void
    {
        if ($this->schools !== null && $submissions !== [] && $this->canListAll($actorUserId)) {
            $this->schools->outside($actorUserId, $submissions);
        }
    }

    /** D-014: the school limit of the global list; null when the actor sees every school. */
    public function schoolFilter(int $actorUserId): ?SubmissionSchoolFilter
    {
        return $this->schools?->filterFor($actorUserId);
    }

    public function canListAll(int $actorUserId): bool
    {
        return $this->permissions->can($actorUserId, 'oj_manage_submissions');
    }
}
