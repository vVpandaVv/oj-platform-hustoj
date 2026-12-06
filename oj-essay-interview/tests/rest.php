<?php
declare(strict_types=1);

namespace OJ\EssayInterview\Core {
    final class Plugin {
        public const TEACH = 'oj_essay_interview_teach';
        public const LEARN = 'oj_essay_interview_learn';
        public static function runtime(): object { return (object) []; }
        public static function databaseReady(): bool { return true; }
    }
}
namespace OJ\EssayInterview {
    /** Each fake records the method and arguments so the test can check what the route passed on. */
    trait Recorder {
        public static function __callStatic(string $name, array $args): array { return [static::class . '::' . $name, ...$args]; }
    }
    final class Authoring { use Recorder; }
    final class Deployment { use Recorder; }
    final class DeploymentReport { use Recorder; }
    final class StudentNotes { use Recorder; }
    final class Grading { use Recorder; }
    final class Store {
        use Recorder;
        public static bool $socratic = false;
        public static function row(int $assignment, int $student): array { return ['mode' => self::$socratic ? 'socratic' : 'fixed']; }
        public static function isSocratic(array $row): bool { return $row['mode'] === 'socratic'; }
    }
    final class Roster { use Recorder; }
}
namespace {
    use OJ\EssayInterview\Rest;

    require dirname(__DIR__, 2) . '/oj-platform-judge0/src/AddonApi/V1/Internal/ValueValidator.php';
    require dirname(__DIR__, 2) . '/oj-platform-judge0/src/AddonApi/V1/AddonCapabilityKeyV1.php';
    require dirname(__DIR__) . '/src/Rest.php';
    require dirname(__DIR__) . '/src/FocusSignals.php';
    require dirname(__DIR__) . '/src/AssignmentInput.php';

    class WP_Error {
        public function __construct(public string $code, public string $message, public array $data) {}
    }
    class WP_REST_Request {
        public function __construct(public array $body = [], public string $nonce = 'ok', public array $url = ['id' => 7]) {}
        public function get_param(string $key): mixed { return $this->body[$key] ?? null; }
        public function get_json_params(): array { return $this->body; }
        public function get_url_params(): array { return $this->url; }
        public function get_header(string $key): string { return $this->nonce; }
    }
    function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
    function get_current_user_id(): int { return $GLOBALS['actor']; }
    function is_user_logged_in(): bool { return get_current_user_id() > 0; }
    function wp_verify_nonce(string $nonce, string $action): bool { return $nonce === 'ok' && $action === 'wp_rest'; }
    function current_user_can(string $cap): bool { return $cap === $GLOBALS['cap']; }
    function register_rest_route(string $ns, string $path, array $endpoint): void {
        $GLOBALS['routes'][$endpoint['methods'] . ' ' . $path] = $endpoint;
    }
    function check(bool $condition, string $message): void {
        if (!$condition) { throw new RuntimeException('Failed: ' . $message); }
    }
    $teach = 'oj_addon_oj_essay_interview_teach';
    $learn = 'oj_addon_oj_essay_interview_learn';
    Rest::register();
    $prefix = '/assignments/(?P<id>[1-9][0-9]*)';
    $teacherRoutes = ['POST /assignments', 'GET /contexts', 'GET /roster', "GET {$prefix}/detail", "GET {$prefix}/submissions", "POST {$prefix}/content",
        "POST {$prefix}/criteria", "POST {$prefix}/design", "POST {$prefix}/copy", "POST {$prefix}/archive", "POST {$prefix}/preview",
        "POST {$prefix}/deploy", "POST {$prefix}/targets/(?P<target>[1-9][0-9]*)", "GET {$prefix}/monitor", "POST {$prefix}/grades",
        "POST {$prefix}/confirm", "POST {$prefix}/publish", "POST {$prefix}/feedback-approval", "GET {$prefix}/report-sheets", "POST {$prefix}/finalize", "POST {$prefix}/retake", "GET {$prefix}/scores",
        'GET /library', 'POST /library', 'POST /library/(?P<item>[1-9][0-9]*)/remove', 'GET /library/(?P<item>[1-9][0-9]*)/sharing', "POST {$prefix}/import", "POST {$prefix}/settings",
        "POST {$prefix}/ai/(?P<kind>units|rubric|blueprint)", "POST {$prefix}/rehearse", "POST {$prefix}/persona-preview", "GET {$prefix}/analysis", "POST {$prefix}/summary",
        "POST {$prefix}/figures", "POST {$prefix}/figures/(?P<figure>[1-9][0-9]*)", "POST {$prefix}/figures/(?P<figure>[1-9][0-9]*)/remove",
        "POST {$prefix}/figures/(?P<figure>[1-9][0-9]*)/describe"];
    $learnerRoutes = ["GET {$prefix}/session", "POST {$prefix}/help", "POST {$prefix}/advance", "POST {$prefix}/events",
        "POST {$prefix}/rephrase", "POST {$prefix}/reflection", "POST {$prefix}/stop"];
    $target = "{$prefix}/targets/(?P<target>[1-9][0-9]*)";
    array_push($teacherRoutes, "GET {$target}/submissions", "GET {$target}/report", "POST {$target}/report",
        "GET {$target}/report/evidence", "GET {$target}/report/download");
    array_push($teacherRoutes, "GET {$prefix}/note-options", "POST {$prefix}/note-options",
        "GET {$target}/notes/(?P<student>[1-9][0-9]*)", "POST {$target}/notes/(?P<student>[1-9][0-9]*)", "POST {$target}/notes/approve");
    $request = new WP_REST_Request(['view' => 'teacher']);
    $GLOBALS['actor'] = 23;
    $GLOBALS['cap'] = $learn;
    foreach ($teacherRoutes as $route) {
        check(isset($GLOBALS['routes'][$route]) && $GLOBALS['routes'][$route]['permission_callback']($request) === false, 'student blocked from ' . $route);
    }
    foreach ($learnerRoutes as $route) {
        check($GLOBALS['routes'][$route]['permission_callback']($request) === true, 'student allowed ' . $route);
    }
    check($GLOBALS['routes']['GET /assignments']['permission_callback']($request) === false, 'student cannot list teacher assignments');
    check($GLOBALS['routes']["GET {$prefix}/figures/(?P<figure>[1-9][0-9]*)"]['permission_callback']($request) === true, 'students may request figure images (ownership checked inside)');
    $GLOBALS['cap'] = $teach;
    foreach ($teacherRoutes as $route) {
        check($GLOBALS['routes'][$route]['permission_callback']($request) === true, 'teacher allowed ' . $route);
    }
    $GLOBALS['cap'] = 'manage' . '_options';
    foreach (array_keys($GLOBALS['routes']) as $route) {
        check($GLOBALS['routes'][$route]['permission_callback']($request) === false, 'site administrator capability alone does not open ' . $route);
    }
    $GLOBALS['cap'] = $teach;
    check($GLOBALS['routes']['POST /assignments']['permission_callback'](new WP_REST_Request([], 'expired')) instanceof WP_Error, 'nonce required');

