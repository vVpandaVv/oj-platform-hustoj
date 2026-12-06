<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Contract;

interface ClassWorkspaceStore
{
    /** Replace only the layout, and only if the revision still matches. */
    public function saveSections(int $classId, int $revision, array $sections): bool;
}
