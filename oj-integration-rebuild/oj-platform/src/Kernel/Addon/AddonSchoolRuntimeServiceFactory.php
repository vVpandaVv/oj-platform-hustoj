<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

/** D-013 phase 6a: builds the school gateway bound to one addon (API 1.14). */
interface AddonSchoolRuntimeServiceFactory extends AddonRuntimeServiceFactory
{
    public function schools(string $addonId, ?AddonCatalogEntry $entry): \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
}
