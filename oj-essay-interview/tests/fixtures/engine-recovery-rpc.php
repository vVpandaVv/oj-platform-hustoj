<?php
declare(strict_types=1);

// Actual native callbacks/domain/SQLite; isolated WP middleware and provider receipt fixtures.
define('OJEI_RECOVERY_FIXTURE_ONLY', true);
require dirname(__DIR__) . '/engine-recovery.php';
require_once dirname(__DIR__, 2) . '/src/Rest.php';
use OJ\EssayInterview\{Store, Rest};
final class WP_REST_Request {
    public function __construct(private array $url, private array $body, private array $query) {}
    public function get_url_params(): array { return $this->url; }
    public function get_json_params(): array { return $this->body; }
    public function get_param(string $key): mixed { return $this->query[$key] ?? $this->body[$key] ?? null; }
}
function register_rest_route(string $namespace, string $pattern, array $endpoint): void {
    $GLOBALS['recoveryRoutes'][] = [$endpoint['methods'], '~^' . $pattern . '$~D', $endpoint['callback']];
}
$actor = 6; $admin = false; $workflowLearner = true;
$socratic = recoveryAssignment();
$fixed = deployed(1, '고정 질문 응답 유실 확인', $rubric, 1, [6]);
Rest::register();
while (($line = fgets(STDIN)) !== false) {
    try {
        $q = json_decode($line, true, flags: JSON_THROW_ON_ERROR); $actor = 6;
        $result = Store::missing();
        if ($q['path'] === '/fixture/context') $result = ['socratic'=>$socratic, 'fixed'=>$fixed];
        elseif ($q['path'] === '/fixture/new') $result = ['id'=>recoveryAssignment()];
        elseif ($q['path'] === '/fixture/inspect') $result = ['providerCalls'=>$runtime->providerCalls, 'requests'=>$runtime->requests,
            'rows'=>$wpdb->get_results('SELECT id,assignment_id,attempt,turn,status,transcript,started_at,deadline_at,grade FROM wp_oj_essay_sessions ORDER BY id', ARRAY_A)];
        elseif ($q['path'] === '/fixture/provider') {
            $runtime->badReview = $q['body']['badReview'] ?? false;
            $runtime->malformedOutput = $q['body']['malformedOutput'] ?? false;
            $runtime->uncertainMode = $q['body']['uncertainMode'] ?? null; $result = ['configured'=>true];
        } elseif ($q['path'] === '/fixture/expire') {
            $wpdb->update('wp_oj_essay_sessions',['started_at'=>gmdate('Y-m-d H:i:s',time()-2580),
                'deadline_at'=>gmdate('Y-m-d H:i:s',time()-180)],['assignment_id'=>(int)$q['body']['id'],'student_id'=>6]);$result=['expired'=>true];
        } elseif ($q['path'] === '/fixture/retake') {
            $row = Store::row($socratic, 6); $wpdb->insert('wp_oj_essay_sessions', ['assignment_id'=>$socratic, 'student_id'=>6,
                'attempt'=>(int)$row['attempt']+1,'target_id'=>$row['target_id'],'status'=>'assigned']); $result=['attempt'=>(int)$row['attempt']+1];
        } else foreach ($GLOBALS['recoveryRoutes'] as [$method, $pattern, $callback]) {
            if ($q['method'] === $method && preg_match($pattern, $q['path'], $matches)) {
                $result = $callback(new WP_REST_Request($matches, $q['body'] ?? [], $q['query'] ?? [])); break;
            }
        }
        $status = is_wp_error($result) ? $result->data['status'] : 200;
    } catch (Throwable $error) {
        $status = 500; $result = ['message'=>$error->getMessage()]; fwrite(STDERR, (string)$error . "\n");
    }
    echo wp_json_encode(['status'=>$status,'body'=>is_wp_error($result) ? ['code'=>$result->code,'message'=>$result->message,'data'=>$result->data] : $result]) . "\n";
}
