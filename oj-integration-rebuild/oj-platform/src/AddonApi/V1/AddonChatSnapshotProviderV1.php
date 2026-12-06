<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Optional API 1.11: explicitly selected, untrusted learner workspace data. */
interface AddonChatSnapshotProviderV1 extends AddonChatContextProviderV1
{
    public function snapshot(AddonChatContextQueryV1 $query, array $fields): ?AddonChatContextV1;
}
