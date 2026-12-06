<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Permission\Contract;

/** D-012: the accepted addons' capabilities grouped by permission level. */
interface AddonPermissionCatalog
{
    /** @return list<AddonPermissionGroup> */
    public function groups(): array;
}
