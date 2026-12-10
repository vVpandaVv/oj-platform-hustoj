<?php
declare(strict_types=1);
// A compatible, explicitly unmanaged platform is a test boundary, not a production fallback.
$essayApi=dirname(__DIR__,3).'/oj-integration-rebuild/oj-platform/src/AddonApi/V1';
require_once $essayApi.'/AddonAssessmentWorkflowGatewayV1.php';
// Store now checks the original student scope before reading publication state.
// Fixture-only runs have no plugin autoloader; keep this lazy because journey
// tests also explicitly import WorkflowSource after loading the bare Store setup.
spl_autoload_register(static function(string $class) use ($essayApi): void {
    if($class==='OJ\\EssayInterview\\WorkflowSource')require_once dirname(__DIR__,2).'/src/WorkflowSource.php';
    if($class==='CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonContextAccessRequestV1')require_once $essayApi.'/AddonContextAccessRequestV1.php';
});
final class EssayUnmanagedPublicationGateway implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1 {
    public function deploymentSnapshot(int $actor,array $context):array{return [];}
    public function publishedResult(int $actor,array $context):array{return ['context'=>$context,'publicationManaged'=>false,'publication'=>null,'published'=>false];}
    public function publishedResults(int $actor,array $contexts):array{return array_map(fn($context)=>$this->publishedResult($actor,$context),$contexts);}
}
$GLOBALS['essayPublicationGateway']=new EssayUnmanagedPublicationGateway();
$GLOBALS['essayContextGateway'] = new class {
    public function authorize(\CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1 $request): object {
        if(\OJ\EssayInterview\Roster::$down)throw new \RuntimeException('Fixture roster unavailable.',503);
        $members=\OJ\EssayInterview\Roster::$classes[$request->contextType().':'.$request->contextId()]??[];
        $allowed=in_array($request->learnerUserId(),$members,true);
        return new class($allowed) {
            public function __construct(private bool $allowed) {}
            public function isAllowed():bool{return $this->allowed;}
            public function snapshot():?object{return $this->allowed?new class {public function lifecycleState():string{return 'active';}}:null;}
        };
    }
};
$essayRuntime=new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 {
    public function assessmentWorkflow():\CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1{return $GLOBALS['essayPublicationGateway'];}
    public function contexts():?object{return $GLOBALS['essayContextGateway']??null;}
};
(new ReflectionProperty(\OJ\EssayInterview\Core\Plugin::class,'runtime'))->setValue(null,$essayRuntime);
