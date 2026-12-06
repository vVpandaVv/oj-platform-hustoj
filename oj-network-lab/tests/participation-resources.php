<?php
declare(strict_types=1);
ob_start();require __DIR__.'/backend.php';$legacyOutput=ob_get_clean();
use CodingPanda\OjPlatform\AddonApi\V1 as ParticipationApi;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{SourceRegistry,ParticipationService};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use OjNetworkLab\Addon\{ParticipationResources,PracticeTemplates};
use OjNetworkLab\Addon\RestController;
use OjNetworkLab\Storage\Projects;
// Real native storage, PracticeTemplate, resource provider and common service. Original WP identity/nonce and parent class catalog are explicit boundaries.
function user_can(int $actor,string $cap):bool{return $actor===get_current_user_id()&&$GLOBALS['allowed']&&($cap===ParticipationApi\AddonCapabilityKeyV1::wordpress('oj_network_lab_learn')||$actor===7&&$cap===ParticipationApi\AddonCapabilityKeyV1::wordpress('oj_network_lab_teach'));}
function wp_create_nonce(string $action):string{return 'test-nonce';}
function get_post(int $id):object|false{return false;}
function esc_html(string $text):string{return htmlspecialchars($text,ENT_QUOTES,'UTF-8');}
final class ParticipationRequest extends WP_REST_Request {
    public function __construct(private string $path,private string $verb,array $params=[],array $body=[]){parent::__construct($params,$body);}
    public function get_route():string{return $this->path;}
    public function get_method():string{return $this->verb;}
    public function get_url_params():array{return [];}
    public function get_query_params():array{return [];}
}
$GLOBALS['wpdb']=new TestDb();$GLOBALS['actor']=8;$GLOBALS['allowed']=true;$GLOBALS['teacher']=false;$GLOBALS['siteAdmin']=false;$nativeStore=new Projects($GLOBALS['wpdb']);
$personal=$nativeStore->save(8,0,['clientId'=>'80000000-1111-4111-8111-111111111111','project'=>$project]);
$GLOBALS['actor']=7;$starter=$nativeStore->save(7,0,['clientId'=>'70000000-1111-4111-8111-111111111111','project'=>$project]);$nativeRef='project:7:'.$starter['id'].':'.$starter['revision'];
$start=PracticeTemplates::validate(PracticeTemplates::snapshot(7,$nativeRef));$ref=['source'=>'oj-network-lab','kind'=>'workspace','id'=>$nativeRef,'revision'=>ParticipationResources::revision($start),'operations'=>['view','execute','import','export']];
$registry=new SourceRegistry();$registry->registerResources('oj-network-lab',ParticipationResources::resolve(...));$scope=['source'=>'core-classes','assignment'=>'class:3','deployment'=>'lesson:4'];$nativeState='not_started';$generation='parent-native-generation-1';
$registry->register('core-classes',static function(int $actor,array $context,string $op,array $payload=[])use($scope,&$nativeState,$generation):array{
    if(!in_array($actor,[7,8],true)||$actor!==get_current_user_id()||array_intersect_key($context,$scope)!==$scope)throw new DomainException('Fixture original class ACL',403);
    return ['authorized'=>true,'teacher'=>$actor===7,'scope'=>$scope,'revision'=>'lesson-r1','policyRequired'=>true,'classId'=>3,'requiredResources'=>[],'returnUrl'=>'/classes/3','requestAllowed'=>false,'native'=>['student'=>8,'attempt'=>$nativeState==='not_started'?null:$generation,'state'=>$nativeState]];
});
$epoch=time();$common=new ParticipationService(new MemoryParticipationRepository(),$registry,static function()use(&$epoch):int{return $epoch;});
$common->attachParentResourceAuthorizer(static function(int $actor,array $parent,array $resource,int $class)use($ref,$nativeRef,$scope):array{
    if($class!==3||$resource!==$ref||array_intersect_key($parent,$scope)!==$scope||!in_array($actor,[7,8],true))throw new DomainException('Fixture class workspace did not assign this exact resource',403);
    $row=PracticeTemplates::host()->workspace(['actor_id'=>$actor,'teacher'=>false,'scope'=>'resolve','class_id'=>3,'ref'=>$nativeRef])[0];
    return $ref+['classId'=>3,'ref'=>$nativeRef,'ownerId'=>7,'url'=>$row['url'],'parentContext'=>$parent+['student'=>$actor]];
});
$gateway=new AddonParticipationGateway('oj-network-lab',$common);$parentGateway=new AddonParticipationGateway('core-classes',$common);
ParticipationResources::$runtime=new class($gateway) implements ParticipationApi\AddonParticipationRuntimeContextV1 {
    public function __construct(private ParticipationApi\AddonParticipationGatewayV1 $gateway){}
    public function participation():ParticipationApi\AddonParticipationGatewayV1{return $this->gateway;}
    public function snapshot():ParticipationApi\AddonRuntimeSnapshotV1{throw new LogicException('not used');}
    public function contexts():ParticipationApi\AddonContextGatewayV1{throw new LogicException('not used');}
    public function aiTasks():ParticipationApi\AddonAiTaskGatewayV1{throw new LogicException('not used');}
};
$policy=Policy::defaults();$policy['resources']=[$ref];$policy['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',$epoch+3600);$parentGateway->savePolicy(7,$scope,$policy,0,'parent-policy');$parentGateway->freezePolicy(7,$scope,1,'parent-freeze');
$GLOBALS['actor']=8;$prepared=$parentGateway->prepare(8,$scope,'parent-prepare');$nativeState='active';$ctx=$scope+['student'=>8,'attempt'=>$generation];$started=$parentGateway->begin(8,$ctx,$prepared['reservationId'],'parent-begin');
$checks=0;check($started['managed'],'Trusted parent alone owns begin; resource addon creates no attempt');
rejects(fn()=>ParticipationResources::resolve(8,$ref,'resolve',['scope'=>$scope]),'Private starter cannot be opened with a client scope alone',403);
$handoff=$parentGateway->handoff(8,$started['participation']['id'],$ref+['collector'=>'fixture-tab-123'],'resource-open');$url=parse_url($handoff['url']);parse_str($url['query'],$query);
$guard=$gateway->guard(8,['kind'=>'route','key'=>'addon.oj_network_lab.learn','path'=>$url['path'],'method'=>'GET','query'=>$query]);check($guard['allowed']&&$guard['handoffConfirmed']&&$guard['resource']===$ref,'Actual core handoff rechecks original native ticket and exact selected revision');
check(!$gateway->guard(8,['kind'=>'route','key'=>'unrelated','method'=>'GET','path'=>'/outside','query'=>[]])['allowed'],'Unrelated route remains denied');
$saved=RestController::dispatch('save',new ParticipationRequest('/oj-network-lab/v1/projects','POST',[],['clientId'=>'81000000-1111-4111-8111-111111111111','project'=>$project]));check(!$saved instanceof WP_Error,'Current authorized workspace saves through the actual REST controller');$child=$saved->data;
$parentKey=ParticipationResources::parentFingerprint($ctx,$ref);check($nativeStore->participationParent(8,$child['id'])===$parentKey,'Generated child provenance is stored server-side, outside answer JSON');
$read=RestController::dispatch('read',new ParticipationRequest('/oj-network-lab/v1/projects/'.$child['id'],'GET',['id'=>$child['id']]));check(!$read instanceof WP_Error,'Current generated child may be loaded without losing native state');
$denied=RestController::dispatch('read',new ParticipationRequest('/oj-network-lab/v1/projects/'.$personal['id'],'GET',['id'=>$personal['id']]));check($denied instanceof WP_Error&&$denied->data['status']===423,'Another personal project remains outside selected resources');
$listing=RestController::dispatch('listing',new ParticipationRequest('/oj-network-lab/v1/projects','GET'));check(array_column($listing->data['projects'],'id')===[$child['id']],'Managed personal listing includes only the current generated child');
$nativeState='finished';$parentGateway->end(8,$ctx,'parent-ended');$read=RestController::dispatch('read',new ParticipationRequest('/oj-network-lab/v1/projects/'.$personal['id'],'GET',['id'=>$personal['id']]));check(!$read instanceof WP_Error,'Native own project access returns after parent participation ends');
echo json_encode(['passed'=>true,'newChecks'=>$checks,'boundary'=>'actual native SQL/REST/PracticeTemplate + common service; local class catalog, WP identity and nonce fixture; no native begin in resource addon'],JSON_UNESCAPED_UNICODE)."\n";
