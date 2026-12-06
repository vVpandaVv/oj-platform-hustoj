<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Shared\Ai;

/** Private consent checks run for the actual primary/fallback destination before transmission. */
interface DestinationGuardedAiTaskRouter extends AiTaskRouter
{
    public function routingDestination(AiTaskAssignmentSnapshot $assignment): array;
    public function executeGuarded(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request, callable $authorize): AiTaskResponse;
}
