<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Source-bound participation policy, separate from grading and original access rights. */
interface AddonParticipationGatewayV1
{
    public function policy(int $actor, array $scope): array;
    public function savePolicy(int $actor, array $scope, array $policy, int $expectedRevision, string $requestId): array;
    public function freezePolicy(int $actor, array $scope, int $expectedRevision, string $requestId): array;
    public function prepare(int $actor, array $scope, string $requestId, array $options = []): array;
    public function begin(int $actor, array $context, string $reservationId, string $requestId): array;
    public function resume(int $actor, array $context): array;
    public function end(int $actor, array $context, string $requestId): array;
    public function command(int $actor, array $command): array;
    public function state(int $actor): array;
    public function monitor(int $actor, array $scope, array $query = []): array;
    public function events(int $actor, string $participationId, array $batch): array;
    public function resources(int $actor, array $scope, array $query = []): array;
    public function handoff(int $actor, string $participationId, array $resource, string $requestId): array;
    /** Server-derived request descriptor; callers must first apply the original resource/action ACL. */
    public function guard(int $actor, array $request): array;
    public function assets(): array;
}
