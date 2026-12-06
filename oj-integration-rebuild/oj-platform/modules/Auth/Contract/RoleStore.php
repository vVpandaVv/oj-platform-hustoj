<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

/**
 * D-014: direct access to WordPress role storage for the roles the platform
 * owns (custom roles `ojr_*`) and for normalising the built-in job roles.
 */
interface RoleStore
{
    /** @return list<string> every WordPress role key */
    public function roleKeys(): array;

    public function label(string $roleKey): ?string;

    /** @return list<string>|null granted capabilities, null when the role does not exist */
    public function capabilities(string $roleKey): ?array;

    /**
     * Creates the role or replaces its name and capabilities exactly.
     *
     * @param list<string> $capabilities
     */
    public function put(string $roleKey, string $label, array $capabilities): void;

    /** @param list<string> $capabilities */
    public function removeCapabilities(string $roleKey, array $capabilities): void;

    public function delete(string $roleKey): void;

    public function countHolders(string $roleKey): int;

    /** @return list<int> user ids holding the role, at most $limit */
    public function holderIds(string $roleKey, int $limit): array;
}