    // The actor always comes from the session, never from the body.
    $forged = new WP_REST_Request(['id' => 888, 'target' => 777, 'teacher' => 999], 'ok', ['id' => 7, 'target' => 5]);
    foreach (['report', 'reportEvidence', 'downloadReport', 'saveReport', 'submissions'] as $method) {
        check(array_slice(Rest::$method($forged), 1, 3) === [7, 23, 5], $method . ' uses URL scope and authenticated actor');
    }
    check(Rest::assessmentSubmissions($forged) === ['OJ\EssayInterview\DeploymentReport::submissions',7,23,777],
        'Assessment read binds URL assignment and authenticated actor; explicit query target is validated');
    check(Rest::assessmentSubmissions(new WP_REST_Request(['target'=>'x'])) instanceof WP_Error,
        'Assessment read rejects invalid target instead of falling back to the whole assessment');
    $persona = ['subject' => '과학', 'tone' => 'friendly'];
    check(Rest::create(new WP_REST_Request(['title' => '열의 이동', 'teacher' => 999, 'persona' => $persona])) === ['OJ\EssayInterview\Authoring::create', 23, '열의 이동', $persona], 'draft owner is the current teacher');
    check(Rest::personaPreview(new WP_REST_Request(['questions' => ['어떨까요?']])) === ['OJ\EssayInterview\Authoring::personaPreview', 7, 23, ['어떨까요?']], 'preview uses current teacher');
    check(Rest::create(new WP_REST_Request([])) instanceof WP_Error, 'draft title required');
    $body = ['title' => '평가', 'revision' => 3, 'teacher' => 999];
    check(Rest::content(new WP_REST_Request($body)) === ['OJ\EssayInterview\Authoring::saveContent', 7, 23, $body], 'content saved for route and actor');
    check(Rest::criteria(new WP_REST_Request($body))[1] === 7 && Rest::design(new WP_REST_Request($body))[2] === 23, 'criteria and design use route and actor');
    check(Rest::archive(new WP_REST_Request(['archived' => 'yes'])) instanceof WP_Error && Rest::archive(new WP_REST_Request(['archived' => true]))[3] === true, 'archive flag is boolean');
    check(Rest::target(new WP_REST_Request(['close' => true], 'ok', ['id' => 7, 'target' => 5])) === ['OJ\EssayInterview\Deployment::updateTarget', 7, 23, 5, ['close' => true]], 'target route');
    check(Rest::monitor(new WP_REST_Request(['student' => 'x'])) instanceof WP_Error, 'student filter must be numeric');
    check(Rest::monitor(new WP_REST_Request(['student' => '12', 'attempt' => '2'])) === ['OJ\EssayInterview\Grading::progress', 7, 23, ['student' => 12, 'attempt' => 2]], 'monitor detail query');
    check(Rest::monitor(new WP_REST_Request(['rosterScope'=>'current'])) === ['OJ\EssayInterview\Grading::progress',7,23,['student'=>0,'rosterScope'=>'current']]
        && Rest::monitor(new WP_REST_Request(['rosterScope'=>'all'])) instanceof WP_Error,
        'Only explicit current roster projection is accepted; legacy default remains unchanged');
    check(array_slice(Rest::submissions(new WP_REST_Request(['student'=>'12','attempt'=>'2'],'ok',['id'=>7,'target'=>5])),1)
        === [7,23,5,false,12,2], 'Transcript request preserves URL target and explicit student attempt');
    check(Rest::grade(new WP_REST_Request(['student' => '12'])) instanceof WP_Error, 'graded student must be an integer');
    check(Rest::grade(new WP_REST_Request(['student' => 12, 'items' => []]))[3] === 12, 'grade route passes student');
    check(Rest::retake(new WP_REST_Request(['student' => 0])) instanceof WP_Error, 'retake student required');
    // D-016: score approval, feedback approval and printing are separate routes with the same actor and target rules.
    check(Rest::grade(new WP_REST_Request(['student' => 12, 'items' => [], 'approveFeedback' => 'yes'])) instanceof WP_Error, 'feedback approval flag is boolean');
    check(array_slice(Rest::grade(new WP_REST_Request(['student' => 12, 'items' => [], 'summary' => ['overall' => '좋아요'], 'approveFeedback' => false, 'teacher' => 999])), 1, 7)
        === [7, 23, 12, [], 0, ['overall' => '좋아요'], false], 'grade passes summary and score-only approval');
    check(Rest::approveFeedback(new WP_REST_Request(['students' => [2, 3], 'target' => 5, 'teacher' => 999]))
        === ['OJ\EssayInterview\Grading::approveFeedback', 7, 23, [2, 3], 5], 'feedback approval uses route, actor and target');
    check(Rest::approveFeedback(new WP_REST_Request(['students' => [2], 'target' => 'x']))[4] === -1, 'invalid feedback approval target fails closed');
    check(Rest::reportSheets(new WP_REST_Request(['target' => '5', 'students' => '2,3'])) === ['OJ\EssayInterview\Grading::sheets', 7, 23, 5, [2, 3]], 'report sheets for picked students');
    check(Rest::reportSheets(new WP_REST_Request(['target' => '5']))[4] === null, 'report sheets default to every student with a record');
    check(Rest::reportSheets(new WP_REST_Request(['target' => '5', 'students' => '2,x'])) instanceof WP_Error, 'report sheet student list is numeric');
    check(Rest::approveStudentNotes(new WP_REST_Request(['students' => [['student' => 2, 'revision' => 1, 'key' => 'k']], 'teacher' => 999], 'ok', ['id' => 7, 'target' => 5]))
        === ['OJ\EssayInterview\StudentNotes::approveMany', 7, 23, 5, [['student' => 2, 'revision' => 1, 'key' => 'k']]], '특기사항 일괄 승인 uses route, actor and target');
    check(Rest::scores(new WP_REST_Request(['confirmed' => '1', 'target' => '4'])) === ['OJ\EssayInterview\Grading::scores', 7, 23, true, 4], 'score download options');

