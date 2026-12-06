<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

/** @internal */
interface AddonPermissionBaselineStore
{
    public function isDone(): bool;

    public function markDone(): void;

    /**
     * Addon namespaces this site had registered before the current boot.
     * Empty on a fresh install.
     *
     * @return list<string>
     */
    public function previouslyInstalledNamespaces(): array;
}
