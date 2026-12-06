<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Submissions\Contract;

use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSchoolFilter;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSummary;

/**
 * D-014 decision 2: global submission capabilities (제출 관리, 재채점,
 * 삭제, 상세·코드 보기) reach only submissions of the holder's schools.
 * Site operators keep every submission. Class and contest staff access and
 * a person's own submissions do not go through this scope.
 */
interface SubmissionSchoolScope
{
    /** null: no limit (site operator, or the actor belongs to every school). */
    public function filterFor(int $actorUserId): ?SubmissionSchoolFilter;

    /**
     * Submissions (with their class-context) whose school is not one of the
     * actor's schools.
     *
     * @param list<SubmissionSummary> $submissions
     * @return list<int> submission ids
     */
    public function outside(int $actorUserId, array $submissions): array;
}
