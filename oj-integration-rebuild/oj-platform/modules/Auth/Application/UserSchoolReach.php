<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;

/** D-013: may a user manager reach this person (site operator, or a shared school)? */
final class UserSchoolReach
{
    public static function reaches(SchoolScope $schools, int $actorUserId, int $targetUserId): bool
    {
        if ($actorUserId < 1) {
            return false;
        }
        $keys = $schools->userManagementSchoolKeysOf($actorUserId);

        return $keys === null || array_intersect($keys, $schools->schoolKeysOf($targetUserId)) !== [];
    }
}
