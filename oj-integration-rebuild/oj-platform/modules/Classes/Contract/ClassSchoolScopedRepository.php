<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Contract;

use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;

/**
 * D-013 phase 2: lists of classes limited to schools. School keys: 0 is the
 * default school (stored as NULL), any other key is a schools.id.
 */
interface ClassSchoolScopedRepository
{
    /**
     * Public and password classes of the given schools, plus classes the
     * person owns, teaches or takes part in.
     *
     * @param list<int> $schoolKeys
     * @return list<LearningClass>
     */
    public function visibleInSchools(int $userId, array $schoolKeys): array;

    /**
     * Every class of the given schools, plus classes the person owns or
     * teaches in any school.
     *
     * @param list<int> $schoolKeys
     * @return list<LearningClass>
     */
    public function managedInSchools(int $userId, array $schoolKeys): array;

    /**
     * Open classes for the home page, like ClassHomeRepository::homeFor, but
     * the school-wide part (managed: every class; otherwise: public and
     * password classes) is limited to the given schools.
     *
     * @param list<int> $groupIds
     * @param list<int> $schoolKeys
     * @return list<LearningClass>
     */
    public function homeInSchools(int $userId, array $groupIds, bool $managed, array $schoolKeys, string $now, int $limit): array;
}
