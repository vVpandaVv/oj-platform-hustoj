<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract;

interface WorkflowRepository
{
    public function load(string $key): ?array;
    public function replay(string $key, int $actor, string $commandId, string $requestHash): ?array;
    /** Atomically compare revision, append history and save an idempotent response. */
    public function commit(string $key, int $expectedRevision, array $next, array $event, int $actor, string $commandId, string $requestHash): array;
}
