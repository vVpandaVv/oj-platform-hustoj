<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemCategoryTree;

interface ProblemCategoryStore
{
    public function load(bool $fresh = false): ProblemCategoryTree;
    public function save(ProblemCategoryTree $tree): void;
}
