<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

/** D-013 phase 4 storage: school-common defaults and teachers' own versions. */
interface SchoolDefaultsRepository
{
    /** @return array{revision: int, value: string, updated_by: int, updated_at: string}|null */
    public function findDefault(string $owner, string $key, int $schoolKey): ?array;

    public function saveDefault(string $owner, string $key, int $schoolKey, int $revision, string $value, int $actorUserId): void;

    /** @return array{base_revision: int, value: string, active: bool, updated_at: string}|null */
    public function findVariant(string $owner, string $key, int $schoolKey, int $userId): ?array;

    public function saveVariant(string $owner, string $key, int $schoolKey, int $userId, int $baseRevision, string $value, bool $active): void;

    public function setVariantActive(string $owner, string $key, int $schoolKey, int $userId, bool $active): void;

    /** @return list<array{user_id: int, base_revision: int, value: string, updated_at: string}> */
    public function activeVariants(string $owner, string $key, int $schoolKey): array;
}
