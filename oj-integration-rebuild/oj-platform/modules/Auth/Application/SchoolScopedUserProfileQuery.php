<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;

/**
 * D-013: profile pages limited to the people of some schools (school key 0 is
 * the default school: everyone without a school row, plus members of the
 * saved default school).
 */
interface SchoolScopedUserProfileQuery
{
    /**
     * @param list<int>|null $userIds
     * @param list<int> $schoolKeys
     * @return list<UserProfile>
     */
    public function findFilteredInSchools(
        ?array $userIds,
        ?AccessStatus $status,
        array $schoolKeys,
        int $limit,
        int $offset = 0
    ): array;

    /**
     * @param list<int>|null $userIds
     * @param list<int> $schoolKeys
     */
    public function countFilteredInSchools(?array $userIds, ?AccessStatus $status, array $schoolKeys): int;
}
