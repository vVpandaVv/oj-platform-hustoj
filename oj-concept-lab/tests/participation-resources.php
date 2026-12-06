<?php
declare(strict_types=1);
define('OJ_CONCEPT_LAB_PATH',dirname(__DIR__).'/');define('OJ_CONCEPT_LAB_FILE',OJ_CONCEPT_LAB_PATH.'oj-concept-lab.php');
require OJ_CONCEPT_LAB_PATH.'src/Core/Autoloader.php';OjConceptLab\Core\Autoloader::register();
$core=dirname(__DIR__,2).'/oj-integration-rebuild/oj-platform';require $core.'/src/Kernel/Autoloader.php';CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
use OjConceptLab\Addon\{ParticipationResources as Resources,PracticeTemplates,Registration,Schools};
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
$actor=1;$posts=[];
function get_current_user_id():int{return $GLOBALS['actor'];}function is_user_logged_in():bool{return true;}
function current_user_can(string $cap):bool{return in_array($cap,[AddonCapabilityKeyV1::wordpress(Registration::LEARN),'oj_access_console'],true)||($GLOBALS['actor']===1&&$cap===AddonCapabilityKeyV1::wordpress(Registration::MANAGE));}
function get_option($key,$default=false):mixed{return $key==='oj_concept_lab_closed'?[]:$default;}
function home_url(string $s=''):string{return $s;}function do_action(...$a):void{}function is_wp_error($v):bool{return false;}
function wp_create_nonce(string $key):string{return hash('sha256',get_current_user_id().':'.$key);}function wp_verify_nonce(string $nonce,string $key):bool{return hash_equals(wp_create_nonce($key),$nonce);}
function get_post(int $id):?object{return $GLOBALS['posts'][$id]??null;}
function wp_insert_post(array $data,...$args):int{$id=count($GLOBALS['posts'])+1;$GLOBALS['posts'][$id]=(object)(['ID'=>$id]+$data);return $id;}
$wpdb=new class{public string $posts='wp_posts',$last_error='';public function prepare($sql,...$a):string{return str_replace(['%d','%s'],[(string)($a[0]??0),"'".($a[1]??'')."'"],$sql);}public function get_results($sql,$mode):array{$rows=[];foreach($GLOBALS['posts'] as $post)if($post->post_author===get_current_user_id())$rows[]=['ID'=>$post->ID,'post_title'=>$post->post_title];return $rows;}};
define('ARRAY_A','ARRAY_A');Schools::reset(null);$checks=0;
$check=static function(bool $ok,string $why)use(&$checks):void{if(!$ok)throw new RuntimeException($why);++$checks;echo "RESOURCE OK $why\n";};
$reject=static function(callable $fn,int $status)use($check):void{try{$fn();}catch(DomainException $e){$check($e->getCode()===$status,'Exact denial '.$status);return;}throw new RuntimeException('Expected denial');};
$choices=Resources::query(1,[],'choices',['query'=>['limit'=>3]]);$check(count($choices['items'])===3&&$choices['nextCursor']==='3','Bounded teacher built-in picker');
$item=$choices['items'][0];$ref=array_intersect_key($item,array_flip(['source','kind','id','revision','operations']));
$request=['kind'=>'route','key'=>'addon.oj_concept_lab.activity.'.str_replace('-','_',$ref['id']),'method'=>'GET','query'=>[]];
$check(Resources::query(1,$ref,'request',['request'=>$request])['requestAllowed'],'Exact native concept activity route');
$request['key']='addon.oj_concept_lab.activity.another';$check(!Resources::query(1,$ref,'request',['request'=>$request])['requestAllowed'],'No unrelated activity exception');
$request['key']='addon.oj_concept_lab.manage';$check(!Resources::query(1,$ref,'request',['request'=>$request])['requestAllowed'],'Teacher management is never a selected learner tool');
$host=PracticeTemplates::host();$start=PracticeTemplates::snapshot(1,'concept:'.$ref['id']);$start['initial']=['example'=>'0'];$saved=$host->saveStart(1,$start);$designId=substr($saved['ref'],7);
$design=Resources::query(1,['kind'=>'design','id'=>$designId],'resolve')['resource'];$check($design['revision']!==$ref['revision'],'Saved private start has its own full engine/start revision');
$actor=2;$reject(static fn()=>Resources::query(2,$design,'open'),403);
$rows=$host->workspace(['actor_id'=>2,'teacher'=>false,'scope'=>'resolve','class_id'=>31,'ref'=>$saved['ref']]);
$proof=$design+['classId'=>31,'ref'=>$saved['ref'],'ownerId'=>1,'url'=>$rows[0]['url'],'parentContext'=>['source'=>'core-classes','assignment'=>'31','deployment'=>'workspace','student'=>2,'attempt'=>'native-1']];
$opened=Resources::query(2,$design,'open',['authorizedParentResource'=>$proof]);$check($opened['url']===$rows[0]['url'],'Authoritative parent proof preserves original student ticket URL without minting a new nonce');
parse_str(parse_url($rows[0]['url'],PHP_URL_QUERY),$params);$request=['kind'=>'route','key'=>'addon.oj_concept_lab.activity.'.str_replace('-','_',$ref['id']),'method'=>'GET','query'=>$params];
$check(Resources::query(2,$design,'request',['authorizedParentResource'=>$proof,'request'=>$request])['requestAllowed'],'Exact proof-backed native page and original ticket are allowed');
$request['query']['lab_ref']='design:999';$check(!Resources::query(2,$design,'request',['authorizedParentResource'=>$proof,'request'=>$request])['requestAllowed'],'A different private design cannot borrow the proof');
$bad=$proof;$bad['parentContext']['student']=9;$reject(static fn()=>Resources::query(2,$design,'open',['authorizedParentResource'=>$bad]),403);
$bad=$proof;$bad['parentContext']['source']='edu-games';$reject(static fn()=>Resources::query(2,$design,'open',['authorizedParentResource'=>$bad]),403);
$bad=$proof;$bad['parentContext']['assignment']='32';$reject(static fn()=>Resources::query(2,$design,'open',['authorizedParentResource'=>$bad]),403);
$bad=$proof;$bad['revision']='another';$reject(static fn()=>Resources::query(2,$design,'open',['authorizedParentResource'=>$bad]),403);
$bad=$proof;$bad['url']=str_replace('lab_ticket=','lab_ticket=invalid',$bad['url']);
try{Resources::query(2,$design,'open',['authorizedParentResource'=>$bad]);throw new RuntimeException('Expected invalid nonce rejection');}catch(DomainException){$check(true,'Original native pageState nonce validation remains enforced');}
$check(Resources::collector(2)==='','No parent participation never creates a concept attempt');
echo "Concept participation resources: $checks native template/ACL checks passed.\n";
