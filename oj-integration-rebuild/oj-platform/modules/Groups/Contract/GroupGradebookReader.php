<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Contract;

/** Teacher-only deployment metadata and explicitly selected native results. */
interface GroupGradebookReader
{
    public function gradebookCandidates(int $actor, int $group): array;

    /** @param list<string> $providers Already-authorized candidate provider IDs. */
    public function gradebookSelected(int $actor, int $group, array $providers): array;
}
