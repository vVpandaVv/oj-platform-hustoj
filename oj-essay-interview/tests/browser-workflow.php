<?php
declare(strict_types=1);

use OJ\EssayInterview\{InterviewAI, Rest, Store};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
const OJEI_STORE_FIXTURE_ONLY = true;
require __DIR__ . '/store.php';
require dirname(__DIR__) . '/src/Rest.php';

// Playwright supplies the UI request; registered callbacks use one private SQLite DB per example.
final class WP_REST_Request
{
    public function __construct(private array $url, private array $body, private array $query) {}
    public function get_url_params(): array { return $this->url; }
    public function get_json_params(): array { return $this->body; }
    public function get_param(string $name): mixed { return $this->query[$name] ?? null; }
}
function register_rest_route(string $namespace, string $path, array $endpoint): void
{
    $GLOBALS['endpoints'][] = [$endpoint['methods'], '~^' . $path . '$~D', $endpoint['callback']];
}
Rest::register();
$example = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
InterviewAI::$ai = true;
InterviewAI::$assist = static fn ($prompt, $query) => match (true) {
    str_contains($query, '정답') => '지금 떠오르는 생각부터 자기 말로 답해 보세요. 낯선 표현이나 답을 시작하는 방법은 물어봐도 좋아요.',
    str_contains($query, '과정') => '어떤 일이 일어나는 순서를 말해요.',
    default => '먼저 떠오르는 단어나 짧은 말부터 적어 보세요.',
};
InterviewAI::$asker = static function ($mode, $input) use ($example) {
    if ($mode !== 'adaptive_turn') {
        return [];
    }
    $answer = $input['lastAnswer'] ?? '';
    $first = $answer === $example['answers'][0];
    return ['responseType' => $first ? 'no_prior' : 'correct', 'level' => $first ? 0 : 3,
        'quote' => $first ? '' : $answer, 'unitVerdicts' => [], 'misconception' => 'none', 'newMisconception' => '',
        'covered' => [], 'acknowledge' => '', 'questionType' => 'clarify', 'support' => 1, 'followUp' => '', 'transition' => ''];
};
InterviewAI::$respond = static fn () => ['grade' => ['rubricVersion' => 2, 'items' => [['label' => $example['label'],
    'score' => $example['score'], 'max' => 10, 'reason' => '학생의 마지막 응답을 비교했습니다.',
    'evidence' => '3번 답변 · ' . $example['answers'][2], 'observed' => true]], 'total' => $example['score'], 'max' => 10]];

while (($input = fgets(STDIN)) !== false) {
    try {
        $req = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
        $actor = $req['actor'];
        $admin = $actor === 1;
        $result = Store::missing();
        if ($req['path'] === '/fixture/archive') {
            $id = deployed(1, '지난 학기 정보 평가', [['label' => '이전 기준', 'max' => 10]], 3, [3]);
            $wpdb->update('wp_oj_essay_targets', ['context_type' => 'group', 'context_id' => 'g1', 'label' => '동아리'], ['assignment_id' => $id]);
            $grade = wp_json_encode((InterviewAI::$respond)()['grade']);
            $messages = [];
            foreach ($example['questions'] as $i => $question) {
                $messages[] = ['role' => 'assistant', 'text' => $question];
                $messages[] = ['role' => 'student', 'text' => $example['answers'][$i]];
            }
            $wpdb->update('wp_oj_essay_sessions', ['status' => 'graded', 'turn' => count($example['questions']), 'transcript' => wp_json_encode($messages),
                'grade' => $grade, 'teacher_grade' => $grade, 'published_grade' => $grade, 'published_at' => gmdate('Y-m-d H:i:s')],
                ['assignment_id' => $id, 'student_id' => 3]);
            $result = ['id' => $id];
        } elseif ($req['path'] === '/fixture/examples') {
            $source = Store::row($req['body']['assignment'], 3);
            $policy = Store::policy($source);
            $legacy = deployed(1, '이전 배포', [['label' => '이전 기준', 'max' => 10]], 3, [3]);
            $normal = deployed(1, '일반 학생 단독 응시', $policy['criteria'], 3, [3]);
            $self = deployed(1, '교사 단독 응시', $policy['criteria'], 3, [1]);
            $wpdb->update('wp_oj_essay_assignments', ['settings' => $source['settings'], 'rubric' => $source['rubric']], ['id' => $self]);
            $result = compact('legacy', 'normal', 'self');
        } else {
            foreach ($endpoints as [$method, $pattern, $callback]) {
                if ($req['method'] === $method && preg_match($pattern, $req['path'], $matches)) {
                    $result = $callback(new WP_REST_Request($matches, $req['body'], $req['query']));
                    break;
                }
            }
        }
        $status = is_wp_error($result) ? $result->data['status'] : 200;
    } catch (Throwable $e) {
        $result = ['message' => $e->getMessage()];
        fwrite(STDERR, $e . "\n");
        $status = 500;
    }
    echo wp_json_encode(['status' => $status, 'body' => $result]) . "\n";
}
