<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use Closure;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionCatalog;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;

/**
 * D-014: what happens to addon grants when an addon goes away.
 *
 * - Turned off (deactivated): grants stay, so turning it on again restores
 *   them; the role editor shows the addon as 꺼짐.
 * - Deleted: the platform removes that addon's capabilities from every role
 *   and every user once, and records it. A reinstall starts with no grants.
 *
 * The plugin file → addon → capabilities mapping is remembered while the
 * addon is registered, because a deleted addon no longer registers.
 *
 * @internal
 */
final class AddonCapabilityLifecycle
{
    private const PREFIX = 'oj_addon_';

    /**
     * @param (Closure(string, string, int, list<string>): void)|null $recordDeletion addon, label, removed grant count, affected targets
     * @param (Closure(string): bool)|null $pluginFileExists relative plugin file
     * @param (Closure(string): string)|null $pluginBasename absolute → relative plugin file
     */
    public function __construct(
        private readonly AcceptedAddonCatalog $catalog,
        private readonly AddonCapabilityLedger $ledger,
        private readonly AddonCapabilityAssignmentGateway $assignments,
        private readonly ?Closure $recordDeletion = null,
        private readonly ?Closure $pluginFileExists = null,
        private readonly ?Closure $pluginBasename = null
    ) {
    }

    /** Remembers the capabilities of every accepted addon (after the catalog froze). */
    public function remember(): void
    {
        if (! $this->catalog->isFrozen()) {
            return;
        }
        $groups = [];
        foreach ((new AcceptedAddonPermissionCatalog($this->catalog))->groups() as $group) {
            $groups[$group->key()] = $group;
        }
        $known = $this->ledger->all();
        foreach ($this->catalog->accepted() as $entry) {
            $manifest = $entry->manifest();
            if ($manifest === null || ! isset($groups[$manifest->namespace()])) {
                continue;
            }
            $file = $this->relative($manifest->pluginFile());
            if ($file === '') {
                continue;
            }
            $group = $groups[$manifest->namespace()];
            $sameAddon = ($known[$file]['addon'] ?? null) === $manifest->namespace();
            $levels = [];
            foreach ([AddonPermissionGroup::PARTICIPATE, AddonPermissionGroup::OPERATE, AddonPermissionGroup::ADMIN] as $level) {
                // Keep capabilities an older version declared, so a deletion
                // still finds grants made before an update.
                $previous = $sameAddon ? ($known[$file]['levels'][$level] ?? []) : [];
                $capabilities = array_values(array_unique(array_merge($group->capabilities($level), $previous)));
                if ($capabilities !== []) {
                    $levels[$level] = $capabilities;
                }
            }
            $this->ledger->remember($file, $manifest->namespace(), $manifest->diagnosticLabel(), $levels);
        }
    }

    /** WordPress `deleted_plugin` action: acts only after a successful deletion. */
    public function onDeletedPlugin(mixed $pluginFile, mixed $deleted = false): void
    {
        if ($deleted !== true || ! is_string($pluginFile) || $pluginFile === '') {
            return;
        }
        $file = str_replace('\\', '/', $pluginFile);
        $ledger = $this->ledger->all();
        $row = $ledger[$file] ?? null;
        if ($row === null) {
            return;
        }
        $capabilities = [];
        foreach ($row['levels'] as $list) {
            foreach ($list as $capability) {
                if (str_starts_with($capability, self::PREFIX)) {
                    $capabilities[$capability] = true;
                }
            }
        }
        // A capability another installed addon also declares stays.
        foreach ($ledger as $otherFile => $other) {
            if ($otherFile === $file) {
                continue;
            }
            foreach ($other['levels'] as $list) {
                foreach ($list as $capability) {
                    unset($capabilities[$capability]);
                }
            }
        }
        $removed = 0;
        $targets = [];
        if ($capabilities !== []) {
            foreach ($this->assignments->grantsOutsideScreen([], array_keys($capabilities)) as $grant) {
                if (! isset($capabilities[$grant['capability']])) {
                    continue;
                }
                $this->assignments->removeGrant($grant['kind'], $grant['target'], $grant['capability']);
                ++$removed;
                $targets[($grant['kind'] === 'user' ? '사용자 ' : '') . $grant['targetLabel']] = true;
            }
        }
        $this->ledger->forget($file);
        if ($this->recordDeletion !== null) {
            ($this->recordDeletion)($row['addon'], $row['label'], $removed, array_keys($targets));
        }
    }

    /** Installed addons that are turned off, as permission groups. */
    public function inactiveCatalog(): AddonPermissionCatalog
    {
        return new class ($this) implements AddonPermissionCatalog {
            public function __construct(private readonly AddonCapabilityLifecycle $lifecycle)
            {
            }

            public function groups(): array
            {
                return $this->lifecycle->inactiveGroups();
            }
        };
    }

    /** @return list<AddonPermissionGroup> */
    public function inactiveGroups(): array
    {
        $active = [];
        if ($this->catalog->isFrozen()) {
            foreach ($this->catalog->accepted() as $entry) {
                $namespace = $entry->manifest()?->namespace();
                if ($namespace !== null) {
                    $active[$namespace] = true;
                }
            }
        }
        $groups = [];
        foreach ($this->ledger->all() as $file => $row) {
            if (isset($active[$row['addon']])) {
                continue;
            }
            if ($this->pluginFileExists !== null && ! ($this->pluginFileExists)($file)) {
                continue;
            }
            $groups[] = new AddonPermissionGroup($row['addon'], $row['label'], $row['levels']);
        }
        usort($groups, static fn (AddonPermissionGroup $a, AddonPermissionGroup $b): int
            => [$a->label(), $a->key()] <=> [$b->label(), $b->key()]);

        return $groups;
    }

    private function relative(string $pluginFile): string
    {
        if ($pluginFile === '') {
            return '';
        }
        if ($this->pluginBasename !== null) {
            return str_replace('\\', '/', ($this->pluginBasename)($pluginFile));
        }
        $parts = explode('/', trim(str_replace('\\', '/', $pluginFile), '/'));

        return implode('/', array_slice($parts, -2));
    }
}
