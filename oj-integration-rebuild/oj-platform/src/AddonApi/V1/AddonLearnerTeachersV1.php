<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

/**
 * Addon API 1.14 (D-013): optional extra of AddonSchoolGatewayV1. Addons check
 * `$gateway instanceof AddonLearnerTeachersV1`.
 *
 * Teachers of a learner: owners and active managers of the learner's active
 * groups (학급), and owners and active co-instructors of classes (수업) the
 * learner is enrolled in or that are linked to those groups. Use it to apply
 * a teacher's own version of a school default to that teacher's students.
 */
interface AddonLearnerTeachersV1
{
    /** @return list<int> user ids, without the learner, sorted */
    public function learnerTeacherIds(int $learnerUserId): array;
}
