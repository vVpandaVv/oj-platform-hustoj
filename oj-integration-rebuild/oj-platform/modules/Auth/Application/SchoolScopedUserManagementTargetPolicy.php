<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserManagementTargetPolicy;

/**
 * D-013: user managers who are not site operators manage only people who
 * share a school with them (edit, access status, registration approval).
 */
final class SchoolScopedUserManagementTargetPolicy implements UserManagementTargetPolicy
{
    public function __construct(
        private readonly UserManagementTargetPolicy $inner,
        private readonly SchoolScope $schools
    ) {
    }

    public function allows(int $actorUserId, UserIdentity $target, string $capability = 'oj_edit_users'): bool
    {
        return $this->inner->allows($actorUserId, $target, $capability)
            && UserSchoolReach::reaches($this->schools, $actorUserId, $target->userId());
    }
}
