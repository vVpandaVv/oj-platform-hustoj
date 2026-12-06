<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Contract;

use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;

/**
 * D-013 phase 2: group lists limited to schools. School keys: 0 is the
 * default school (stored as NULL), any other key is a schools.id.
 */
interface GroupSchoolScopedRepository
{
    /**
     * Public and code groups of the given schools, plus groups the person
     * owns, manages or belongs to in any school.
     *
     * @param list<int> $schoolKeys
     * @return list<LearningGroup>
     */
    public function visibleInSchools(int $userId, array $schoolKeys): array;

    /**
     * Every group of the given schools, plus groups the person owns or
     * manages in any school.
     *
     * @param list<int> $schoolKeys
     * @return list<LearningGroup>
     */
    public function managedInSchools(int $userId, array $schoolKeys): array;

    /**
     * Active groups for the home page. Managed: own/managed groups plus the
     * given schools' groups. Otherwise: own/member/managed groups plus public
     * and code groups of the given schools.
     *
     * @param list<int> $schoolKeys
     * @return list<LearningGroup>
     */
    public function homeInSchools(int $userId, bool $managed, array $schoolKeys, int $limit): array;
}
