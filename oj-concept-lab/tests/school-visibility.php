<?php
declare(strict_types=1);
// D-013 phase 6b: activity visibility as a school default with manager
// versions, and the old-platform fallback. php tests/school-visibility.php
define('OJ_CONCEPT_LAB_PATH',dirname(__DIR__).'/');define('OJ_CONCEPT_LAB_FILE',OJ_CONCEPT_LAB_PATH.'oj-concept-lab.php');define('OJ_CONCEPT_LAB_VERSION','test');
require OJ_CONCEPT_LAB_PATH.'src/Core/Autoloader.php';OjConceptLab\Core\Autoloader::register();
// Shared in-memory school gateway (sibling Edu Games test fixture).
require dirname(__DIR__,2).'/edu-games/tests/fixtures/fake-school-gateway.php';
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjConceptLab\Activities\Catalog as C;
use OjConceptLab\Addon\Schools;
$options=['oj_concept_lab_closed'=>['privacy']];$user=0;$checks=0;$actions=[];
function lab_check(bool $v,string $m):void{global $checks;$checks++;if(!$v)throw new RuntimeException($m);}
function get_option($k,$d=false){global $options;return $options[$k]??$d;}
function update_option($k,$v,$a=null){global $options;$options[$k]=$v;return true;}
function get_current_user_id(){global $user;return $user;}
function do_action(...$a){global $actions;$actions[]=$a;}
function home_url($p=''){return $p;}
function rest_ensure_response($v){return $v;}
function esc_html($v){return htmlspecialchars((string)$v,ENT_QUOTES);}
function esc_url($v){return (string)$v;}
class WP_Error{public function __construct(public string $code,public string $message,public array $data=[]){}}
class WP_REST_Request{public function __construct(private string $method='GET',private ?array $json=null,private array $query=[]){}
    public function get_method(){return $this->method;}public function get_json_params(){return $this->json;}public function get_param($k){return $this->query[$k]??null;}}
$as=static function(int $id):void{global $user;$user=$id;C::flush();};
$post=static fn(array $closed,?int $school=null)=>OjConceptLab\Rest\Settings::run(new WP_REST_Request('POST',['closed'=>$closed]+($school===null?[]:['school'=>$school])));
$open=static fn(array $response):array=>array_keys(array_filter(array_map(static fn($a)=>$a['open'],$response['activities'])));

// Older platform: the site option.
Schools::reset(null);$as(11);
lab_check(!isset(C::all()['privacy']),'old platform reads the site option');
$r=$post(['binary-search']);lab_check($r['target']==='site'&&$options['oj_concept_lab_closed']===['binary-search']&&count($actions)===1,'old platform saves the site option and fires the hook');
$options['oj_concept_lab_closed']=['privacy'];

