<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionCatalog;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;

/**
 * D-012: every capability an accepted addon declares belongs to exactly one
 * level, decided by its audience (learner → 참여, educator → 운영,
 * operator → 관리), so the addon permission screen can grant all of them.
 *
 * @internal
 */
final class AcceptedAddonPermissionCatalog implements AddonPermissionCatalog
{
    private const LEVEL_BY_AUDIENCE = [
        'learner' => AddonPermissionGroup::PARTICIPATE,
        'educator' => AddonPermissionGroup::OPERATE,
        'operator' => AddonPermissionGroup::ADMIN,
    ];

    public function __construct(private readonly AcceptedAddonCatalog $catalog)
    {
    }

    public function groups(): array
    {
        if (! $this->catalog->isFrozen()) {
            return [];
        }

        $groups = [];
        foreach ($this->catalog->accepted() as $entry) {
            $manifest = $entry->manifest();
            if ($manifest === null || $manifest->capabilities() === []) {
                continue;
            }
            $levels = [];
            foreach ($manifest->capabilities() as $capability) {
                $level = self::LEVEL_BY_AUDIENCE[$capability->audience()] ?? AddonPermissionGroup::ADMIN;
                $levels[$level][] = AddonCapabilityKeys::capabilityKey($capability->key());
            }
            $groups[] = new AddonPermissionGroup($manifest->namespace(), $manifest->diagnosticLabel(), $levels);
        }
        usort($groups, static fn (AddonPermissionGroup $a, AddonPermissionGroup $b): int
            => [$a->label(), $a->key()] <=> [$b->label(), $b->key()]);

        return $groups;
    }
}
