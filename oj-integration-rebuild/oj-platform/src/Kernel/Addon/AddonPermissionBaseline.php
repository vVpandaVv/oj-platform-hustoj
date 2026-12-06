<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionCatalog;
use Throwable;

/**
 * D-012 one-time conversion. Before 2.6.0 site administrators passed every
 * addon capability check without a grant. On the first boot after upgrading,
 * that access becomes an ordinary, visible grant: the administrator role gets
 * every capability of the addons that were already installed. It never runs
 * again, never on a fresh install, and never for addons installed later.
 *
 * @internal
 */
final class AddonPermissionBaseline
{
    public function __construct(
        private readonly AddonPermissionCatalog $catalog,
        private readonly AddonCapabilityAssignmentGateway $assignments,
        private readonly AddonPermissionBaselineStore $store
    ) {
    }

    public function apply(): void
    {
        if ($this->store->isDone()) {
            return;
        }
        $groups = $this->catalog->groups();
        $previous = array_fill_keys($this->store->previouslyInstalledNamespaces(), true);
        if ($previous === []) {
            // Fresh install: nothing to carry over. Remember that only once an
            // addon exists, so a boot without addons writes nothing.
            if ($groups !== []) {
                $this->store->markDone();
            }

            return;
        }
        foreach ($groups as $group) {
            if (! isset($previous[$group->key()])) {
                continue;
            }
            foreach ($group->allCapabilities() as $capability) {
                try {
                    $this->assignments->grantToRole('administrator', $capability);
                } catch (Throwable) {
                    // One capability failing must not leave the rest ungranted.
                }
            }
        }
        $this->store->markDone();
    }
}
