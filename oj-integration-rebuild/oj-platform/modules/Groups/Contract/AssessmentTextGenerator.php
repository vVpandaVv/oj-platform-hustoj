<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Contract;

interface AssessmentTextGenerator
{
    /** Real configured generation only; errors must throw, never return sample text. */
    public function generate(string $kind, array $authorizedEvidence): array;
}
