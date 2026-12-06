<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;
use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;

final class AddonChatContextQueryV1
{
    public function __construct(private readonly int $actorUserId, private readonly string $pageKey, private readonly string $resourceType, private readonly string $resourceId)
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        ValueValidator::contributionKey($pageKey);
        ValueValidator::safeToken($resourceType, 'resourceType', 40);
        ValueValidator::safeToken($resourceId, 'resourceId', 100);
    }
    public function actorUserId(): int { return $this->actorUserId; }
    public function pageKey(): string { return $this->pageKey; }
    public function resourceType(): string { return $this->resourceType; }
    public function resourceId(): string { return $this->resourceId; }
}
