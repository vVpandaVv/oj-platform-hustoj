<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Contract;

interface GroupAssessmentReader
{
    public const MATRIX_STUDENTS = 20;
    public const MATRIX_STUDENT_SIZES = [10, 20, 30, 40, 50, 100];
    public const ALL_MATRIX_ACTIVITIES = 0;

    /** One page per provider: deployments for a managed group, records for other views. */
    public function page(int $actor, bool $teacher, ?int $groupId, int $page, int $size, int $rosterPage = 0, int $rosterSize = self::MATRIX_STUDENTS): array;

    /** At most six tasks in total, drawn from the providers' original first-page samples. */
    public function studentToday(int $actor): array;

    /** Authorized first-page records to group by deployment, without individual grade details. */
    public function teacherToday(int $actor): array;

    /** A teacher's submission roster, without grading evidence or student scores. */
    public function submissions(int $actor, int $groupId, int $page, int $size): array;
}
