<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract;
interface BatchWorkflowRepository
{
    /** @return array<string,array> Stored states keyed by the requested canonical context hash. */
    public function loadMany(array $keys): array;
}
