<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\AccountProtectionDiagnostic;
use CodingPanda\OjPlatform\Modules\Auth\Contract\PasswordResetTargetDiagnostics;
use CodingPanda\OjPlatform\Modules\Auth\Contract\PasswordResetTargetPolicy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;

/** D-013: console password resets reach only people of the actor's schools. */
final class SchoolScopedPasswordResetTargetPolicy implements PasswordResetTargetPolicy, PasswordResetTargetDiagnostics
{
    public function __construct(
        private readonly PasswordResetTargetPolicy&PasswordResetTargetDiagnostics $inner,
        private readonly SchoolScope $schools
    ) {
    }

    public function allows(int $actorUserId, UserIdentity $target, UserProfile $profile): bool
    {
        return $this->inner->allows($actorUserId, $target, $profile)
            && UserSchoolReach::reaches($this->schools, $actorUserId, $target->userId());
    }

    public function protectsTarget(UserIdentity $target): bool
    {
        return $this->inner->protectsTarget($target);
    }

    public function inspectTarget(UserIdentity $target): AccountProtectionDiagnostic
    {
        return $this->inner->inspectTarget($target);
    }
}
