<?php
declare(strict_types=1);

/** Loopback fixture for the real multipart sharing endpoint and native quiz/lesson providers. */
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !getenv('OJ_SHARE_TEST_DIR')) { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$judge = str_starts_with($_SERVER['REQUEST_URI'], '/judge/');
$core = $root.($judge ? '/oj-platform-judge0' : '/oj-integration-rebuild/oj-platform');
require $core.'/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($core);
spl_autoload_register(static function($class) use ($root) {
    if (str_starts_with($class,'OjCodeArena\\')) {
        $file = $root.'/oj-code-arena/src/'.str_replace('\\','/',substr($class,12)).'.php';
        if (is_file($file)) require $file;
    } elseif (str_starts_with($class,'TeachingTools\\')) {
        $file = $root.'/teaching-tools/src/'.str_replace('\\','/',substr($class,14)).'.php';
        if (is_file($file)) require $file;
    }
});
define('ARRAY_A','ARRAY_A'); define('DAY_IN_SECONDS',86400);
function get_current_user_id() { return (int)($_SERVER['HTTP_X_TEACHER'] ?? 0); }
function is_user_logged_in() { return get_current_user_id()>0; }
function current_user_can($cap) { return in_array(get_current_user_id(),[1,2],true); }
function check_ajax_referer($action,$field,$die) { return ($_POST[$field]??'')==='fixture-nonce'; }
function sanitize_file_name($v) { return $v; }
function wp_json_encode($v) { return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); }
function add_query_arg($key,$value,$url) { return $url.'?'.rawurlencode($key).'='.rawurlencode((string)$value); }
function home_url($url) { global $judge; return ($judge ? '/judge':'/primary').$url; }
function current_time($format,$utc=false) { return gmdate('Y-m-d H:i:s'); }
function wp_validate_redirect($u,$default) { return preg_match('~^/(?:judge|primary)/oj-console/~',$u) ? $u : $default; }
function nocache_headers() {}
function get_temp_dir() { return getenv('OJ_SHARE_TEST_DIR'); }
function wp_salt($scheme) { return hash('sha256',get_temp_dir().'|'.$scheme); }
function wp_upload_dir($time=null,$create=true) {
    global $judge;
    return ['basedir'=>get_temp_dir().($judge?'/judge-uploads':'/primary-uploads'),'error'=>false];
}
function do_action($name,...$args) { foreach ($GLOBALS['handlers'][$name] ?? [] as $handler) $handler(...$args); }
function wp_next_scheduled($hook,$args) {return false;}
function wp_schedule_single_event(...$args) {}
function add_action($key,$callback) { $GLOBALS['handlers'][$key][] = $callback; }
function remove_action($key,$callback) {
    $i=array_search($callback,$GLOBALS['handlers'][$key] ?? [],true);
    if ($i!==false) unset($GLOBALS['handlers'][$key][$i]);
}
function add_filter($key,$callback,$priority) { $GLOBALS['filters'][$key][$priority][]=$callback; }
function remove_filter($key,$callback,$priority) { unset($GLOBALS['filters'][$key][$priority][array_search($callback,$GLOBALS['filters'][$key][$priority],true)]); }
function apply_filters($key,$value) {
    if ($key !== 'oj_assessment_share_providers_v2') return $value;
    $value = \TeachingTools\Sessions\Assessment_Designs::providers($value);
    if (function_exists('browserProviders')) $value=browserProviders($value);
    if (isset($_GET['omit_quiz'])) unset($value['teaching-tools-quiz']);
    if (isset($_GET['new_quiz'])) $value['teaching-tools-quiz']['share_schema']=2;
    if (isset($_GET['third_party'])) {
        $value['test-extension']=['can_import'=>static fn()=>true,'import'=>static fn()=>[],
            'export'=>static function($actor,$ref) {
                $registered=apply_filters('oj_assessment_share_providers_v2',[]);
                return $registered['teaching-tools-quiz']['export']($actor,$ref);
            }];
    }
    foreach ($GLOBALS['filters'][$key] ?? [] as $group) foreach ($group as $callback) $value=$callback($value);
    return $value;
}
function wp_send_json_error($data,$status) { http_response_code($status); header('Content-Type: application/json'); echo wp_json_encode(['success'=>false,'data'=>$data]); exit; }
function wp_send_json_success($data) { header('Content-Type: application/json'); echo wp_json_encode(['success'=>true,'data'=>$data]); exit; }

