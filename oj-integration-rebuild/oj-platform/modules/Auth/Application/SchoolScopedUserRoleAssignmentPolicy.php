<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserRoleAssignmentPolicy;

/** D-013: role changes reach only people of the actor's schools. */
final class SchoolScopedUserRoleAssignmentPolicy implements UserRoleAssignmentPolicy
{
    public function __construct(
        private readonly UserRoleAssignmentPolicy $inner,
        private readonly SchoolScope $schools
    ) {
    }

    public function allows(int $actorUserId, UserIdentity $target): bool
    {
        return $this->inner->allows($actorUserId, $target)
            && UserSchoolReach::reaches($this->schools, $actorUserId, $target->userId());
    }
}
