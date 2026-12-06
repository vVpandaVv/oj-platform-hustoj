<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

interface AddonChatContextProviderV1
{
    /** Recheck resource access. Never return hidden tests, secrets or another learner's data. */
    public function context(AddonChatContextQueryV1 $query): ?AddonChatContextV1;
}
