<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Permission\Contract;

/**
 * A global capability a person holds because of an explicit appointment
 * outside WordPress roles (D-013: a school admin holds user management for
 * their school). The caller still limits which targets that reaches.
 */
interface CapabilityImplication
{
    public function implies(int $userId, string $capability): bool;
}