final class ShareFixtureDatabase {
    public string $prefix='wp_', $options='wp_options', $last_error='';
    public int $insert_id=0;
    public PDO $sql;
    public function __construct(string $file) {
        $this->sql = new PDO('sqlite:'.$file, options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->sql->exec('CREATE TABLE IF NOT EXISTS wp_options (option_id INTEGER PRIMARY KEY, option_name TEXT UNIQUE,option_value TEXT,autoload TEXT)');
        $this->sql->exec('CREATE TABLE IF NOT EXISTS wp_teaching_tools_lesson_templates (id INTEGER PRIMARY KEY, owner_user_id INTEGER,name TEXT,steps TEXT,created_at TEXT,updated_at TEXT)');
    }
    public function prepare(string $s,...$args): string { $i=0; return preg_replace_callback('/%[sd]/',function($m)use(&$i,$args){$a=$args[$i++];return $m[0]==='%d'?(string)(int)$a:$this->sql->quote((string)$a);},$s); }
    public function query(string $s): int {
        if ($s==='SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') return 0;
        if ($s==='START TRANSACTION WITH CONSISTENT SNAPSHOT') $s='BEGIN';
        if ($s==='START TRANSACTION') $s='BEGIN IMMEDIATE';
        return $this->sql->exec(str_replace('ON DUPLICATE KEY UPDATE option_name=VALUES(option_name)','ON CONFLICT(option_name) DO NOTHING',$s));
    }
    public function get_var(string $s) { $v=$this->sql->query(str_replace(' FOR UPDATE','',$s))->fetchColumn(); return $v===false || $v==='' ? null:$v; }
    public function get_row(string $s,$mode) { return $this->sql->query(str_replace(' FOR UPDATE','',$s))->fetch(PDO::FETCH_ASSOC) ?: null; }
    public function esc_like(string $s) { return addcslashes($s,'_%\\'); }
    public function get_results(string $s,$mode) {
        $query=preg_replace("/(LIKE '(?:[^']|'')*')/i", "$1 ESCAPE '\\\\'", $s);
        return $this->sql->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }
    public function insert(string $table,array $values,...$formats): int {
        $q=$this->sql->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')');
        $q->execute(array_values($values)); $this->insert_id=(int)$this->sql->lastInsertId(); return $q->rowCount();
    }
    public function update(string $table,array $values,array $where): int {
        $q=$this->sql->prepare('UPDATE '.$table.' SET '.implode('=?,',array_keys($values)).'=? WHERE '.implode('=? AND ',array_keys($where)).'=?');
        $q->execute(array_merge(array_values($values),array_values($where))); return $q->rowCount();
    }
}
$wpdb = new ShareFixtureDatabase(get_temp_dir().($judge ? '/judge.sqlite':'/primary.sqlite'));
$path=parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (getenv('OJ_SHARE_BROWSER_QA')) require __DIR__.'/browser-fixture.php';
if (str_ends_with($path,'/client.js')) { header('Content-Type: application/javascript'); readfile($core.'/resources/ui/js/assessment-share.js'); exit; }
if (str_ends_with($path,'/ui') || str_contains($path,'/oj-console/')) {
    $base = $judge ? '/judge':'/primary';
    $lesson = (int)$wpdb->get_var('SELECT id FROM '.\TeachingTools\Database\Installer::lesson_templates_table().' ORDER BY id DESC LIMIT 1');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="ko"><head><script src="'.$base.'/client.js" data-endpoint="'.$base.'/action" data-nonce="fixture-nonce"></script></head><body><main><button data-oj-share-kind="teaching-tools-quiz">평가 업로드</button>';
    if ($lesson) echo '<button data-oj-share-kind="teaching-tools-lesson" data-oj-share-ref="'.$lesson.'">평가 다운로드</button>';
    echo '</main></body></html>'; exit;
}
if (str_ends_with($path,'/seed')) {
    $native = \TeachingTools\Sessions\Assessment_Designs::providers([]);
    $actor = get_current_user_id();
    $data=['title'=>'동의 확인','question'=>'공개 전에 누구에게 확인하나요?','responseType'=>'choice',
        'moderationRequired'=>true,'blockedWords'=>[],'options'=>['당사자','서비스 회사'],'correctIndex'=>0];
    $child = $native['teaching-tools-quiz']['import']($actor,['settings'=>$data,'problems'=>[]],[]);
    $lesson = \TeachingTools\Sessions\Lesson_Template_Repository::save($actor,'디지털 문화',[
        ['text'=>'상황 읽기','mode'=>'solo','minutes'=>7,'done'=>true,'activity'=>'quiz:'.$child['ref']],
        ['text'=>'선택 이유 공유','mode'=>'pair','minutes'=>4,'done'=>true,'activity'=>'quiz:'.$child['ref']],
    ]);
    wp_send_json_success(['lesson'=>$lesson['id'],'quiz'=>$child['ref']]);
}
if (str_ends_with($path,'/count')) { wp_send_json_success(['lessons'=>(int)$wpdb->get_var('SELECT COUNT(*) FROM '.\TeachingTools\Database\Installer::lesson_templates_table()),'quizzes'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'teaching_tools_design_%'")]); }
\CodingPanda\OjPlatform\Kernel\WordPress\AssessmentSharing::handle();
