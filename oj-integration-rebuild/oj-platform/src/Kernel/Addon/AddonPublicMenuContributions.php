<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\PublicUi\Domain\PublicMenuEntry;

/**
 * Mutable sink populated by AddonMenuContributor during boot and read by
 * PublicMenuSettingsService::defaults() on every request thereafter.
 *
 * @internal
 */
final class AddonPublicMenuContributions
{
    /** @var list<PublicMenuEntry> */
    private array $entries = [];

    /** @var array<string, string|null> */
    private array $capabilities = [];

    /** @var array<string, string> */
    private array $legacyParents = [];

    public function add(PublicMenuEntry $entry, ?string $capability, ?string $legacyParent = null): void
    {
        $this->entries[] = $entry;
        $this->capabilities[$entry->key()] = $capability;
        if ($legacyParent !== null) {
            $this->legacyParents[$entry->key()] = $legacyParent;
        }
    }

    /** @return list<PublicMenuEntry> */
    public function all(): array
    {
        return $this->entries;
    }

    public function capability(string $entryKey): ?string
    {
        return $this->capabilities[$entryKey] ?? null;
    }

    public function legacyParent(string $entryKey): ?string
    {
        return $this->legacyParents[$entryKey] ?? null;
    }
}