$gateway=new Edu_Games_Fake_School_Gateway();
Schools::reset(new class($gateway) implements Api\AddonSchoolRuntimeContextV1{
    public function __construct(private Api\AddonSchoolGatewayV1 $g){}
    public function schools():Api\AddonSchoolGatewayV1{return $this->g;}
    public function snapshot():Api\AddonRuntimeSnapshotV1{throw new LogicException('unused');}
    public function contexts():Api\AddonContextGatewayV1{throw new LogicException('unused');}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
});
$as(30);lab_check(!isset(C::all()['privacy'])&&isset(C::all()['binary-search']),'built-in value keeps behaviour');
// Manager who is not a school admin: own version.
$as(11);$r=$post([]);
lab_check($r['target']==='teacher'&&str_contains($r['bannerHtml'],'ojp-fork-banner')&&!isset($gateway->defaults['activity_visibility|5']),'manager saves own version; school default untouched');
lab_check($options['oj_concept_lab_closed']===['privacy']&&count($actions)===1,'site option untouched with the school API');
$as(11);lab_check(isset(C::all()['privacy']),'own version applies to that manager');
$as(30);lab_check(!isset(C::all()['privacy']),'learner follows the school default');
// School admin: school default.
$as(7);$r=$post(['binary-search']);
lab_check($r['target']==='school'&&!isset($r['bannerHtml'])&&$gateway->defaults['activity_visibility|5']['value']['privacy']===true&&$gateway->defaults['activity_visibility|5']['value']['binary-search']===false,'school admin saves the school default map');
lab_check(!in_array('binary-search',$open($r),true)&&in_array('privacy',$open($r),true),'response shows the edited value');
$as(30);lab_check(isset(C::all()['privacy'])&&!isset(C::all()['binary-search']),'learner follows the new school default');
$as(40);lab_check(!isset(C::all()['privacy'])&&isset(C::all()['binary-search']),'another school keeps the built-in value');
// Learner teachers (AddonLearnerTeachersV1): the version of a teacher who uses one reaches their students.
$taught=new Edu_Games_Fake_School_Gateway_With_Teachers();$taught->members[31]=[5];
$taught->defaults['activity_visibility|5']=['revision'=>1,'value'=>['privacy'=>false,'binary-search'=>false]];
$taught->variants['activity_visibility|5|11']=['value'=>['privacy'=>true,'binary-search'=>false],'active'=>true,'base'=>1];
$taught->variants['activity_visibility|5|12']=['value'=>['binary-search'=>true],'active'=>false,'base'=>1];
$taught->variants['activity_visibility|6|20']=['value'=>['binary-search'=>true],'active'=>true,'base'=>0];
Schools::reset(new class($taught) implements Api\AddonSchoolRuntimeContextV1{
    public function __construct(private Api\AddonSchoolGatewayV1 $g){}
    public function schools():Api\AddonSchoolGatewayV1{return $this->g;}
    public function snapshot():Api\AddonRuntimeSnapshotV1{throw new LogicException('unused');}
    public function contexts():Api\AddonContextGatewayV1{throw new LogicException('unused');}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
});
$as(30);lab_check(isset(C::all()['privacy'])&&!isset(C::all()['binary-search']),'learner gets the active teacher version; kept or other-school versions do not apply');
$as(31);lab_check(!isset(C::all()['privacy']),'learner without teachers follows the school default');
$fallback=$gateway;
Schools::reset(new class($fallback) implements Api\AddonSchoolRuntimeContextV1{
    public function __construct(private Api\AddonSchoolGatewayV1 $g){}
    public function schools():Api\AddonSchoolGatewayV1{return $this->g;}
    public function snapshot():Api\AddonRuntimeSnapshotV1{throw new LogicException('unused');}
    public function contexts():Api\AddonContextGatewayV1{throw new LogicException('unused');}
    public function aiTasks():Api\AddonAiTaskGatewayV1{throw new LogicException('unused');}
});
// Several schools: union.
$gateway->defaults['activity_visibility|6']=['revision'=>1,'value'=>['binary-search'=>true]];
$as(13);lab_check(isset(C::all()['binary-search']),'union over the manager\'s schools');
$r=OjConceptLab\Rest\Settings::run(new WP_REST_Request('GET',null,['school'=>6]));lab_check(in_array('binary-search',$open($r),true)&&!in_array('privacy',$open($r),true),'GET reads the chosen school');
// Renderer: save label and banner after the header.
function rest_url($p=''){return '/wp-json/'.$p;}function wp_create_nonce($a){return 'n';}function plugins_url($p='',$f=''){return '/p/'.$p;}
function wp_json_encode($v){return json_encode($v);}function esc_attr($v){return htmlspecialchars((string)$v,ENT_QUOTES);}function current_user_can($c){return false;}function is_user_logged_in(){return true;}
$as(11);$html=OjConceptLab\Frontend\Renderer::render('',true);
lab_check(str_contains($html,'내 버전으로 저장')&&preg_match('#</header><div data-cl-fork-banner><div class="ojp-fork-banner"#',$html)===1,'manager page: own-version save and banner right after the header');
$as(7);$html=OjConceptLab\Frontend\Renderer::render('',true);
lab_check(str_contains($html,'학교 기본값으로 저장')&&str_contains($html,'학교 기본값 v1를 고칩니다')&&!str_contains($html,'data-cl-fork-banner'),'school admin page edits the school default');
$as(13);$html=OjConceptLab\Frontend\Renderer::render('',true,6);
lab_check(str_contains($html,'aria-label="학교 선택"')&&str_contains($html,'<strong aria-current="true">새솔고</strong>')&&str_contains($html,'&quot;school&quot;:6'),'several schools: picker and chosen school');
echo "PASS: $checks concept lab school visibility checks.\n";
