<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;

/** D-013 storage for schools and school memberships. */
interface SchoolRepository
{
    /** @return list<School> saved schools, default first, then by name */
    public function all(): array;

    public function find(int $schoolId): ?School;

    public function defaultSchool(): ?School;

    public function create(string $name, bool $isDefault, int $actorUserId): int;

    public function update(int $schoolId, string $name, string $status): void;

    /** @return list<SchoolMember> */
    public function members(int $schoolId, int $limit, int $offset): array;

    /** @return array<int, array<string, int>> school id => role => count */
    public function memberCounts(): array;

    /** @return list<SchoolMember> */
    public function membershipsOf(int $userId): array;

    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void;

    public function removeMember(int $schoolId, int $userId): void;
}
