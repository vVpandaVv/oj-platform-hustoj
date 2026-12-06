<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Optional API 1.17. Both callbacks are bound to the accepted addon ID. */
interface AddonParticipationManifestBuilderV1
{
    /** @param callable(int,array,string,array):array $authorizer */
    public function registerParticipationSource(callable $authorizer): void;

    /** @param callable(int,array,string,array):array $resolver */
    public function registerParticipationResources(callable $resolver): void;
}
