<?php
declare(strict_types=1);
$base=dirname(__DIR__,2);require_once $base.'/src/Kernel/Autoloader.php';\CodingPanda\OjPlatform\Kernel\Autoloader::register($base);
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy};
use CodingPanda\OjPlatform\Kernel\WordPress\AssessmentParticipationRuntime;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider,CurrentAccount,UserIdentity,AccessStatus};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
$actions=[];$filters=[];$registered=[];
function add_action(string $key,callable $fn,int $priority=10,int $args=0):void{global $actions;$actions[$key][]=$fn;}
function add_filter(string $key,callable $fn,int $priority=10,int $args=0):void{global $filters;$filters[$key][]=$fn;}
function register_rest_route(string $namespace,string $path,array $definition):void{global $registered;$registered['/'.$namespace.$path]=$definition;}
function wp_verify_nonce(mixed $value,string $action):bool{return $value==='nonce-ok'&&$action==='wp_rest';}
class WP_Error{public function __construct(public string $code,public string $message,public array $data=[]){} }
$checks=0;$ok=static function(bool $v,string $s)use(&$checks):void{if(!$v){throw new RuntimeException('FAIL '.$s);}++$checks;echo 'OK '.$s."\n";};
$account=new class implements CurrentAccountProvider{public int $actor=5;public function current():CurrentAccount{if($this->actor<1){return new CurrentAccount(null,null);}return new CurrentAccount(new UserIdentity($this->actor,'actor-'.$this->actor,'','검사'),new UserProfile($this->actor,null,null,AccessStatus::Active,false));}};
$scope=['source'=>'source-a','assignment'=>'test:1','deployment'=>'target:1'];$draft=$scope;$draft['deployment']='draft';$native='not_started';$captured=[];
$registry=new SourceRegistry();$registry->register('source-a',static function(int $actor,array $c,string $op,array $p=[])use($draft,&$native,&$captured):array{
    if(!in_array($actor,[5,7],true)){throw new DomainException('원본 권한 없음',403);}if($op==='request'){$captured[]=$p['request'];}
    return ['authorized'=>true,'scope'=>Context::scope($c),'teacher'=>$actor===5,'revision'=>'a1','policyRequired'=>true,'policyScope'=>$draft,'returnUrl'=>'/assessment/one','durationSeconds'=>600,'native'=>['student'=>7,'attempt'=>'try:01','state'=>$native],
        'requestAllowed'=>in_array($p['request']['key']??'',['own.show','own.save','/addon/v1/own-answer','legacy_own_submit'],true)];
});
$repo=new MemoryParticipationRepository();$service=new ParticipationService($repo,$registry,null,static function(int $actor)use($account):void{if($actor!==$account->actor){throw new DomainException('다른 사용자',403);}});
$service->savePolicy(5,$draft,Policy::defaults(),0,'transport:policy');$service->freezePolicy(5,$scope,1,'transport:pin');$account->actor=7;$r=$service->prepare(7,$scope,'transport:prepare');$native='active';$service->begin(7,$scope+['student'=>7,'attempt'=>'try:01'],$r['reservationId'],'transport:begin');
$runtime=new AssessmentParticipationRuntime($service,$account,['script'=>'/participation.js','style'=>'/participation.css','api'=>'/api','nonce'=>'nonce-ok']);$runtime->register();foreach($actions['rest_api_init']as$fn){$fn();}
$route=$registered['/oj-platform/v1/participation'];
$request=static function(string $path,string $nonce='nonce-ok',array $data=[]):object{return new class($path,$nonce,$data){public function __construct(private string $path,private string $nonce,private array $data){}public function get_header(string $name):string{return $this->nonce;}public function get_route():string{return $this->path;}public function get_method():string{return 'POST';}public function get_json_params():array{return $this->data;}public function get_url_params():array{return ['native_id'=>'one'];}public function get_query_params():array{return ['scope'=>'one'];}public function get_body_params():array{return $this->data;}};};
$ok(($route['permission_callback'])($request('/oj-platform/v1/participation'))===true,'REST original logged-in nonce permission');
$ok(($route['permission_callback'])($request('/oj-platform/v1/participation','bad'))===false,'REST nonce failure cannot invoke gateway');
$account->actor=0;$ok(($route['permission_callback'])($request('/oj-platform/v1/participation'))===false,'REST anonymous access denied');$account->actor=7;
$out=($route['callback'])($request('/oj-platform/v1/participation','nonce-ok',['source'=>'source-a','action'=>'policy','payload'=>['scope'=>$scope]]));$ok(is_array($out)&&$out['pinnedRevision']===1,'active same-scope preflight uses actual runtime');
$other=$scope;$other['deployment']='other';$out=($route['callback'])($request('/oj-platform/v1/participation','nonce-ok',['source'=>'source-a','action'=>'policy','payload'=>['scope'=>$other]]));$ok($out instanceof WP_Error&&$out->data['status']===423,'active other-scope preflight remains denied');
$filter=$filters['rest_request_before_callbacks'][0];$original=new WP_Error('original','원 권한 거부',['status'=>403]);$before=count($captured);$ok($filter($original,[],$request('/addon/v1/own-answer'))===$original&&count($captured)===$before,'original REST permission error retained before policy');
$ok($filter(null,[],$request('/addon/v1/own-answer','nonce-ok',['answer'=>'비공개 원문']))===null,'exact native REST required operation allowed');$last=end($captured);$ok($last['kind']==='rest'&&$last['key']==='/addon/v1/own-answer'&&$last['parameters']['native_id']==='one','REST descriptor uses namespace route and separate parameters');
$denied=$filter(null,[],$request('/addon/v1/other-answer','nonce-ok',['answer'=>'비공개 원문']));$ok($denied instanceof WP_Error&&$denied->data['status']===423,'direct alternate REST path blocked');
$out=$runtime->request(['kind'=>'action','key'=>'legacy_own_submit','method'=>'POST','body'=>['answer'=>'비공개 원문']]);$ok($out===null,'exact legacy native action allowed');
$out=$runtime->request(['kind'=>'action','key'=>'teacher_delete_all','method'=>'POST']);$ok($out?->status()===423,'teacher command action has no role bypass');
$out=$runtime->request(['kind'=>'route','key'=>'own.show','method'=>'GET']);$ok($out===null,'official native route allowed');
$out=$runtime->request(['kind'=>'wp','key'=>'/old-alias','path'=>'/old-alias','method'=>'GET']);$ok($out?->status()===423,'unmatched WordPress alias cannot escape server policy');
$out=$runtime->request(['kind'=>'route','key'=>'auth.logout','method'=>'GET']);$ok($out===null,'exact logout recovery remains available');
$text=json_encode($repo->audits($r['reservationId']),JSON_UNESCAPED_UNICODE);$ok(!str_contains($text,'비공개 원문')&&!str_contains($text,'nonce-ok'),'audit never stores answer or nonce values');
$ok($runtime->bootstrap(8)==='','bootstrap cannot disclose another actor participation');
$bootstrap=$runtime->bootstrap(7);$ok(str_contains($bootstrap,'data-ojp-participation-collector')&&str_contains($bootstrap,'participation.js'),'authenticated global document contains authoritative collector and assets');
$sourceReview=file_get_contents($base.'/modules/AccessRouter/Application/RouteDispatcher.php');$ok(strpos($sourceReview,'$this->accessPolicy->decide')<strpos($sourceReview,"['kind'=>'route'"),'route policy AND original access decision ordering');
$sourceReview=file_get_contents($base.'/modules/Auth/Presentation/ActionGuard.php');$ok(strpos($sourceReview,'$this->verifyNonce($actionKey, $request)')<strpos($sourceReview,'$this->participation($actionKey,$request)'),'action original nonce and account checks precede policy');
$ok(!\CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\AiSupportRequests::matches(['kind'=>'rest','key'=>'/oj-ai/v1/me/submissions/one/commands/autosave']),'addon namespace containing ai does not classify native autosave as AI support');
echo 'PASS '.$checks." participation transport checks\n";
