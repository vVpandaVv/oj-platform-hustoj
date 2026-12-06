<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

/** D-014: the operator-made roles that can be assigned to people. */
interface CustomRoleCatalog
{
    /** @return array<string, string> role key => label */
    public function customRoleLabels(): array;
}
