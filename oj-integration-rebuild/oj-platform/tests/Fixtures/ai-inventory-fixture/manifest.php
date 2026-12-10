<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAiTaskDefinitionV1, AddonAiTaskInstructionV1, AddonCapabilityDefinitionV1, AddonManifestBuilderV1};

return static function (AddonManifestBuilderV1 $builder): void {
    $builder->manifest('inventory_fixture', '1.0.0', __FILE__, '>=2.18.4 <3.0.0', '^1.17',
        'Synthetic inventory', 'inventory/synthetic');
    $builder->aiTask(new AddonAiTaskDefinitionV1('addon.inventory_fixture.new_job', 'Synthetic new job',
        'inventory.v1', 'addon_payload', new AddonAiTaskInstructionV1('inventory.v1', 'Synthetic offline inventory instruction.')));
    $builder->capability(new AddonCapabilityDefinitionV1('inventory_fixture_execute', 'Synthetic execution', 'educator'));
    $builder->onReady(static function (): void { throw new LogicException('Inventory must never run onReady.'); });
};
