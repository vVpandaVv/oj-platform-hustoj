<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Optional API 1.17; existing runtime contexts retain their original required methods. */
interface AddonParticipationRuntimeContextV1 extends AddonRuntimeContextV1
{
    public function participation(): AddonParticipationGatewayV1;
}
