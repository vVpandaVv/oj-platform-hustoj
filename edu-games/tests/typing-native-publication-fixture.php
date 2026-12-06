<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1 as Api;

/** Explicit native publication policy for browser suites of the native reports. */
function typing_native_publication_fixture(): void {
    $property = new ReflectionProperty(\EduGames\Addon\AiModelLab\Runtime_Bridge::class, 'runtime');
    $native = $property->getValue();
    $gateway = new class implements Api\AddonAssessmentWorkflowGatewayV1 {
        public function deploymentSnapshot(int $actor, array $context): array { throw new LogicException('No deployment command in this fixture.'); }
        public function publishedResult(int $actor, array $context): array {
            if ($actor !== get_current_user_id() || ($context['source'] ?? null) !== 'edu-games' || ($context['student'] ?? null) !== $actor) {
                throw new DomainException('Own publication only.', 403);
            }
            return ['context' => $context, 'publicationManaged' => false, 'publication' => null, 'published' => false];
        }
        public function publishedResults(int $actor, array $contexts): array {
            if (count($contexts) > 100) { throw new DomainException('Bounded publication request.', 400); }
            return array_map(fn (array $context): array => $this->publishedResult($actor, $context), $contexts);
        }
    };
    $runtime = new class($native, $gateway) implements Api\AddonAssessmentWorkflowRuntimeContextV1 {
        public function __construct(private Api\AddonRuntimeContextV1 $native, private Api\AddonAssessmentWorkflowGatewayV1 $workflow) {}
        public function snapshot(): Api\AddonRuntimeSnapshotV1 { return $this->native->snapshot(); }
        public function contexts(): Api\AddonContextGatewayV1 { return $this->native->contexts(); }
        public function aiTasks(): Api\AddonAiTaskGatewayV1 { return $this->native->aiTasks(); }
        public function assessmentWorkflow(): Api\AddonAssessmentWorkflowGatewayV1 { return $this->workflow; }
    };
    // The underlying native test runtime intentionally has no snapshot method
    // implementation; install this explicit policy without bootstrapping it.
    $property->setValue(null, $runtime);
}
