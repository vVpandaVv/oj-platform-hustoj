<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Contests\Application;

/** D-013: the school a linked group belongs to. */
interface ContestGroupSchoolLookup
{
    /** Stored school id of the group; NULL for the default school or a missing group. */
    public function groupSchoolId(int $groupId): ?int;
}
