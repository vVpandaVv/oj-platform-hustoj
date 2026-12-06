<?php
declare(strict_types=1);
require __DIR__.'/chat-context.php';
use EduGames\Games\Help_Catalog as H;
use CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextQueryV1 as Q;
$GLOBALS['chat_options']=[];$checks=0;
function help_check(bool $ok,string $label):void{global $checks;$checks++;if(!$ok)throw new RuntimeException($label);}
foreach(H::ids() as $id){
    $help=H::get($id);$context=$provider->context($query($id));
    help_check($context!==null&&count($context->sections())===7,'complete help context '.$id);
    help_check(array_slice($context->sections(),0,6)===H::sections($help),'same UI/chat content '.$id);
    help_check($context->visibility()==='public'&&$context->ownerUserId()===0,'no student ownership '.$id);
    help_check(count($help['controls'])>0&&count($help['steps'])>1&&count($help['scoring'])>0&&count($help['ending'])>0&&count($help['tips'])>0,'all help sections '.$id);
    $json=json_encode($help,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    help_check(!preg_match('/"(?:answerRule|correctIndex|sourceId|sessionToken|nonce|userId|state|solutions|pixels)"/',$json),'no runtime or answer bank '.$id);
    help_check(strlen($json)<20000,'bounded per-game payload '.$id);
}
help_check(count(H::ids())===10&&count(H::team_ids())===3,'nine games, previous practice, three team modes');
help_check(in_array('typing-rhythm',H::ids(),true)&&!in_array('typing-rhythm',H::team_ids(),true),'keybeat included as a personal game without changing the three team modes');
foreach(H::team_ids() as $id){
    $help=H::get($id,true);$context=$provider->context(new Q(7,H::page_key($id,true),'game',$id));
    help_check($context!==null&&$context->title()===$help['title'],'team context title '.$id);
    help_check(array_slice($context->sections(),0,6)===H::sections($help),'team UI/chat parity '.$id);
    help_check(str_ends_with($context->version(),'-team'),'team evidence version '.$id);
    help_check($context->version()!==$provider->context($query($id))->version(),'personal/team context separation '.$id);
    $GLOBALS['chat_options']['edu_games_closed_games']=[$id];
    help_check($provider->context(new Q(7,H::page_key($id,true),'game',$id))===null,'closed team rejected '.$id);
    $GLOBALS['chat_options']=[];
}
foreach([['addon.edu_games.games.binary-conversion','game','cipher-vault'],['addon.edu_games.binary_team','game','device-matching'],['addon.edu_games.games.code-typing','evaluation','code-typing']] as [$page,$type,$id])help_check($provider->context(new Q(7,$page,$type,$id))===null,'reject mismatched page/type');
help_check(H::get('outlier-detection')===null&&H::get('unknown')===null&&H::get('code-typing',true)===null,'moved/unknown/unsupported team absent');

class WP_Error{public function __construct(public string $code,public string $message,public array $data){}}
class WP_REST_Server{public const READABLE='GET',CREATABLE='POST';}
class WP_REST_Request implements ArrayAccess{
    public function __construct(private array $params){}
    public function offsetGet(mixed $key):mixed{return $this->params[$key]??null;}
    public function offsetExists(mixed $key):bool{return isset($this->params[$key]);}
    public function offsetSet(mixed $key,mixed $value):void{$this->params[$key]=$value;}
    public function offsetUnset(mixed $key):void{unset($this->params[$key]);}
}
function is_user_logged_in():bool{return $GLOBALS['help_logged_in']??true;}
function current_user_can($cap):bool{return $GLOBALS['help_can_play']??true;}
function rest_ensure_response($value){return $value;}
function register_rest_route($namespace,$route,$config){$GLOBALS['help_routes'][$route]=$config;}
use EduGames\Rest\Controllers\Games_Controller as API;
API::register_routes();$route=$GLOBALS['help_routes']['/games/(?P<game>[a-z0-9-]+)/help'];
help_check($route['methods']==='GET'&&is_callable($route['permission_callback']),'read-only permission-checked endpoint');
help_check(API::can_record_score(),'authorized help access');$GLOBALS['help_logged_in']=false;help_check(!API::can_record_score(),'anonymous help access denied');$GLOBALS['help_logged_in']=true;$GLOBALS['help_can_play']=false;help_check(!API::can_record_score(),'unprivileged help access denied');$GLOBALS['help_can_play']=true;
foreach(H::ids() as $id)help_check(API::help(new WP_REST_Request(['game'=>$id,'mode'=>'solo']))===H::get($id),'REST/UI parity '.$id);
foreach(H::team_ids() as $id)help_check(API::help(new WP_REST_Request(['game'=>$id,'mode'=>'team']))===H::get($id,true),'REST team parity '.$id);
$GLOBALS['chat_options']['edu_games_closed_games']=['cipher-vault'];
foreach([['cipher-vault','solo'],['cipher-vault','team'],['code-typing','team'],['outlier-detection','solo'],['unknown','solo']] as [$id,$mode])help_check(API::help(new WP_REST_Request(['game'=>$id,'mode'=>$mode])) instanceof WP_Error,'unavailable help '.$id.' '.$mode);
echo "PASS: $checks shared help, chatbot coverage, mode/privacy guard and REST permission contracts.\n";
