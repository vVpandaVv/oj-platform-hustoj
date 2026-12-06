<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\AddonApi\V1;

interface AddonAssessmentWorkflowRuntimeContextV1 extends AddonRuntimeContextV1
{
    public function assessmentWorkflow(): AddonAssessmentWorkflowGatewayV1;
}
