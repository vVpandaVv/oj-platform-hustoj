<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

interface AddonAssessmentWorkflowGatewayV1
{
    /** Authorized design at student=0. Persist this immutable snapshot inside the native deployment transaction. */
    public function deploymentSnapshot(int $actor,array $designContext): array;
    /** Authorized publication projection only. Managed revocation must suppress legacy publication fallback. */
    public function publishedResult(int $actor,array $context): array;
    /** Bounded, source-authorized self results. No per-row source/storage fallback. */
    public function publishedResults(int $actor,array $contexts): array;
}
