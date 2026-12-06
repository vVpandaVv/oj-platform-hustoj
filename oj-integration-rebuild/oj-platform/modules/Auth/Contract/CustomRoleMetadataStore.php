<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

/**
 * D-014: what WordPress roles cannot hold — a custom role's description,
 * template origin and who created or last changed it — plus one-time flags
 * of the role maintenance steps.
 */
interface CustomRoleMetadataStore
{
    /**
     * @return array<string, array{description: string, template: string, created_by: int, created_at: string, updated_by: int, updated_at: string}>
     */
    public function all(): array;

    /**
     * @param array{description: string, template: string, created_by: int, created_at: string, updated_by: int, updated_at: string} $metadata
     */
    public function save(string $roleKey, array $metadata): void;

    public function delete(string $roleKey): void;

    public function flag(string $name): bool;

    public function setFlag(string $name): void;
}