    $GLOBALS['actor'] = 37;
    $GLOBALS['cap'] = $learn;
    check(Rest::help(new WP_REST_Request(['turn' => 2, 'question' => '근거란 무엇인가요?', 'requestId' => 'example-key', 'studentId' => 99]))
        === ['OJ\EssayInterview\Store::help', 7, 37, 2, '근거란 무엇인가요?', 'example-key'], 'help is submitted for current student');
    check(Rest::help(new WP_REST_Request(['turn' => 33, 'question' => '질문', 'requestId' => 'example-key'])) instanceof WP_Error, 'help turn bound');
    check(Rest::help(new WP_REST_Request(['turn' => 2, 'question' => str_repeat('가', 1001), 'requestId' => 'example-key'])) instanceof WP_Error, 'help bounds');
    $text = "공식 <x>\n\n100% 원문";
    check(Rest::advance(new WP_REST_Request(['turn' => 32, 'answer' => $text, 'studentId' => 88])) === ['OJ\EssayInterview\Store::advance', 7, 37, 32, $text, null], 'route, actor and verbatim answer up to question 32');
    check(Rest::advance(new WP_REST_Request(['turn' => 1, 'answer' => $text, 'attempt' => 2]))[5] === 2, 'passes the attempt shown in the student tab');
    check(Rest::advance(new WP_REST_Request(['turn' => 1, 'answer' => $text, 'attempt' => 0])) instanceof WP_Error, 'invalid attempt rejected');
    check(Rest::advance(new WP_REST_Request(['turn' => 33, 'answer' => $text])) instanceof WP_Error, 'turn bound');
    \OJ\EssayInterview\Store::$socratic = true;
    $unlimited = Rest::advance(new WP_REST_Request(['turn' => 33, 'answer' => $text, 'attempt' => 1]));
    check($unlimited[3] === 33, 'Explicit Socratic mode forwards current turns above the legacy limit');
    $stop = Rest::stop(new WP_REST_Request(['turn' => 33, 'attempt' => 1, 'answer' => $text]));
    check($stop === ['OJ\\EssayInterview\\Store::stop', 7, $GLOBALS['actor'], 1, 33, $text], 'Stop passes actor, exact attempt/turn and optional selected answer');
    $without = Rest::stop(new WP_REST_Request(['turn' => 33, 'attempt' => 1, 'answer' => '']));
    check(end($without) === null, 'An empty optional stop field never becomes a submitted answer');
    check(Rest::stop(new WP_REST_Request(['turn' => 33, 'attempt' => 0])) instanceof WP_Error, 'Stop requires the exact positive attempt');
    \OJ\EssayInterview\Store::$socratic = false;

