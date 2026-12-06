<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Contract;

/**
 * D-013 phase 2: which school a group belongs to, so other modules can keep
 * links (class ↔ group, contest group) inside one school.
 */
interface GroupSchoolLookup
{
    /** School key of the group (0 = default school), or null when the group does not exist. */
    public function schoolKeyOfGroup(int $groupId): ?int;
}
