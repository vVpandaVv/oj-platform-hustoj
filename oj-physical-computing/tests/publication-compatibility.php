<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Assessment\Service;
use OjPhysicalComputing\Support\OperationError;
$property=new ReflectionProperty(Plugin::class,'runtime');$previous=$property->getValue();$property->setValue(null,null);
$service=(new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
foreach([['commonPublications',[[42],20]],['studentSubmission',[['parent_id'=>42]]]] as [$name,$args]){
 $blocked=false;try{(new ReflectionMethod(Service::class,$name))->invoke($service,...$args);}catch(OperationError $e){$blocked=$e->httpStatus===503;}
 verify($blocked,'Missing gateway fails503 in '.$name.' instead of unmanaged legacy fallback');
}
$compatible=new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1 {
 use PcCompatiblePublicationRuntime;
 public function snapshot():\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1{throw new LogicException('unused');}
 public function contexts():\CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1{throw new LogicException('unused');}
 public function aiTasks():\CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1{throw new LogicException('unused');}
};
$property->setValue(null,$compatible);$rows=(new ReflectionMethod(Service::class,'commonPublications'))->invoke($service,[42],20);
verify($rows[42]['publicationManaged']===false,'Only an explicit compatible unmanaged response enables legacy compatibility');$property->setValue(null,$previous);
echo "[publication-compatibility] 3 checks passed\n";
