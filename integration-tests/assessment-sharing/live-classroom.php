<?php
declare(strict_types=1);

namespace TeachingTools\Addon\Seating {
    final class Runtime_Bridge {
        public static function contexts(): object {
            return new class {
                public function authorize(object $request): object {
                    return new class($request->contextId() === 'group:7') {
                        public function __construct(private bool $authorized) {}
                        public function isAllowed(): bool { return $this->authorized; }
                        public function snapshot(): self { return $this; }
                        public function lifecycleState(): string { return 'active'; }
                    };
                }
            };
        }
    }
}
namespace {
    use TeachingTools\Sessions\{Assessment_Designs,Tool_Session_Repository};
    use TeachingTools\Addon\Workspace_Provider;
    use CodingPanda\OjPlatform\Shared\AssessmentDependencies;

    $root = dirname(__DIR__,2);
    $platform = $root.'/oj-integration-rebuild/oj-platform';
    require $platform.'/src/Kernel/Autoloader.php';
    \CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);
    spl_autoload_register(static function(string $class) use ($root): void {
        if (str_starts_with($class,'TeachingTools\\')) require $root.'/teaching-tools/src/'.str_replace('\\','/',substr($class,14)).'.php';
    });
    require $root.'/oj-physical-computing/tests/lib/SqliteWpdb.php';
    const ARRAY_A='ARRAY_A', HOUR_IN_SECONDS=3600, DAY_IN_SECONDS=86400;
    function get_current_user_id(): int { return $GLOBALS['actor']; }
    function is_user_logged_in(): bool { return true; }
    function apply_filters($name,$providers) { return Assessment_Designs::providers($providers); }
    function current_user_can(string $cap): bool {
        return str_ends_with($cap, get_current_user_id() === 20 ? '_join' : '_host');
    }
    function wp_json_encode($data): string { return json_encode($data,JSON_THROW_ON_ERROR); }
    function current_time(...$args): string { return gmdate('Y-m-d H:i:s'); }
    function get_option($key,$default) { return $default; }
    function home_url($path) { return $path; }
    function add_query_arg($key,$value,$url) { return $url.'?'.$key.'='.$value; }
    function verify(bool $passed,string $name): void { if (!$passed) throw new \LogicException($name); }
    $wpdb = new class {
        public $db, $options='wp_options', $prefix='wp_';
        public function __construct() { $this->db=new \SqliteWpdb(false); }
        public function __call($name,$args) { return $this->db->$name(...$args); }
        public function __get($name) { return $this->db->$name; }
    };
    $wpdb->db->pdo->exec('CREATE TABLE wp_options(option_id INTEGER PRIMARY KEY, option_name TEXT UNIQUE,option_value TEXT,autoload TEXT);
        CREATE TABLE wp_teaching_tools_sessions(id INTEGER PRIMARY KEY,join_code TEXT,tool_type TEXT,mode TEXT,owner_user_id INT,context_type TEXT,context_id TEXT,state TEXT,share_design_ref TEXT,share_definition TEXT,status TEXT,created_at TEXT,updated_at TEXT,expires_at TEXT);
        CREATE TABLE wp_teaching_tools_session_hosts(session_id INT,user_id INT,role TEXT,created_at TEXT);
        CREATE TABLE wp_teaching_tools_session_participants(id INTEGER PRIMARY KEY,session_id INT,user_id INT,data TEXT,joined_at TEXT,updated_at TEXT)');
    $actor=1;
    $settings=['question'=>'게시 전 누구에게 확인할까요?', 'responseType'=>'choice','correctIndex'=>0,
        'options'=>['당사자','01'],'blockedWords'=>[],'moderationRequired'=>false,'responses'=>[['student'=>'PRIVATE']]];
    $original=Tool_Session_Repository::create(1,'quiz','live',$settings,'group','group:7');
    verify(is_array($original),'native session starts');
    $deps=new AssessmentDependencies();
    $files=[];
    $item=$deps->exportActivity(1,'teaching-tools','session:'.$original['id'].':g:7',0,$files);
    verify(!str_contains(wp_json_encode($item),'PRIVATE') && $item['definition']['settings']['correctIndex']===0,'question/options without responses');
    $actor=2;
    $copy=$deps->restoreActivity(2,$item,0,$files);
    $lookup=static fn($teacher,$groups) => Workspace_Provider::query(['actor_id'=>get_current_user_id(),'scope'=>'resolve','teacher'=>$teacher,'group_ids'=>$groups,'ref'=>$copy['ref']]);
    verify(($lookup(true,[])[0]['group_id'] ?? -1)===0,'recipient owns copy before starting');
    $actor=20;
    verify(!$lookup(false,[7]),'private copy cannot be opened by student');
    $actor=2;
    $ref=explode(':',$copy['ref'])[2];
    $originalSettings=Assessment_Designs::one(2,'quiz',$ref);
    verify(Assessment_Designs::matchingDesign(2,'quiz',$ref,['options'=>['당사자','1']]+$originalSettings) === null,'different numeric answer text detaches origin');
    $live=Tool_Session_Repository::create(2,'quiz','live',$settings,'group','group:7',[['id'=>20,'data'=>['autoEnrolled'=>true]]],$ref);
    verify($live && $live['share_design_ref']===$ref,'native recipient session remembers design');
    $actor=20;
    $target=$lookup(false,[7]);
    verify(($target[0]['ref'] ?? null)===$copy['ref'] && str_contains(urldecode($target[0]['url']),'session:'.$live['id'].':g:7')
        && !$lookup(false,[9]),'eligible student opens new live session in own group');
    $actor=2;
    $timed=Tool_Session_Repository::create(2,'timeattack','live',['remainingSeconds'=>1020,'problems'=>[['problemId'=>4,'title'=>'합']]],'group','group:7');
    verify(json_decode($timed['share_definition'],true)['minutes']===17,'original time frozen independently of the clock');
    echo "Teaching Tools live session -> portable activity -> private copy -> enrolled student verified.\n";
}
