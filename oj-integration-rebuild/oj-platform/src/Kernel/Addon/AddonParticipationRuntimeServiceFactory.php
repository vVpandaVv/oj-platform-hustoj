<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;
interface AddonParticipationRuntimeServiceFactory
{
    public function participation(string $addonId,?AddonCatalogEntry $entry):\CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationGatewayV1;
}
