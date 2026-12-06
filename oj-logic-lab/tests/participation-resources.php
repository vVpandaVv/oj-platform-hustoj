<?php
declare(strict_types=1);
$root=dirname(__DIR__);$core=dirname($root).'/oj-integration-rebuild/oj-platform';require $core.'/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($core);require $root.'/src/Core/Autoloader.php';\OjLogicLab\Core\Autoloader::register();define('OJ_LOGIC_LAB_FILE',$root.'/oj-logic-lab.php');
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonParticipationGateway;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{SourceRegistry,ParticipationService};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\Policy;
use OjLogicLab\Addon\{ParticipationResources,PracticeTemplates,PageHandler};
$actor=7;$posts=[];$checks=0;
function get_current_user_id():int{return $GLOBALS['actor'];}
function user_can(int $actor,string $cap):bool{return $actor===get_current_user_id()&&($cap===Api\AddonCapabilityKeyV1::wordpress('oj_logic_lab_learn')||$actor===7&&$cap==='oj_access_console');}
function wp_create_nonce(string $action):string{return hash('sha256','isolated-nonce:'.$action);}
function wp_verify_nonce(string $nonce,string $action):bool{return hash_equals(wp_create_nonce($action),$nonce);}
function wp_insert_post(array $row,bool $error):int{$id=count($GLOBALS['posts'])+1;$GLOBALS['posts'][$id]=(object)(['ID'=>$id]+$row);return $id;}
function get_post(int $id):object|false{return $GLOBALS['posts'][$id]??false;}
function is_wp_error(mixed $r):bool{return false;}
function do_action(string $name,callable $rollback):void{}
function home_url(string $path):string{return 'https://fixture.test'.$path;}
function esc_html(string $text):string{return htmlspecialchars($text,ENT_QUOTES,'UTF-8');}
function checkedLogic(bool $ok,string $name):void{++$GLOBALS['checks'];if(!$ok)throw new RuntimeException($name);}
function rejectedLogic(callable $fn,int $code,string $name):void{try{$fn();}catch(DomainException $e){checkedLogic($e->getCode()===$code,$name);return;}throw new RuntimeException('Expected rejection '.$name);}
$host=PracticeTemplates::host();$project=json_decode(file_get_contents(__DIR__.'/fixtures/1.0.0-rc.1-half.json'),true)['project'];$saved=$host->saveStart(7,['project'=>json_encode($project,JSON_UNESCAPED_UNICODE)]);$packed=$host->pack(7,$saved['ref']);$ref=['source'=>'oj-logic-lab','kind'=>'workspace','id'=>$saved['ref'],'revision'=>ParticipationResources::revision($packed['definition']['start']),'operations'=>['view','execute','import','export']];
$registry=new SourceRegistry();$registry->registerResources('oj-logic-lab',ParticipationResources::resolve(...));$scope=['source'=>'core-classes','assignment'=>'class:3','deployment'=>'lesson:5'];$nativeState='not_started';
$registry->register('core-classes',static function(int $actor,array $context,string $op,array $payload=[])use($scope,&$nativeState):array{if(!in_array($actor,[7,8],true)||get_current_user_id()!==$actor||array_intersect_key($context,$scope)!==$scope)throw new DomainException('Fixture original class ACL',403);return ['authorized'=>true,'teacher'=>$actor===7,'scope'=>$scope,'revision'=>'lesson-r1','policyRequired'=>true,'classId'=>3,'requiredResources'=>[],'returnUrl'=>'/classes/3','requestAllowed'=>false,'native'=>['student'=>8,'attempt'=>$nativeState==='not_started'?null:'native-1','state'=>$nativeState]];});
$common=new ParticipationService(new MemoryParticipationRepository(),$registry);
$common->attachParentResourceAuthorizer(static function(int $actor,array $context,array $resource,int $class)use($ref,$scope,$host):array{if($resource!==$ref||$class!==3||array_intersect_key($context,$scope)!==$scope)throw new DomainException('Exact assigned class resource only',403);$row=$host->workspace(['actor_id'=>$actor,'teacher'=>false,'scope'=>'resolve','class_id'=>3,'ref'=>$ref['id']])[0];return $ref+['classId'=>3,'ref'=>$ref['id'],'ownerId'=>7,'url'=>$row['url'],'parentContext'=>$context+['student'=>$actor]];});
$parent=new AddonParticipationGateway('core-classes',$common);$gateway=new AddonParticipationGateway('oj-logic-lab',$common);ParticipationResources::$runtime=new class($gateway) implements Api\AddonParticipationRuntimeContextV1 {public function __construct(private Api\AddonParticipationGatewayV1 $gateway){}public function participation():Api\AddonParticipationGatewayV1{return $this->gateway;}public function snapshot():Api\AddonRuntimeSnapshotV1{throw new LogicException();}public function contexts():Api\AddonContextGatewayV1{throw new LogicException();}public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException();}};
$policy=Policy::defaults();$policy['resources']=[$ref];$policy['restrictionExpiresAt']=gmdate('Y-m-d\TH:i:s\Z',time()+3600);$parent->savePolicy(7,$scope,$policy,0,'logic-policy');$parent->freezePolicy(7,$scope,1,'logic-freeze');$actor=8;$prepared=$parent->prepare(8,$scope,'logic-prepare');$nativeState='active';$context=$scope+['student'=>8,'attempt'=>'native-1'];$started=$parent->begin(8,$context,$prepared['reservationId'],'logic-begin');
rejectedLogic(fn()=>ParticipationResources::resolve(8,$ref,'resolve',['scope'=>$scope]),403,'A scope alone cannot open a private circuit');
$handoff=$parent->handoff(8,$started['participation']['id'],$ref+['collector'=>'logic-fixture-tab'],'logic-handoff');$url=parse_url($handoff['url']);parse_str($url['query'],$query);
$response=(new PageHandler())->handle(new Api\AddonPageRequestV1('addon.oj_logic_lab.learn',8,[],$query,'ko_KR','logic-resource'));
checkedLogic($response->status()===200&&str_contains($response->body(),'data-start='),'Actual native page accepts the official class-issued ticket and common guard');
preg_match('/data-start="([^"]*)"/',$response->body(),$match);$actual=json_decode(html_entity_decode($match[1],ENT_QUOTES,'UTF-8'),true);checkedLogic($actual===$packed['definition']['start'],'Circuit nodes/wires and start geometry stay exactly unchanged');
$bad=$query;$bad['lab_ticket']='forged';checkedLogic((new PageHandler())->handle(new Api\AddonPageRequestV1('addon.oj_logic_lab.learn',8,[],$bad,'ko_KR','logic-forged'))->status()===403,'Forged original native ticket remains denied before rendering');
checkedLogic(!$gateway->guard(8,['kind'=>'route','key'=>'outside','method'=>'GET','path'=>'/other','query'=>[]])['allowed'],'Other pages remain blocked without changing the circuit');
$actor=7;$parent->command(7,['operation'=>'release','participationId'=>$started['participation']['id'],'requestId'=>'logic-release','reason'=>'교사 해제']);
echo json_encode(['passed'=>true,'checks'=>$checks,'boundary'=>'actual native PracticeTemplate/PageHandler/common service; WP post/identity and assigned class catalog boundary fixture'],JSON_UNESCAPED_UNICODE)."\n";
