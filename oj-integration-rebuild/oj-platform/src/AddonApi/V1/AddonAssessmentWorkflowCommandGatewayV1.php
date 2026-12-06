<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Optional API 1.16: native screens reuse shared drafts/documents inside their existing UI. */
interface AddonAssessmentWorkflowCommandGatewayV1 extends AddonAssessmentWorkflowGatewayV1
{
    public function read(int $actor, array $context): array;

    /** Source-bound commands retain source authorization, optimistic revision checks and idempotency. */
    public function execute(int $actor, array $command): array;

    /** Authorized immutable report data for a native viewer/PDF renderer; never a private file URL. */
    public function reportSnapshot(int $actor, array $context, string $version = 'approved'): array;

    /** Core-owned styles, embeddable controller and PDF renderer URLs. */
    public function assets(): array;

    /** Authorized preview of the current AI destination; no submission is sent. */
    public function aiRouting(int $actor, array $context, string $task): array;
}
