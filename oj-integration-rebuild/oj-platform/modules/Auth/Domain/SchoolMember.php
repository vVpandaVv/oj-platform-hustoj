<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Domain;

final class SchoolMember
{
    public function __construct(
        private readonly int $schoolId,
        private readonly int $userId,
        private readonly SchoolRole $role
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): ?self
    {
        $role = SchoolRole::tryFrom((string) ($row['school_role'] ?? ''));

        return $role === null ? null : new self((int) ($row['school_id'] ?? 0), (int) ($row['user_id'] ?? 0), $role);
    }

    public function schoolId(): int
    {
        return $this->schoolId;
    }

    public function userId(): int
    {
        return $this->userId;
    }

    public function role(): SchoolRole
    {
        return $this->role;
    }
}
