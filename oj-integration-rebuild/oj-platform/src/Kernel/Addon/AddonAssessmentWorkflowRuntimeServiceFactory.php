<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Addon;

interface AddonAssessmentWorkflowRuntimeServiceFactory extends AddonRuntimeServiceFactory
{
    public function assessmentWorkflow(string $addonId,?AddonCatalogEntry $entry): \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1;
}
