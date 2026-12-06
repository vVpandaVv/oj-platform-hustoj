<?php
declare(strict_types=1);

use OjCodeArena\Database\Session_Repository;
use OjCodeArena\Rest\Controllers\Session_Controller;
use OjCodeArena\Support\{Game_Designs, Game_Server, Game_Settings};
use TeachingTools\Sessions\Assessment_Designs;
use TeachingTools\Rest\Controllers\Lesson_Template_Controller;

if (PHP_SAPI !== 'cli-server' || !getenv('OJ_SHARE_BROWSER_QA') || !isset($wpdb)) exit;
class WP_REST_Request extends ArrayObject {
    public function get_json_params(): array { return $this->getArrayCopy(); }
    public function get_param($key) { return $this[$key] ?? null; }
}
class WP_REST_Response { public function __construct(public $data,public $status=200) {} }
class WP_Error { public function __construct(public $code,public $message,public $data) {} }
function rest_ensure_response($v) { return $v; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function wp_strip_all_tags($s) { return strip_tags($s); }
function __($s) { return $s; }
function get_option($key,$default=null) { return $key==='oj_code_arena_settings' ? ['engine'=>'node','api_url'=>getenv('OJ_SHARE_ENGINE_URL'),'public_url'=>'ws://127.0.0.1','secret'=>str_repeat('a',48)] : $default; }
function untrailingslashit($s) { return rtrim($s,'/'); }
function set_transient(...$args) {}
function get_transient($key) { return false; }
function wp_remote_request($url,$args) {
    if ($url !== getenv('OJ_SHARE_ENGINE_URL').'/api/sessions' || !preg_match('~^http://127\.0\.0\.1:[0-9]+/api/sessions$~D',$url)) throw new LogicException('Expected loopback engine session route');
    $headers=[];
    foreach ($args['headers'] as $name=>$value) $headers[]=$name.': '.$value;
    $body=file_get_contents($url,false,stream_context_create(['http'=>['method'=>$args['method'],'timeout'=>5,'header'=>$headers,'content'=>$args['body'],'ignore_errors'=>true]]));
    $response=function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
    preg_match('~HTTP/\S+\s+(\d+)~',$response[0] ?? '',$m);
    return ['status'=>(int)($m[1] ?? 0),'body'=>$body];
}
function wp_remote_retrieve_response_code($res) { return $res['status']; }
function wp_remote_retrieve_body($res) { return $res['body']; }
define('MINUTE_IN_SECONDS',60);
function browserProviders($rows) {
    $rows=Game_Designs::providers($rows);
    // External OJ problem catalogue fixture. The real core mapper packages its returned definitions and assigns local IDs.
    $rows['oj-problem']=[
        'can_import'=>static fn($actor)=>current_user_can('teach'),
        'export'=>static function($actor,$ref){global $wpdb;$raw=$wpdb->get_var($wpdb->prepare('SELECT data FROM browser_problems WHERE id=%d',(int)$ref));if (!$raw) throw new DomainException('Missing fixture problem');return ['title'=>'합','definition'=>json_decode($raw,true),'files'=>[]];},
        'import'=>static function($actor,$data,$files){global $wpdb;$wpdb->insert('browser_problems',['data'=>json_encode($data)]);return ['ref'=>(string)$wpdb->insert_id,'url'=>'/oj-console/problems'];},
    ];
    return $rows;
}
function browserJson($value) {
    if ($value instanceof WP_REST_Response) $value=$value->data;
    if ($value instanceof WP_Error) {http_response_code($value->data['status']);$value=['message'=>$value->message];}
    header('Content-Type: application/json');echo wp_json_encode($value);exit;
}
$wpdb->sql->exec('CREATE TABLE IF NOT EXISTS browser_problems(id INTEGER PRIMARY KEY,data TEXT)');
$wpdb->sql->exec('CREATE TABLE IF NOT EXISTS wp_oj_code_arena_sessions(id INTEGER PRIMARY KEY,title TEXT,owner_id INTEGER,context_type TEXT,context_id TEXT,context_label TEXT,settings TEXT,status TEXT,created_at TEXT,updated_at TEXT)');
$request=new WP_REST_Request(json_decode(file_get_contents('php://input'),true) ?? []);
$post=$_SERVER['REQUEST_METHOD']==='POST';
if ($path==='/seed-browser') {
    $wpdb->insert('browser_problems',['data'=>wp_json_encode(['title'=>'합','statement'=>'두 정수의 합을 구하세요.','tests'=>[['in'=>'1 2','out'=>'3']]])]);
    $bank=['normal'=>[['code'=>'print(1)','tags'=>['수'] ],['code'=>'print(2)','tags'=>['글']]],'boss'=>[['code'=>'print(3)','tags'=>['글'],'input'=>'','answers'=>['3'],'title'=>'결과']]];
    $settings=Game_Settings::defaults();$settings['tags']=['수'];
    $row=(new Session_Repository())->create(['title'=>'선택 단원','owner_id'=>get_current_user_id(),'settings'=>$settings,'assessment_bank'=>$bank]);
    browserJson($row);
}
if (preg_match('~/assessment-designs/(quiz|timeattack)$~',$path,$m)) {
    $request['tool']=$m[1];
    browserJson($post ? Assessment_Designs::save($request) : Assessment_Designs::listing($request));
}
if (preg_match('~/lesson-templates(?:/(\d+))?$~',$path,$m)) {
    if (isset($m[1])) { $request['id']=$m[1];browserJson(Lesson_Template_Controller::show($request)); }
    browserJson($post ? Lesson_Template_Controller::create($request) : Lesson_Template_Controller::index());
}
if ($path==='/api/oj/problems') browserJson(['items'=>[['problemId'=>1,'title'=>'합']]]);
if ($path==='/arena/sessions') {
    if ($post) browserJson(Session_Controller::create($request));
    browserJson(['sessions'=>(new Session_Repository())->open_for_owner(get_current_user_id(),false),'designs'=>Game_Designs::listing(get_current_user_id()),'defaults'=>Game_Settings::defaults(),'tags'=>['글','수']]);
}
if (preg_match('~^/arena/sessions/(\d+)/ticket$~',$path,$m)) {
    $s=(new Session_Repository())->find((int)$m[1]);
    $ok=Game_Server::ensure($s,true);
    if ($ok!==true) browserJson($ok);
    browserJson(['ticket'=>'fixture']);
}
if ($path==='/api/contexts' || $path==='/arena/contexts') browserJson(['items'=>[],'contexts'=>[]]);
if (str_contains($path,'/records')) browserJson(['records'=>[]]);
