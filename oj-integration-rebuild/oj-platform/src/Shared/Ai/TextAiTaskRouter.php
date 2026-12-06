<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Ai;

/** Internal extension, not part of Addon API 1.9. */
interface TextAiTaskRouter
{
    public function executeText(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request, callable $onDelta): AiTaskResponse;
}