    check(Rest::advance(new WP_REST_Request(['turn' => 1, 'answer' => str_repeat('글', 6001)])) instanceof WP_Error, 'answer length');
    check(Rest::event(new WP_REST_Request(['event' => 'paste', 'eventId' => 'e1', 'detail' => 120]))[7] === 120, 'paste length is passed on');
    check(Rest::event(new WP_REST_Request(['event' => 'paste', 'eventId' => 'e1', 'detail' => '120'])) instanceof WP_Error, 'paste length must be an integer');
    $focusState=['hidden'=>false,'focused'=>true,'fullscreen'=>false,'fullscreenRequired'=>false];
    $heartbeat=Rest::event(new WP_REST_Request(['event'=>'heartbeat','eventId'=>'heartbeat-1','attempt'=>2,'state'=>$focusState]));
    check($heartbeat[8]===2&&$heartbeat[9]===$focusState,'Heartbeat forwards exact attempt and four boolean observations through the existing authenticated event route');
    check(Rest::event(new WP_REST_Request(['event'=>'heartbeat','eventId'=>'h','attempt'=>'2','state'=>$focusState])) instanceof WP_Error
        && Rest::event(new WP_REST_Request(['event'=>'heartbeat','eventId'=>'h','attempt'=>2,'state'=>$focusState+['unexpected'=>true]])) instanceof WP_Error,
        'Heartbeat rejects string attempts and unexpected snapshot keys');
    check(Rest::listing(new WP_REST_Request([])) === ['OJ\EssayInterview\Store::studentListing', 37], 'students list their own assessments');
    check(Rest::rephrase(new WP_REST_Request(['turn' => 0])) instanceof WP_Error && Rest::rephrase(new WP_REST_Request(['turn' => 3]))[3] === 3, 'rephrase turn bound');
    check(Rest::reflection(new WP_REST_Request(['text' => '배웠어요']))[3] === '배웠어요', 'reflection for current student');
    $GLOBALS['actor'] = 23;
    check(Rest::create(new WP_REST_Request(['library' => 'builtin-1'])) === ['OJ\EssayInterview\Authoring::createFrom', 23, '', 'builtin-1', ['subject' => '교과 공통', 'tone' => 'calm']], 'create from library with default persona');
    check(Rest::import(new WP_REST_Request(['library' => '../x'])) instanceof WP_Error, 'library id validated');
    check(Rest::draft(new WP_REST_Request([], 'ok', ['id' => 7, 'kind' => 'units']))[3] === 'units', 'AI draft kind from route');
    $GLOBALS['actor'] = 0;
    check($GLOBALS['routes']['GET /assignments']['permission_callback']($request) instanceof WP_Error, 'login required');
    echo "REST permissions and inputs OK\n";
}
