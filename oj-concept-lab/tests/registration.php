<?php
declare(strict_types=1);
// The first registration runs without loading or defining Edu Games.
define('OJ_CONCEPT_LAB_PATH',dirname(__DIR__).'/');define('OJ_CONCEPT_LAB_FILE',OJ_CONCEPT_LAB_PATH.'oj-concept-lab.php');define('OJ_CONCEPT_LAB_VERSION',(require OJ_CONCEPT_LAB_PATH.'plugin-package.php')['version']);
require OJ_CONCEPT_LAB_PATH.'src/Core/Autoloader.php';OjConceptLab\Core\Autoloader::register();
function __($v,$domain=''){return $v;}
function get_option($key,$default=false){return $GLOBALS['test_options'][$key]??$default;}
function home_url($path=''){return $path;}
function plugins_url($path='',$file=''){return '/plugins/'.basename(dirname($file)).'/'.$path;}
function current_user_can($cap){return in_array($cap,$GLOBALS['test_caps']??[],true);}
function get_current_user_id(){return $GLOBALS['test_user']??30;}
function is_user_logged_in(){return get_current_user_id()>0;}
function esc_attr($v){return htmlspecialchars((string)$v,ENT_QUOTES);}
function esc_url($v){return esc_attr($v);}
function esc_html($v){return esc_attr($v);}
function sanitize_key($v){return preg_replace('/[^a-z0-9_-]/','',strtolower($v));}
$source=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform/src';
spl_autoload_register(static function($class)use($source){$prefix='CodingPanda\\OjPlatform\\';if(str_starts_with($class,$prefix)){$file=$source.'/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($file))require $file;}});
use CodingPanda\OjPlatform\Kernel\Addon as K;
use OjConceptLab\Addon\Registration as L;
$checks=0;
function lab_check(bool $v,string $m):void{global $checks;$checks++;if(!$v)throw new RuntimeException($m);}
function lab_validate(array $registrations):array{
    $errors=new class implements CodingPanda\OjPlatform\Kernel\Error\ErrorReporter{public array $items=[];public function report(Throwable $e):void{$this->items[]=$e->getMessage();}};
    $gateway=new K\AddonRegistrationGateway('1.17.0',$errors);foreach($registrations as $callback)$callback($gateway);lab_check(!$errors->items,'registration: '.implode(',',$errors->items));
    $core=new class implements K\CoreContributionSnapshotProvider{public function snapshot():K\CoreContributionSnapshot{return new K\CoreContributionSnapshot([],[],[],['learning_support'],['learning_support'],[],[],[]);}};
    $ledger=new class implements K\AddonNamespaceLedger{private array $owners=[];public function ownerOf(string $ns):string{return $this->owners[$ns]??'';}public function bind(string $ns,string $id):void{$this->owners[$ns]=$id;}};
    $entries=(new K\AddonManifestValidator('2.18.0','1.17.0',$core,$ledger))->validate($gateway->close());foreach($entries as $e)lab_check($e->isAccepted(),'manifest accepted: '.($e->code()??''));return $entries;
}
$entries=lab_validate([[L::class,'build']]);$m=$entries[0]->manifest();lab_check(count($m->publicPages())===12,'index and 11 independent experience routes');lab_check(count($m->consolePages())===1&&count($m->consoleMenus())===1,'single teacher management entry');
foreach($m->assetBundles() as $bundle)foreach(array_merge($bundle->styles(),$bundle->scripts()) as $file)lab_check(is_file(OJ_CONCEPT_LAB_PATH.$file),'own asset '.$file);
$count=0;foreach(OjConceptLab\Activities\Catalog::ITEMS as $id=>$item)$count+=count(OjConceptLab\Activities\Catalog::data($id));lab_check($count===156,'self-contained data bank');lab_check(!defined('EDU_GAMES_PATH'),'no Edu Games boot or runtime dependency');
$GLOBALS['test_options']['oj_concept_lab_closed']=['missing-values'];lab_check(!isset(OjConceptLab\Activities\Catalog::all()['missing-values'])&&isset(OjConceptLab\Activities\Catalog::all(true)['missing-values']),'public catalog hides closed activities');
lab_check(!L::can_learn()&&!L::can_manage(),'unprivileged shortcode denied');$GLOBALS['test_caps']=['oj_addon_'.L::LEARN];
$key=CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(L::LEARN);$GLOBALS['test_caps']=[$key];lab_check(L::can_learn()&&!L::can_manage(),'learner access without management');
$GLOBALS['test_caps']=['manage'.'_options'];lab_check(!L::can_learn()&&!L::can_manage(),'site administrator capability alone grants nothing');
$GLOBALS['test_caps']=[CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(L::MANAGE)];lab_check(L::can_manage()&&L::can_learn(),'publish management includes participation');
$audiences=[];foreach($m->capabilities() as $c)$audiences[$c->key()]=$c->audience();lab_check($audiences===[L::LEARN=>'learner',L::MANAGE=>'operator'],'participation and operator-level publish management only');
$GLOBALS['test_caps']=[];
define('EDU_GAMES_PATH',dirname(__DIR__,2).'/edu-games/');define('EDU_GAMES_FILE',EDU_GAMES_PATH.'edu-games.php');define('EDU_GAMES_VERSION',(require EDU_GAMES_PATH.'plugin-package.php')['version']);require EDU_GAMES_PATH.'src/Core/Autoloader.php';EduGames\Core\Autoloader::register();
function edu_games_registry(){static $r;return $r??=new EduGames\Games\Game_Module_Registry();}
foreach([[[L::class,'build'],[EduGames\Addon\Oj_Platform_Registration::class,'build']],[[EduGames\Addon\Oj_Platform_Registration::class,'build'],[L::class,'build']]] as $order)lab_check(count(lab_validate($order))===2,'both installation orders accepted');

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use EduGames\Games\Experience_Separation as Moved;
use EduGames\Frontend\Game_Access_Guard as Guard;
use OjConceptLab\Activities\Catalog;
require EDU_GAMES_PATH.'tests/fixtures/fake-school-gateway.php';
$gateway=new class extends Edu_Games_Fake_School_Gateway {
    public bool $unavailable=false;
    public function schoolKeysOf(int $userId): array {
        if ($this->unavailable) throw new RuntimeException('school lookup unavailable');
        return parent::schoolKeysOf($userId);
    }
};
$runtime=new class($gateway) implements Api\AddonSchoolRuntimeContextV1 {
    public string $status='disabled';
    public function __construct(private Api\AddonSchoolGatewayV1 $schools){}
    public function schools(): Api\AddonSchoolGatewayV1 {return $this->schools;}
    public function snapshot(): Api\AddonRuntimeSnapshotV1 {
        return new Api\AddonRuntimeSnapshotV1('oj-concept-lab',OJ_CONCEPT_LAB_VERSION,'>=2.18.0 <3.0.0','2.18.0','^1.17','1.17.0',$this->status,$this->status==='accepted'?'':'addon_runtime_unavailable','1',[],'link-test');
    }
    public function contexts(): Api\AddonContextGatewayV1 {throw new LogicException('unused');}
    public function aiTasks(): Api\AddonAiTaskGatewayV1 {throw new LogicException('unused');}
};
$request=new Api\AddonPageRequestV1('addon.edu_games.games',30,[],[],'ko_KR','link-test');
$hub=static fn():string=>(new EduGames\Addon\Public_Game_Hub_Page_Handler())->handle($request)->body();
$hasHub=static fn():bool=>str_contains($hub(),'href="'.Catalog::PATH.'"');
$learn=Api\AddonCapabilityKeyV1::wordpress(L::LEARN);$manage=Api\AddonCapabilityKeyV1::wordpress(L::MANAGE);
$GLOBALS['test_caps']=[$learn];$GLOBALS['test_options']['oj_concept_lab_closed']=[];
lab_check(!$hasHub() && L::public_url('missing-values')===null,'loaded and registered is not ready');
$ready=$entries[0]->onReadyCallback();$ready($runtime);
lab_check(!$hasHub(),'disabled runtime has no destination');
$runtime->status='accepted';$ready($runtime);
foreach ([[],[$manage]] as $caps) {
    $GLOBALS['test_caps']=$caps;
    lab_check(!$hasHub() && L::public_url('missing-values')===null,'no public route access without LEARN');
}
$GLOBALS['test_caps']=[$learn];$GLOBALS['test_user']=0;
lab_check(!$hasHub(),'guest has no hub link');$GLOBALS['test_user']=30;
$all=edu_games_registry()->all(false);
foreach ([false,true] as $open) {
    $gateway->defaults['activity_visibility|5']=['revision'=>1,'value'=>array_fill_keys(array_keys(Catalog::ITEMS),$open)];
    lab_check(!$hasHub(),'game hub never includes an experience link');
    foreach (Moved::MOVED as $id) {
        $handler=new EduGames\Addon\Game_Play_Page_Handler($id,$id,static fn()=>throw new LogicException('retired game ran'));
        $html=$handler->handle($request)->body();
        lab_check(str_contains($html,'기존 기록') && !str_contains($html,'href='),'old route '.$id);
        lab_check(Guard::pre_render_block(null,['blockName'=>$all[$id]['block']])===$html &&
            Guard::pre_do_shortcode_tag(null,$all[$id]['shortcode'],[],[])===$html &&
            Guard::pre_do_shortcode_tag(null,'oj_'.$all[$id]['shortcode'],[],[])===$html,'embeds match old route '.$id);
        lab_check(EduGames\Games\Game_Visibility::can_read_records($id) && !EduGames\Games\Game_Visibility::is_open($id),'history, not new scored play '.$id);
    }
}
$gateway->defaults['activity_visibility|5']['value']['missing-values']=false;
lab_check(!$hasHub() && L::public_url('missing-values')===null,'mixed school: hub open, closed activity hidden');
$GLOBALS['test_caps']=[$learn,$manage];
lab_check(L::public_url('missing-values')===Catalog::PATH.'/missing-values','manager with route permission may preview');
$GLOBALS['test_user']=40;$GLOBALS['test_caps']=[$learn];
lab_check(L::public_url('missing-values')===Catalog::PATH.'/missing-values','another school can open the same activity');
$gateway->unavailable=true;
lab_check(!$hasHub() && L::public_url('missing-values')===null,'unknown school openness does not advertise a link');
echo "$checks independent concept plugin registration and install-order checks passed\n";
