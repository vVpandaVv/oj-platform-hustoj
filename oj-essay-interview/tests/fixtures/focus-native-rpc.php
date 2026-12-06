<?php
declare(strict_types=1);

// Isolated SQLite and the existing native domain fixture. No operational WordPress/AI request.
const OJEI_STORE_FIXTURE_ONLY = true;
require dirname(__DIR__).'/store.php';
require_once dirname(__DIR__,2).'/src/Rest.php';
require_once dirname(__DIR__,3).'/oj-integration-rebuild/oj-platform/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__,3).'/oj-integration-rebuild/oj-platform');
use OJ\EssayInterview\{Store,Rest,Roster};

final class WP_REST_Request {
    public function __construct(private array $url,private array $body,private array $query) {}
    public function get_url_params():array { return $this->url; }
    public function get_json_params():array { return $this->body; }
    public function get_param(string $key):mixed { return $this->query[$key]??$this->body[$key]??null; }
}
function register_rest_route(string $namespace,string $pattern,array $endpoint):void {
    // WordPress authentication/nonce/role middleware is the explicit harness boundary;
    // callbacks and their native ownership/attempt/roster validation remain production code.
    $GLOBALS['focusNativeRoutes'][]=[$endpoint['methods'],'~^'.$pattern.'$~D',$endpoint['callback']];
}
$actor=1;$admin=true;$workflowLearner=true;
$id=deployed(1,'격리 응시 신호 통합 평가',$rubric,3,[2],['durationMinutes'=>40]);
Roster::$classes['group:g2']=[2];Roster::$down=false;
$wpdb->update('wp_oj_essay_targets',['context_type'=>'group','context_id'=>'g2'],['assignment_id'=>$id]);
$wpdb->update('wp_oj_essay_sessions',[
    'status'=>'active','started_at'=>gmdate('Y-m-d H:i:s'),'last_question_at'=>gmdate('Y-m-d H:i:s'),
    'turn'=>1,'transcript'=>wp_json_encode([['role'=>'assistant','text'=>'비교 조건과 그 까닭을 설명해 주세요.']]),
],['assignment_id'=>$id,'student_id'=>2]);
$first=Store::row($id,2);$target=(int)$first['target_id'];$firstId=(int)$first['id'];
$initial=$wpdb->get_row('SELECT * FROM wp_oj_essay_sessions WHERE id='.$firstId,ARRAY_A);
Rest::register();
while(($line=fgets(STDIN))!==false) {
    try {
        $q=json_decode($line,true,flags:JSON_THROW_ON_ERROR);$actor=$q['actor'];$admin=$actor===1;
        if(!in_array($actor,[1,2],true))throw new RuntimeException('Fixture actor not allowed');
        $result=Store::missing();
        if($q['path']==='/fixture/context')$result=['assignment'=>$id,'target'=>$target,'student'=>2];
        elseif($q['path']==='/fixture/inspect') {
            $sessions=$wpdb->get_results('SELECT * FROM wp_oj_essay_sessions ORDER BY attempt',ARRAY_A);
            $events=$wpdb->get_results('SELECT id,session_id,event_name,event_key FROM wp_oj_essay_events ORDER BY id',ARRAY_A);
            $current=Store::row($id,2);
            $result=['sessions'=>$sessions,'events'=>$events,'currentAttempt'=>(int)$current['attempt'],
                'firstSessionUnchanged'=>$initial===$wpdb->get_row('SELECT * FROM wp_oj_essay_sessions WHERE id='.$firstId,ARRAY_A)];
        } elseif($q['path']==='/fixture/retake'&&$actor===1) {
            $wpdb->insert('wp_oj_essay_sessions',['assignment_id'=>$id,'student_id'=>2,'attempt'=>2,'target_id'=>$target,
                'status'=>'active','started_at'=>gmdate('Y-m-d H:i:s'),'last_question_at'=>gmdate('Y-m-d H:i:s'),
                'turn'=>1,'transcript'=>wp_json_encode([['role'=>'assistant','text'=>'새 회차에서 비교 근거를 설명해 주세요.']])]);
            $result=['attempt'=>2,'sessionId'=>$wpdb->insert_id];
        } else {
            foreach($GLOBALS['focusNativeRoutes'] as [$method,$pattern,$callback]) {
                if($q['method']===$method&&preg_match($pattern,$q['path'],$matches)) {
                    $result=$callback(new WP_REST_Request($matches,$q['body']??[],$q['query']??[]));break;
                }
            }
        }
        $status=is_wp_error($result)?$result->data['status']:200;
    } catch(Throwable $error) {
        $status=500;$result=['message'=>$error->getMessage()];fwrite(STDERR,(string)$error."\n");
    }
    echo wp_json_encode(['status'=>$status,'body'=>is_wp_error($result)?['code'=>$result->code,'message'=>$result->message]:$result])."\n";
}
