<?php
declare(strict_types=1);
// A compatible, explicitly unmanaged platform is a test boundary, not a production fallback.
$essayApi=dirname(__DIR__,3).'/oj-integration-rebuild/oj-platform/src/AddonApi/V1';
require_once $essayApi.'/AddonAssessmentWorkflowGatewayV1.php';
final class EssayUnmanagedPublicationGateway implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1 {
    public function deploymentSnapshot(int $actor,array $context):array{return [];}
    public function publishedResult(int $actor,array $context):array{return ['context'=>$context,'publicationManaged'=>false,'publication'=>null,'published'=>false];}
    public function publishedResults(int $actor,array $contexts):array{return array_map(fn($context)=>$this->publishedResult($actor,$context),$contexts);}
}
$GLOBALS['essayPublicationGateway']=new EssayUnmanagedPublicationGateway();
$essayRuntime=new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public function assessmentWorkflow():\CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1{return $GLOBALS['essayPublicationGateway'];}
    public function contexts():?object{return $GLOBALS['essayContextGateway']??null;}
};
(new ReflectionProperty(\OJ\EssayInterview\Core\Plugin::class,'runtime'))->setValue(null,$essayRuntime);
