<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Contract;

/** Recheck original learner access without changing a stored report or publication. */
interface StudentAssessmentVisibility
{
    public function assertStudentVisible(int $actor, int $group, array $records): void;
}
