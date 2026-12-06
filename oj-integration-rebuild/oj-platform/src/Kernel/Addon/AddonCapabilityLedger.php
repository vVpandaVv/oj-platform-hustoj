<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

/**
 * D-014: which plugin file declared which addon capabilities, remembered
 * while the addon is registered, so its grants can be found when the addon
 * is turned off (kept) or deleted (removed).
 *
 * @internal
 */
interface AddonCapabilityLedger
{
    /**
     * @return array<string, array{addon: string, label: string, levels: array<string, list<string>>}> keyed by plugin file (relative to the plugins folder)
     */
    public function all(): array;

    /** @param array<string, list<string>> $levels capability keys per permission level */
    public function remember(string $pluginFile, string $addon, string $label, array $levels): void;

    public function forget(string $pluginFile): void;
}
