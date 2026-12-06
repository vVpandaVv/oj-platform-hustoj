<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemDraft;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;

interface ProblemRangeGateway
{
    /** @param list<array{0:int,1:int}> $ranges */
    public function nextIdInRanges(array $ranges): ProblemId;
    /** @param list<array{0:int,1:int}> $ranges */
    public function createNextInRanges(ProblemDraft $draft, array $ranges): ProblemId;
}
