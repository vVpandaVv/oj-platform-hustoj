<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Optional Addon API 1.10: authorized current-page evidence for learning chat. */
interface AddonChatContextManifestBuilderV1 extends AddonManifestBuilderV1
{
    public function chatContextProvider(AddonChatContextProviderDefinitionV1 $definition): void;
}
