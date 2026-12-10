<?php
declare(strict_types=1);
/*
 * Project assignments (1.5.0): validation rules and the REST flows against
 * a SQLite-backed wpdb double and a scripted Context Gateway. SQLite stands
 * in for MySQL only to exercise the real SQL (compare-and-set updates,
 * INSERT IGNORE races, latest-attempt joins, grouped counts); MySQL-only
 * behaviour (dbDelta, packet limits, advisory locks) is covered elsewhere.
 *
 * Run: php -d extension=pdo_sqlite tests/projects.php
 */

namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($severity, $message, $file, $line): never {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    if (! extension_loaded('pdo_sqlite')) {
        fwrite(STDERR, "pdo_sqlite is required (php -d extension=pdo_sqlite tests/projects.php)\n");
        exit(2);
    }
    $platform = getenv('OJ_PLATFORM_PATH') ?: dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform';
    $apiRoot = rtrim($platform, '/\\') . '/src/';
    if (! is_dir($apiRoot . 'AddonApi/V1')) {
        fwrite(STDERR, "Addon API v1 source not found under $apiRoot (set OJ_PLATFORM_PATH).\n");
        exit(2);
    }
    spl_autoload_register(static function (string $class) use ($apiRoot): void {
        $prefix = 'CodingPanda\\OjPlatform\\';
        if (str_starts_with($class, $prefix)) {
            $file = $apiRoot . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) { require $file; }
        }
    });
    define('ABSPATH', __DIR__ . '/fixtures/wordpress/');
    define('ARRAY_A', 'ARRAY_A');
    define('OJ_CODE_LAB_PATH', dirname(__DIR__) . '/');
    define('OJ_CODE_LAB_FILE', dirname(__DIR__) . '/oj-code-lab.php');
    define('OJ_CODE_LAB_VERSION', (require dirname(__DIR__) . '/plugin-package.php')['version']);
    require OJ_CODE_LAB_PATH . 'src/Core/Autoloader.php';
    \OjCodeLab\Core\Autoloader::register();

    class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public array $data = array()) {}
        public function get_error_message(): string { return $this->message; }
        public function get_error_code(): string { return $this->code; }
        public function get_error_data(): array { return $this->data; }
    }
    class WP_REST_Server { public const READABLE = 'GET'; public const EDITABLE = 'POST, PUT, PATCH'; }
    class WP_REST_Request {
        public function __construct(private array $params = array()) {}
        public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
        public function set_param(string $key, mixed $value): void { $this->params[$key] = $value; }
    }
    class WP_REST_Response {
        public function __construct(private mixed $data) {}
        public function get_data(): mixed { return $this->data; }
    }
    class WP_User { public function __construct(public int $ID, public string $display_name) {} }

    /** wpdb double over in-memory SQLite (test only). */
    final class SqliteDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public PDO $pdo;
        public function __construct() {
            $this->pdo = new PDO('sqlite::memory:');
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec("CREATE TABLE wp_oj_code_lab_projects (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, kind TEXT NOT NULL, source_id INTEGER NULL, sample_key TEXT NULL, owner_user_id INTEGER NOT NULL DEFAULT 0, context_type TEXT NULL, context_id TEXT NULL, context_label TEXT NULL, visibility TEXT NOT NULL DEFAULT 'private', status TEXT NOT NULL, title TEXT NOT NULL, summary TEXT NOT NULL DEFAULT '', brief TEXT NOT NULL, starter TEXT NOT NULL, rubric TEXT NOT NULL, solution TEXT NOT NULL, settings TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, published_at TEXT NULL)");
            $this->pdo->exec("CREATE TABLE wp_oj_code_lab_project_work (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, user_id INTEGER NOT NULL, cells TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1, state TEXT NOT NULL DEFAULT 'in_progress', checklist TEXT NOT NULL, cell_count INTEGER NOT NULL DEFAULT 0, has_error INTEGER NOT NULL DEFAULT 0, submission_count INTEGER NOT NULL DEFAULT 0, score REAL NULL, last_saved_at TEXT NULL, last_submitted_at TEXT NULL, participation_generation TEXT NULL, participation_state TEXT NULL, UNIQUE (project_id, user_id))");
            $this->pdo->exec("CREATE TABLE wp_oj_code_lab_project_submissions (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, user_id INTEGER NOT NULL, attempt_no INTEGER NOT NULL, snapshot TEXT NOT NULL, content_hash TEXT NOT NULL, checklist TEXT NOT NULL, reflection TEXT NOT NULL, submitted_at TEXT NOT NULL, check_status TEXT NOT NULL DEFAULT 'off', check_result TEXT NULL, ai_status TEXT NOT NULL DEFAULT 'off', ai_draft TEXT NULL, grade TEXT NULL, feedback TEXT NULL, score REAL NULL, graded_by INTEGER NULL, graded_at TEXT NULL, released_at TEXT NULL, UNIQUE (project_id, user_id, attempt_no))");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_projects ADD COLUMN teacher_report TEXT NULL");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_projects ADD COLUMN report_revision INTEGER NOT NULL DEFAULT 0");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_project_submissions ADD COLUMN previous_public TEXT NULL");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_project_submissions ADD COLUMN grade_revision INTEGER NOT NULL DEFAULT 0");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_project_submissions ADD COLUMN participation_generation TEXT NULL");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_project_work ADD COLUMN teacher_note TEXT NULL");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_project_work ADD COLUMN note_revision INTEGER NOT NULL DEFAULT 0");
            $this->pdo->exec("ALTER TABLE wp_oj_code_lab_project_work ADD COLUMN note_included INTEGER NOT NULL DEFAULT 0");
            $this->pdo->exec("CREATE TABLE wp_oj_code_lab_notebooks (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL UNIQUE, cells TEXT NOT NULL)");
            $this->pdo->exec("CREATE TABLE wp_oj_code_lab_datasets (id INTEGER PRIMARY KEY AUTOINCREMENT, created_by INTEGER NOT NULL, sample_key TEXT NULL, label TEXT, icon TEXT, source TEXT, kaggle_owner TEXT, kaggle_slug TEXT, source_url TEXT, upload_key TEXT, file_name TEXT, created_at TEXT, sort_order INTEGER DEFAULT 0)");
            $this->pdo->exec("CREATE TABLE wp_oj_code_lab_uploads (upload_key TEXT PRIMARY KEY, content TEXT, created_at TEXT)");
        }
        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            $i = 0;
            return preg_replace_callback('/%[dsf]/', function (array $m) use (&$i, $args): string {
                $value = $args[$i++] ?? null;
                return match ($m[0]) {
                    '%d' => (string) (int) $value,
                    '%f' => (string) (float) $value,
                    default => $this->pdo->quote((string) $value),
                };
            }, $sql);
        }
        private function translate(string $sql): string {
            if (str_contains($sql,'@@SESSION.max_allowed_packet')) { return 'SELECT 33554432'; }
            if (str_contains($sql,'GET_LOCK(') || str_contains($sql,'RELEASE_LOCK(')) { return 'SELECT 1'; }
            $sql = str_replace(['OCTET_LENGTH(', ' FOR UPDATE'], ['LENGTH(', ''], $sql);
            $sql = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
            return 'START TRANSACTION' === trim($sql) ? 'BEGIN' : $sql;
        }
        public int $reads = 0;
        public string $failSql = '';
        private function run(string $sql): ?PDOStatement {
            $this->last_error = '';
            if (str_starts_with($sql,'SELECT')) { ++$this->reads; }
            if ($this->failSql !== '' && str_contains($sql,$this->failSql)) {
                $this->last_error='private database message with SQL'; return null;
            }
            try { return $this->pdo->query($this->translate($sql)); }
            catch (PDOException $e) { $this->last_error = $e->getMessage(); return null; }
        }
        public function query(string $sql): int|false {
            $stmt = $this->run($sql);
            return null === $stmt ? false : $stmt->rowCount();
        }
        public function get_row(string $sql, string $format = ARRAY_A): ?array {
            $stmt = $this->run($sql);
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            return false === $row ? null : $row;
        }
        public function get_results(string $sql, string $format = ARRAY_A): array {
            $stmt = $this->run($sql);
            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : array();
        }
        public function get_col(string $sql): array {
            $stmt = $this->run($sql);
            return $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : array();
        }
        public function get_var(string $sql): mixed {
            if (str_contains($sql, 'max_allowed_packet')) { return '67108864'; }
            if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) { return '1'; }
            $stmt = $this->run($sql);
            $value = $stmt ? $stmt->fetchColumn() : false;
            return false === $value ? null : $value;
        }
        public function insert(string $table, array $data, ?array $format = null): int|false {
            $columns = implode(', ', array_keys($data));
            $values = implode(', ', array_map(fn ($v) => null === $v ? 'NULL' : $this->pdo->quote((string) $v), array_values($data)));
            $result = $this->query("INSERT INTO {$table} ({$columns}) VALUES ({$values})");
            if (false !== $result) { $this->insert_id = (int) $this->pdo->lastInsertId(); }
            return $result;
        }
        public function update(string $table, array $data, array $where, ?array $format = null, ?array $where_format = null): int|false {
            $set = implode(', ', array_map(fn ($k, $v) => $k . ' = ' . $this->pdo->quote((string) $v), array_keys($data), $data));
            $cond = implode(' AND ', array_map(fn ($k, $v) => $k . ' = ' . $this->pdo->quote((string) $v), array_keys($where), $where));
            return $this->query("UPDATE {$table} SET {$set} WHERE {$cond}");
        }
        public function delete(string $table, array $where, ?array $format = null): int|false {
            $cond = implode(' AND ', array_map(fn ($k, $v) => $k . ' = ' . $this->pdo->quote((string) $v), array_keys($where), $where));
            return $this->query("DELETE FROM {$table} WHERE {$cond}");
        }
        public function esc_like(string $s): string { return $s; }
    }

    $GLOBALS['options'] = array();
    $GLOBALS['current_user'] = 0;
    $GLOBALS['caps'] = array();
    $GLOBALS['admins'] = array();
    $GLOBALS['now'] = '2026-11-23 10:00:00';
    $GLOBALS['users'] = array(1 => '김교사', 2 => '이교사', 10 => '학생 가', 11 => '학생 나', 12 => '다른 반');

    function __(string $s, string $d = ''): string { return $s; }
    function get_option(string $k, mixed $default = false): mixed { return $GLOBALS['options'][$k] ?? $default; }
    function update_option(string $k, mixed $v, mixed $autoload = null): bool { $GLOBALS['options'][$k] = $v; return true; }
    function delete_option(string $k): bool { unset($GLOBALS['options'][$k]); return true; }
    function current_time(string $type): string { return $GLOBALS['now']; }
    function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
    function home_url(string $path): string { return 'https://school.test/'.ltrim($path, '/'); }
    function do_action(string $hook, mixed ...$args): void { if ($hook === 'oj_assessment_share_on_finish') { $args[0](); } }
    function wp_json_encode(mixed $v, int $flags = 0): string|false { return json_encode($v, $flags | JSON_UNESCAPED_UNICODE); }
    function wp_generate_uuid4(): string { $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
    function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
    function rest_ensure_response(mixed $v): WP_REST_Response { return $v instanceof WP_REST_Response ? $v : new WP_REST_Response($v); }
    function register_rest_route(string $ns, string $route, array $args): void { $GLOBALS['routes'][$route] = $args; }
    function get_current_user_id(): int { return $GLOBALS['current_user']; }
    function is_user_logged_in(): bool { return $GLOBALS['current_user'] > 0; }
    function current_user_can(string $cap): bool { return in_array($cap, $GLOBALS['caps'][$GLOBALS['current_user']] ?? array(), true); }
    function is_super_admin(): bool { return in_array($GLOBALS['current_user'], $GLOBALS['admins'], true); }
    function get_userdata(int $id): WP_User|false { return isset($GLOBALS['users'][$id]) ? new WP_User($id, $GLOBALS['users'][$id]) : false; }
    function get_users(array $query): array { return array_values(array_filter(array_map('get_userdata',$query['include']))); }
    function wp_timezone(): DateTimeZone { return new DateTimeZone('Asia/Seoul'); }
    $GLOBALS['filters'] = array();
    function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { $GLOBALS['filters'][$hook][] = $callback; return true; }
    function apply_filters(string $hook, mixed $value, mixed ...$rest): mixed {
        foreach ($GLOBALS['filters'][$hook] ?? array() as $callback) { $value = $callback($value, ...$rest); }
        return $value;
    }
    $GLOBALS['wpdb'] = new SqliteDB();
}

namespace OjCodeLabProjectsTest {
    use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentLearnerPageV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentLearnerV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterGatewayV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterQueryV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessDecisionV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextPageV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotRequestV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotResultV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonContextSummaryV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonLearningContextGatewayV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonLearningContextQueryV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1;
    use CodingPanda\OjPlatform\AddonApi\V1\AddonTeachingContextQueryV1;

    /**
     * Group 7 (the 1학년 5반 cohort) and the older class 5: teacher 1 manages
     * both; learners 10 and 11. Group 8 belongs to teacher 2 only.
     */
    class FakeGateway implements AddonContextGatewayV1, AddonAssignmentRosterGatewayV1 {
        public array $teachers = array('class|5' => array(1), 'group|7' => array(1), 'group|8' => array(2));
        public array $learners = array('class|5' => array(10, 11), 'group|7' => array(10, 11), 'group|8' => array(12));
        public static function label(string $key): string { return array('class|5' => '1학년 5반', 'group|7' => '1학년 5반 그룹', 'group|8' => '방과후 그룹')[$key] ?? $key; }
        public int $participateCalls = 0;
        public string $workspaceFault = '';
        public int $workspacePageSize = 1, $workspaceRosterCalls = 0;
        public function listTeachingContexts(AddonTeachingContextQueryV1 $query): AddonContextPageV1 {
            $items = array();
            foreach ($this->teachers as $key => $ids) {
                [$type, $id] = explode('|', $key);
                if (in_array($query->actorUserId(), $ids, true) && in_array($type, $query->types(), true)) {
                    $items[] = new AddonContextSummaryV1($type, $id, self::label($key), 'active', 'rev1');
                }
            }
            return new AddonContextPageV1(true, $items, '', null);
        }
        public function authorize(AddonContextAccessRequestV1 $request): AddonContextAccessDecisionV1 {
            if ($this->workspaceFault==='decision') { return new AddonContextAccessDecisionV1(false,'addon_context_unavailable',null,'corr'); }
            if ($this->workspaceFault==='throw') { throw new RuntimeException('private platform failure'); }
            $key = $request->contextType() . '|' . $request->contextId();
            $actor = $request->actorUserId();
            if ('participate' === $request->operation()) {
                $this->participateCalls++;
                $ok = in_array($actor, $this->learners[$key] ?? array(), true) && in_array($request->learnerUserId(), array(null, $actor), true);
            } else {
                $ok = in_array($actor, $this->teachers[$key] ?? array(), true)
                    && (null === $request->learnerUserId() || in_array($request->learnerUserId(), $this->learners[$key] ?? array(), true));
            }
            return new AddonContextAccessDecisionV1($ok, $ok ? '' : 'addon_context_denied', $ok ? new AddonContextSnapshotV1($request->contextType(), $request->contextId(), self::label($key), 'active', 'rev1', 'teacher') : null, 'corr');
        }
        public function snapshot(AddonContextSnapshotRequestV1 $request): AddonContextSnapshotResultV1 { throw new \LogicException('unused'); }
        public function listAssignmentLearners(AddonAssignmentRosterQueryV1 $query): AddonAssignmentLearnerPageV1 {
            $ids = $this->learners[$query->contextType() . '|' . $query->contextId()] ?? array();
            if ($query->contextId()==='group:7') {
                ++$this->workspaceRosterCalls;
                if (str_starts_with($this->workspaceFault,'roster_') && $query->cursor() !== '') {
                    $code=$this->workspaceFault==='roster_denied' ? 'addon_context_denied' : 'addon_context_unavailable';
                    return new AddonAssignmentLearnerPageV1(false,[],'',null,new \CodingPanda\OjPlatform\AddonApi\V1\AddonApiProblemV1($code,'private roster error','corr',false));
                }
                $offset=(int)$query->cursor();
                $size=$this->workspacePageSize;
                return new AddonAssignmentLearnerPageV1(true,array_map(static fn(int $id)=>new AddonAssignmentLearnerV1($id,'m1'),array_slice($ids,$offset,$size)),
                    $offset+$size<count($ids) ? (string)($offset+$size) : '', 'roster1',null);
            }
            return new AddonAssignmentLearnerPageV1(true, array_map(static fn (int $id): AddonAssignmentLearnerV1 => new AddonAssignmentLearnerV1($id, 'm1'), $ids), '', 'roster1', null);
        }
    }

    final class FakeLearningGateway extends FakeGateway implements AddonLearningContextGatewayV1 {
        public int $learningCalls = 0;
        public function listLearningContexts(AddonLearningContextQueryV1 $query): AddonContextPageV1 {
            $this->learningCalls++;
            $items = array();
            foreach ($this->learners as $key => $ids) {
                if (in_array($query->actorUserId(), $ids, true)) {
                    [$type, $id] = explode('|', $key);
                    $items[] = new AddonContextSummaryV1($type, $id, self::label($key), 'active', 'rev1');
                }
            }
            return new AddonContextPageV1(true, $items, '', null);
        }
    }

    final class FakeRuntime implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1 {
        public function assessmentWorkflow(): \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1 { return new class implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1 { public function deploymentSnapshot(int $actor,array $context):array {throw new \LogicException("unused");}public function publishedResult(int $actor,array $context):array{return ["context"=>$context,"publicationManaged"=>false,"publication"=>null,"published"=>false];}public function publishedResults(int $actor,array $contexts):array{return array_map(fn($c)=>$this->publishedResult($actor,$c),$contexts);} }; }
        public function __construct(private AddonContextGatewayV1 $gateway) {}
        public function snapshot(): AddonRuntimeSnapshotV1 { throw new \LogicException('unused'); }
        public function contexts(): AddonContextGatewayV1 { return $this->gateway; }
        public function aiTasks(): AddonAiTaskGatewayV1 { throw new \LogicException('AI is not configured in this suite'); }
    }
}

namespace {
    use OjCodeLab\Projects\Project_Cells as Cells;
    use OjCodeLab\Projects\Project_Repository as Projects;
    use OjCodeLab\Projects\Project_Schema as Schema;
    use OjCodeLab\Projects\Sample_Projects;
    use OjCodeLab\Rest\Controllers\Project_Student_Controller as Student;
    use OjCodeLab\Rest\Controllers\Project_Teacher_Controller as Teacher;
    use OjCodeLabProjectsTest\FakeGateway;
    use OjCodeLabProjectsTest\FakeLearningGateway;
    use OjCodeLabProjectsTest\FakeRuntime;

    $passed = 0;
    function check(bool $ok, string $message): void {
        global $passed;
        if (! $ok) { throw new RuntimeException('FAIL: ' . $message); }
        $passed++;
    }
    function status(mixed $result): int {
        return $result instanceof WP_Error ? (int) ($result->data['status'] ?? 0) : 200;
    }
    function data(mixed $result): mixed {
        if ($result instanceof WP_Error) { throw new RuntimeException('Unexpected error: ' . $result->message); }
        return $result->get_data();
    }
    function as_user(int $id): void { $GLOBALS['current_user'] = $id; }
    function use_gateway(FakeGateway $gateway): void {
        $property = new ReflectionProperty(\OjCodeLab\Addon\Runtime_Bridge::class, 'runtime');
        $property->setValue(null, new FakeRuntime($gateway));
    }
    function req(array $params): WP_REST_Request { return new WP_REST_Request($params); }

    if(defined('OJ_CODE_LAB_PROJECT_FIXTURE_ONLY')&&OJ_CODE_LAB_PROJECT_FIXTURE_ONLY)return;

    // ---- Pure rules --------------------------------------------------------

    $authored = Cells::sanitize_authored(array(
        array('id' => 'g', 'type' => 'text', 'role' => 'guide', 'locked' => false, 'code' => '# 안내', 'outputs' => array(array('type' => 'stream', 'text' => 'x'))),
        array('id' => 't', 'type' => 'text', 'role' => 'check', 'code' => 'note'),
        array('id' => 'w', 'type' => 'code', 'role' => 'work', 'code' => 'x = 1'),
        array('id' => 'k', 'type' => 'code', 'role' => 'check', 'locked' => true, 'code' => 'assert x == 1'),
    ), '스타터');
    check(is_array($authored) && true === $authored[0]['locked'] && array() === $authored[0]['outputs'], 'guide cells are always locked and keep no outputs');
    check('guide' === $authored[1]['role'], 'a text cell cannot be a check cell');
    check(400 === status(Cells::sanitize_authored(array(array('id' => 'a', 'code' => ''), array('id' => 'a', 'code' => '')), 'x')), 'duplicate authored ids rejected');
    check(400 === status(Cells::sanitize_authored(array_fill(0, 101, array('code' => '')), 'x')), 'more than 100 authored cells rejected');

    $starter = $authored;
    $work = $starter;
    $work[] = array('id' => 'new', 'type' => 'code', 'role' => 'check', 'locked' => true, 'code' => 'print(1)', 'outputs' => array());
    $work[2]['role'] = 'guide';
    $saved = Cells::sanitize_work($work, $starter);
    check(is_array($saved) && 'work' === $saved[4]['role'] && false === $saved[4]['locked'], 'learner-added cells are plain work cells whatever the client claims');
    check('work' === $saved[2]['role'], 'starter roles come from the starter, not the client');
    $tampered = $starter; $tampered[3]['code'] = 'pass';
    check(409 === status(Cells::sanitize_work($tampered, $starter)), 'a changed locked cell is rejected');
    check(409 === status(Cells::sanitize_work(array($starter[0], $starter[1], $starter[2]), $starter)), 'a deleted locked cell is rejected');
    $noisy = $starter;
    $noisy[2]['outputs'] = array(array('type' => 'stream', 'text' => str_repeat('가', 100000)));
    for ($i = 0; $i < 7; $i++) { $noisy[2]['outputs'][] = array('type' => 'image', 'image' => 'iVBORw0KGgo='); }
    $noisy[2]['outputs'][] = array('type' => 'image', 'image' => '<svg onload=alert(1)>');
    $trimmed = Cells::sanitize_work($noisy, $starter);
    $texts = array_filter($trimmed[2]['outputs'], static fn ($o) => 'stream' === $o['type']);
    $images = array_filter($trimmed[2]['outputs'], static fn ($o) => 'image' === $o['type']);
    check(strlen(array_values($texts)[0]['text']) < Cells::MAX_OUTPUT_TEXT_BYTES + 200 && str_contains(array_values($texts)[0]['text'], '앞부분만 저장'), 'long text output is truncated with a notice on a UTF-8 boundary');
    check(mb_check_encoding(array_values($texts)[0]['text'], 'UTF-8'), 'truncated output stays valid UTF-8');
    check(5 === count($images), 'at most five graphs per cell are stored and invalid images are dropped');
    $huge = $starter; $huge[2]['outputs'] = array();
    for ($i = 0; $i < 5; $i++) { $huge[2]['outputs'][] = array('type' => 'image', 'image' => str_repeat('A', 900000)); }
    check(413 === status(Cells::sanitize_work($huge, $starter)), 'a project notebook over 4MB is rejected');
    $withOutput = $starter; $withOutput[2]['outputs'] = array(array('type' => 'stream', 'text' => 'different'));
    check(Cells::content_hash($starter) === Cells::content_hash($withOutput), 'duplicate-submission hash ignores outputs');

    $rubric = Schema::rubric(array('mode' => 'levels', 'criteria' => array(array('title' => '기능', 'levels' => array(
        array('label' => '부족', 'points' => 0), array('label' => '충족', 'points' => 10), array('label' => '일부', 'points' => 5),
    )))));
    check(10.0 === $rubric['criteria'][0]['levels'][0]['points'] && 10.0 === Schema::max_score($rubric), 'levels are sorted best-first and the maximum is derived');
    check(400 === status(Schema::rubric(array('mode' => 'levels', 'criteria' => array(array('title' => 'a', 'levels' => array(array('label' => 'x', 'points' => 1), array('label' => 'y', 'points' => 1))))))), 'equal level points rejected');
    check(400 === status(Schema::rubric(array('mode' => 'levels', 'criteria' => array(array('title' => 'a', 'levels' => array(array('label' => 'x', 'points' => 1))))))), 'a single level is rejected');
    check(array('mode' => 'points', 'maxPoints' => 100) === Schema::rubric(null), 'no rubric falls back to a 100-point total');
    $cid = $rubric['criteria'][0]['id'];
    check(400 === status(Schema::grade(array('levels' => array()), $rubric)), 'every criterion needs a level');
    check(400 === status(Schema::grade(array('levels' => array($cid => 9)), $rubric)), 'unknown level rejected');
    check(5.0 === Schema::grade(array('levels' => array($cid => 1)), $rubric)['score'], 'score is the chosen level points');
    check(400 === status(Schema::grade(array('points' => 101), array('mode' => 'points', 'maxPoints' => 100))), 'points above the total rejected');
    $settings = Schema::settings(array('dueAt' => '2026-11-30T23:59', 'maxSubmissions' => 3));
    check('2026-11-30 23:59:00' === $settings['dueAt'] && 3 === count($settings['reflection']), 'due time is normalized and default reflection prompts apply');
    check(400 === status(Schema::settings(array('maxSubmissions' => 2), $settings)), 'published max submissions cannot shrink');
    $kept = Schema::settings(array('maxSubmissions' => 4, 'reflection' => array()), $settings);
    check($settings['reflection'] === $kept['reflection'], 'published reflection prompts stay fixed');
    $due = Schema::site_timestamp('2026-11-30 23:59:00');
    check(! Schema::past_due($settings, $due - 1) && Schema::past_due($settings, $due), 'deadline compares in the site time zone');
    check(Schema::solution_visible(array('solutionRelease' => 'after_due', 'dueAt' => '2026-11-30 23:59:00'), $due) && ! Schema::solution_visible(array('solutionRelease' => 'after_due', 'dueAt' => null), $due), 'after-due solutions need a deadline');
    check(400 === status(Schema::brief(array('links' => array(array('url' => 'javascript:alert(1)'))))), 'only http(s) reference links');
    check(400 === status(Schema::reflection_answers(array(), $settings)), 'required reflection must be answered');

    check(! is_file(OJ_CODE_LAB_PATH . 'src/Support/Defaults.php') && ! str_contains((string) file_get_contents(OJ_CODE_LAB_PATH . 'src/Database/Installer.php'), 'Defaults::'), 'the project capability is never granted automatically (D-012)');

    // ---- Routes ------------------------------------------------------------

    $GLOBALS['routes'] = array();
    Student::register_routes();
    Teacher::register_routes();
    $base = '/my-projects/' . Teacher::UUID;
    $methods = array_map(static fn (array $route): string => $route['methods'], $GLOBALS['routes'][$base] ?? array());
    check(in_array('GET', $methods, true) && in_array('PUT', $methods, true), 'the project notebook reads and saves on one path, as lab.js expects');
    check(isset($GLOBALS['routes'][$base . '/submissions']) && isset($GLOBALS['routes']['/projects/' . Teacher::UUID . '/submissions/(?P<submission_id>\d+)/grade']), 'submit and grade routes registered');
    foreach ($GLOBALS['routes'] as $route => $definition) {
        foreach (isset($definition['callback']) ? array($definition) : $definition as $entry) {
            check(is_callable($entry['permission_callback']) && is_callable($entry['callback']), 'every route has a permission check: ' . $route);
        }
    }

    // ---- Flows -------------------------------------------------------------

    $GLOBALS['caps'] = array(1 => array('oj_code_lab_projects', 'oj_code_lab_use'), 2 => array('oj_code_lab_projects'), 10 => array('oj_code_lab_use'), 11 => array('oj_code_lab_use'), 12 => array('oj_code_lab_use'));
    $gateway = new FakeGateway();
    use_gateway($gateway);

    check(true === Sample_Projects::restore_missing() && true === Sample_Projects::restore_missing(), 'samples seed once');
    check(3 === (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM wp_oj_code_lab_projects WHERE visibility = 'sample'"), 'three sample templates');

    // 1.9.0: samples carry execution check examples; existing sites receive them once.
    $sample_settings = static function (string $key): array {
        return json_decode((string) $GLOBALS['wpdb']->get_var("SELECT settings FROM wp_oj_code_lab_projects WHERE sample_key = '{$key}'"), true);
    };
    $guess_check = $sample_settings('number-guess-v1')['verification'];
    $quiz_check = $sample_settings('quiz-app-v1')['verification'];
    check('browser' === $guess_check['mode'] && 'r-run' === $guess_check['correctness']['criterionId'] && array(100, 60, 30, 0) == $guess_check['correctness']['thresholds']
        && str_contains($guess_check['setup'], 'builtins.input = _fake_input') && str_contains($guess_check['checks'], "expect('정답(42)을 맞히면 반복 끝내기'"), 'number guess sample has a setup and checks with level thresholds');
    check('browser' === $quiz_check['mode'] && 'r-logic' === $quiz_check['correctness']['criterionId'] && 3 === count($quiz_check['correctness']['thresholds']), 'quiz sample checks map onto its logic criterion');
    check('off' === $sample_settings('penguin-summary-v1')['verification']['mode'], 'penguin sample stays off while its sample dataset is missing');
    $GLOBALS['wpdb']->insert('wp_oj_code_lab_datasets', array('created_by' => 0, 'sample_key' => 'penguins'));
    $penguin_dataset = (int) $GLOBALS['wpdb']->insert_id;
    // Simulate a site installed before 1.9.0: the quiz sample has no check and the version option is old.
    $old = $sample_settings('quiz-app-v1');
    unset($old['verification']);
    $GLOBALS['wpdb']->query("UPDATE wp_oj_code_lab_projects SET settings = " . $GLOBALS['wpdb']->pdo->quote((string) json_encode($old)) . " WHERE sample_key = 'quiz-app-v1'");
    $GLOBALS['options'][Sample_Projects::VERSION_OPTION] = '1';
    Sample_Projects::maybe_sync();
    check('browser' === $sample_settings('quiz-app-v1')['verification']['mode'] && '2' === $GLOBALS['options'][Sample_Projects::VERSION_OPTION], 'an older site gets the sample checks once and records the sample version');
    $penguin_check = $sample_settings('penguin-summary-v1')['verification'];
    check('browser' === $penguin_check['mode'] && array($penguin_dataset) === $penguin_check['datasets'] && '' === $penguin_check['correctness']['criterionId'], 'penguin sample check uses the penguin dataset id of this site and suggests no level');
    $revision = (int) $GLOBALS['wpdb']->get_var("SELECT revision FROM wp_oj_code_lab_projects WHERE sample_key = 'quiz-app-v1'");
    Sample_Projects::maybe_sync();
    check($revision === (int) $GLOBALS['wpdb']->get_var("SELECT revision FROM wp_oj_code_lab_projects WHERE sample_key = 'quiz-app-v1'"), 'sample sync does nothing once the version is current');

    as_user(1);
    $templates = data(Teacher::index(req(array('view' => 'templates'))));
    check(3 === count($templates['items']) && ! $templates['items'][0]['canEdit'], 'teachers see samples read-only');
    $quiz = array_values(array_filter($templates['items'], static fn ($t) => '퀴즈 프로그램' === $t['title']))[0];
    check(403 === status(Teacher::update(req(array('id' => $quiz['id'], 'revision' => 1, 'title' => 'x')))), 'samples cannot be edited in place');
    $copy = data(Teacher::create(req(array('sourceId' => $quiz['id']))));
    check('private' === $copy['visibility'] && $copy['canEdit'] && str_contains($copy['title'], '복사본'), 'copying makes a private editable template');

    as_user(2);
    check(404 === status(Teacher::show(req(array('id' => $copy['id'])))), 'private templates are hidden from other teachers');
    $share = \OjCodeLab\Projects\Assessment_Share::register([])['oj-code-lab'];
    $sharingCapability = \CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_projects');
    $GLOBALS['caps'][1][] = $sharingCapability;
    $GLOBALS['caps'][2][] = $sharingCapability;
    as_user(1);
    $package = $share['export'](1, $copy['id']);
    as_user(2);
    $imported = $share['import'](2, $package['definition'], []);
    $restored = $share['export'](2, $imported['ref']);
    check($restored === $package && $imported['ref'] !== $copy['id'], 'code lab package round trip recreates the complete authored project for another teacher');
    check($share['from_workspace'](2, $share['to_workspace'](2, $imported)) === $imported['ref'], 'lesson reference resolves to the new project');
    $withData = $package['definition'];
    $withData['datasets'] = [['label'=>'검증용 표', 'fileName'=>'case.csv','path'=>'datasets/1.csv']];
    $withData['settings']['verification']['datasets'] = [1];
    $files = ['datasets/1.csv'=>"student,score\nA,4\n"];
    $dataCopy = $share['import'](2,$withData,$files);
    $withFile = $share['export'](2,$dataCopy['ref']);
    check($withFile['files'] === $files && $withFile['definition'] === $withData, 'verification data bytes survive export after site-local data IDs change');
    array_pop($GLOBALS['caps'][1]);
    array_pop($GLOBALS['caps'][2]);
    as_user(1);
    $payload = array('id' => $copy['id'], 'revision' => $copy['revision'], 'title' => '퀴즈 (우리 반)', 'summary' => '', 'brief' => $copy['brief'], 'starter' => $copy['starter'], 'solution' => $copy['solution'], 'rubric' => $copy['rubric'], 'settings' => $copy['settings'], 'visibility' => 'site');
    $criterion = $payload['rubric']['criteria'][0]['id'];
    $payload['brief']['steps'][0]['criterionIds'] = [$criterion];
    $invalid = $payload;
    $invalid['brief']['steps'][0]['criterionIds'] = ['unknown-rubric-key'];
    check(400 === status(Teacher::update(req($invalid))), 'Unrecognized step-to-rubric links cannot be saved.');
    $updated = data(Teacher::update(req($payload)));
    check($updated['brief']['steps'][0]['criterionIds'] === [$criterion], 'Review reads the saved criterion linked to the actual mission step.');
    check('site' === $updated['visibility'] && $updated['revision'] === $copy['revision'] + 1, 'owner edits and shares the template');
    check(409 === status(Teacher::update(req($payload))), 'a stale template revision is rejected');
    as_user(2);
    $shared = data(Teacher::show(req(array('id' => $copy['id']))));
    check(! $shared['canEdit'], 'shared templates are visible but not editable by others');
    check(403 === status(Teacher::assign(req(array('id' => $copy['id'], 'contextType' => 'group', 'contextId' => '7')))), 'assigning needs the assign right on the group');

    as_user(1);
    // 1.11.0: groups only. The picker gets groups; a class target is refused on the server.
    $pickerGroups = data(Teacher::index(req(array('view' => 'templates'))))['groups'];
    check(array(array('type' => 'group', 'id' => '7', 'label' => '1학년 5반 그룹')) === $pickerGroups, 'the assign picker lists only the groups the teacher manages');
    $classRefused = Teacher::assign(req(array('id' => $copy['id'], 'contextType' => 'class', 'contextId' => '5')));
    check(400 === status($classRefused) && 'oj_code_lab_group_required' === $classRefused->code && str_contains($classRefused->message, '그룹에만 배정'), 'assigning to a class is refused with a Korean message');
    check(0 === (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM wp_oj_code_lab_projects WHERE kind = 'assignment'"), 'a refused class assignment writes nothing');
    $target = ['id' => $copy['id'], 'contextType' => $pickerGroups[0]['type'], 'contextId' => $pickerGroups[0]['id']];
    check(409 === status(Teacher::assign(req($target + ['templateRevision'=>$copy['revision']]))), 'Deployment rejects the stale revision from a previous confirmation.');
    $assignment = data(Teacher::assign(req($target + ['templateRevision'=>$updated['revision'], 'settings'=>['maxSubmissions'=>2,'solutionRelease'=>'manual']])));
    check($assignment['brief']['steps'][0]['criterionIds'] === [$criterion], 'Group deployment freezes the reviewed step and rubric link.');
    check('assignment' === $assignment['kind'] && 'published' === $assignment['status'] && '1학년 5반 그룹' === $assignment['context']['label'] && false === $assignment['legacyClassTarget'], 'assigning publishes a copy bound to the group');
    $pid = $assignment['id'];
    $listed = data(Teacher::index(req(array('view' => 'assignments'))));
    check(1 === count($listed['items']) && $listed['items'][0]['id'] === $pid, 'teacher sees the assignment of their class');

    // Learner list via the per-context fallback (no learning-context API).
    as_user(10);
    $mine = data(Student::index());
    check(1 === count($mine['items']) && 'not_started' === $mine['items'][0]['state'] && $gateway->participateCalls > 0, 'member sees the assignment (participate fallback)');
    as_user(12);
    check(array() === data(Student::index())['items'], 'non-member sees nothing');
    check(403 === status(Student::show(req(array('id' => $pid)))), 'non-member cannot open it');

    // Learner list via the platform learning-context list.
    $learning = new FakeLearningGateway();
    use_gateway($learning);
    as_user(11);
    check(1 === count(data(Student::index())['items']) && 1 === $learning->learningCalls && 0 === $learning->participateCalls, 'member list uses one learning-context call when available');
    use_gateway($gateway);

    as_user(10);
    $open = data(Student::show(req(array('id' => $pid))));
    check(0 === $open['revision'] && 3 === $open['formatVersion'] && null === $open['project']['solution'], 'fresh notebook from the starter, solution hidden');
    $cells = $open['cells'];
    $lockedIndex = array_search(true, array_column($cells, 'locked'), true);
    $bad = $cells; $bad[$lockedIndex]['code'] = 'print("skip")';
    check(409 === status(Student::save(req(array('id' => $pid, 'formatVersion' => 3, 'revision' => 0, 'cells' => $bad)))), 'locked starter code cannot be changed by saving');
    check(409 === status(Student::save(req(array('id' => $pid, 'formatVersion' => 2, 'revision' => 0, 'cells' => $cells)))), 'old notebook format is refused');
    $cells[1]['code'] .= "\nquiz.append({'question': 'q', 'answer': 'a'})\n";
    $first = data(Student::save(req(array('id' => $pid, 'formatVersion' => 3, 'revision' => 0, 'cells' => $cells, 'checklist' => array('k1' => true, 'bogus' => true)))));
    check(1 === $first['revision'], 'first save creates the work row');
    check(409 === status(Student::save(req(array('id' => $pid, 'formatVersion' => 3, 'revision' => 0, 'cells' => $cells)))), 'a second first-save from another tab conflicts');

    $answers = array('q-hard' => '반복문', 'q-solve' => '힌트를 봤다');
    check(409 === status(Student::submit(req(array('id' => $pid, 'revision' => 5, 'reflection' => $answers)))), 'unsaved revisions cannot be submitted');
    check(400 === status(Student::submit(req(array('id' => $pid, 'revision' => 1, 'reflection' => array('q-hard' => '')))) ), 'required reflection enforced');
    $sub1 = data(Student::submit(req(array('id' => $pid, 'revision' => 1, 'reflection' => $answers))));
    check(1 === $sub1['submission']['attemptNo'] && null === $sub1['submission']['score'], 'first submission recorded without a visible grade');
    check(409 === status(Student::submit(req(array('id' => $pid, 'revision' => 1, 'reflection' => $answers)))), 'resubmitting unchanged code is refused');

    // Teacher roster, detail, grading.
    as_user(1);
    $roster = data(Teacher::roster(req(array('id' => $pid))));
    $byUser = array_column($roster['rows'], null, 'userId');
    check('submitted' === $byUser[10]['state'] && 'not_started' === $byUser[11]['state'] && '학생 가' === $byUser[10]['displayName'], 'roster states per learner');
    $detail = data(Teacher::learner(req(array('id' => $pid, 'user_id' => 10))));
    check($detail['canEvaluate'] && 1 === count($detail['submissions']) && is_array($detail['submissions'][0]['snapshot']), 'teacher sees the snapshot');
    $sid = $detail['submissions'][0]['id'];
    $criteria = $assignment['rubric']['criteria'];
    $levels = array();
    foreach ($criteria as $criterion) { $levels[$criterion['id']] = 0; }
    check(400 === status(Teacher::grade(req(array('id' => $pid, 'submission_id' => $sid, 'grade' => array('levels' => array()))))), 'incomplete grade rejected');
    $private = data(Teacher::grade(req(array('id' => $pid, 'submission_id' => $sid, 'grade' => array('levels' => $levels), 'feedback' => '좋아요', 'release' => false))));
    check(100.0 === $private['score'] && null === $private['releasedAt'], 'grade saved privately');
    check(409===status(Teacher::grade(req(['id'=>$pid,'submission_id'=>$sid,'grade'=>['levels'=>$levels],'gradeRevision'=>$private['gradeRevision']-1,'release'=>false]))),'Native grade compare-and-set rejects a stale teacher window');
    $reportCells=(new ReflectionMethod(\OjCodeLab\Addon\Assessment_Workflow_Source::class,'reportCells'))->invoke(null,[['id'=>'c1','type'=>'code','code'=>'print(1)','outputs'=>[['type'=>'image','image'=>base64_encode('exact-image-bytes')],['type'=>'stream','text'=>'1']]]]);
    check($reportCells[0]['code']==='print(1)'&&$reportCells[0]['outputs'][0]['sha256']===hash('sha256','exact-image-bytes')&&!str_contains(json_encode($reportCells),'ZXhhY3QtaW1hZ2UtYnl0ZXM='),'Report preserves exact code and image hash without printing image base64');
    $textCell=(new ReflectionMethod(\OjCodeLab\Addon\Assessment_Workflow_Source::class,'reportCells'))->invoke(null,[['type'=>'text','code'=>'원래 설명 ![그림](data:image/png;base64,'.base64_encode('markdown-image').') 뒤 설명']]);
    check(!str_contains(json_encode($textCell),base64_encode('markdown-image'))&&str_ends_with($textCell[0]['code'],' 뒤 설명')&&$textCell[0]['embeddedMedia'][0]['sha256']===hash('sha256','markdown-image'),'Markdown image references become descriptors while actual surrounding prose is preserved');
    // Common document layer reads the actual authorized native grade and frozen notebook.
    foreach([1,2] as $teacherId) $GLOBALS['caps'][$teacherId][]=\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_projects');
    $GLOBALS['caps'][10][]=\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_use');
    $wfContext=['source'=>'oj-code-lab','evaluation'=>$pid,'assignment'=>$pid,'student'=>10];
    $wf=\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,$wfContext,'read');
    check($wf['teacher'] && $wf['gradingMode']==='native' && $wf['confirmedGrade']['grade']['total']===100.0,'Common documents reuse native confirmed score without a second grading layer.');
    check($wf['evidence']['cells']===$detail['submissions'][0]['snapshot'] && strlen($wf['sourceRevision'])===64,'Workflow reads the actual frozen submission and source revision.');
    check(array_column($wf['metadata']['students'],'id')===[10,11] && $wf['metadata']['canonicalRef']==='code-lab:'.$pid,'Workflow roster is source authorized.');
    $wf0=\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,array_replace($wfContext,['student'=>0]),'read');
    check($wf0['teacher'] && $wf0['confirmedGrade']===null,'Evaluation-level rubric/task context has no fabricated student grade.');
    foreach ([['actor'=>2,'student'=>10,'action'=>'read'],['actor'=>10,'student'=>11,'action'=>'read'],['actor'=>10,'student'=>10,'action'=>'output.approve']] as $case) {
        as_user($case['actor']);$denied=false;
        try {\OjCodeLab\Addon\Assessment_Workflow_Source::load($case['actor'],array_replace($wfContext,['student'=>$case['student']]),$case['action']);}
        catch(\DomainException){$denied=true;}
        check($denied,'Workflow rejects foreign scope/student and learner mutations.');
    }
    as_user(10);$own=\OjCodeLab\Addon\Assessment_Workflow_Source::load(10,$wfContext,'read');
    check(!$own['teacher'] && $own['evidence']===[] && $own['confirmedGrade']===null,'Student loader exposes no private teacher grade or original teacher-only evidence.');
    require_once dirname(__DIR__,2).'/_notes/verification/assessment-native-rollout-20261203/labs/workflow-fixture.php';
    use_gateway($learning);
    $commonWorkflow=labsWorkflowJourney($wfContext,1,10,'as_user',\OjCodeLab\Addon\Assessment_Workflow_Source::load(...),'check');
    $currentRuntime=new class($learning,$commonWorkflow['gateway']) implements \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1, \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1 {
        public function __construct(private $contexts,private $workflow){}
        public function contexts(): \CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1{return $this->contexts;}
        public function snapshot(): \CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1{throw new LogicException();}
        public function aiTasks(): \CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1{throw new LogicException();}
        public function assessmentWorkflow(): \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1{return $this->workflow;}
    };
    (new ReflectionProperty(\OjCodeLab\Addon\Runtime_Bridge::class,'runtime'))->setValue(null,$currentRuntime);
    as_user(10);$publicTransport=data(Student::workflow(req(['id'=>$pid])));
    check($publicTransport['publicationManaged'] && $publicTransport['publication']===null && isset($publicTransport['clientAssets']['script']),'Own native transport exposes only authoritative publication and client assets');
    foreach ([['action'=>'output.approve','context'=>$commonWorkflow['context']],['action'=>'report.read','context'=>$commonWorkflow['context'],'version'=>'approved'],['action'=>'read','context'=>array_replace($commonWorkflow['context'],['student'=>11])]] as $command) {
        $denied=Student::workflow(req(['id'=>$pid,'command'=>$command]));check($denied instanceof WP_Error && $denied->data['status']===403,'Own native transport rejects teacher operations, private report and another student');
    }
    $revokedPdf=Student::workflow(req(['id'=>$pid,'command'=>['action'=>'report.read','context'=>$commonWorkflow['context'],'version'=>'published']]));
    check($revokedPdf instanceof WP_Error && $revokedPdf->data['status']===404,'Revoked PDF is rejected at the native REST transport');
    as_user(10);$managedList=data(Student::index())['items'];
    $managedDetail=data(Student::show(req(['id'=>$pid])));
    check($managedList[0]['score']===null && $managedList[0]['commonPublication']['publicationManaged'],'Native list suppresses revoked legacy score');
    check($managedDetail['commonPublication']['publication']===null && !array_filter($managedDetail['submissions'],static fn($r)=>isset($r['score'])),'Native detail retains own activity without revoked private scores');
    $publicRows=\OjCodeLab\Addon\Learning_Workspace::query(['scope'=>'assessments','actor_id'=>10,'teacher'=>false,'group_ids'=>[7],'class_id'=>0,'offset'=>0,'limit'=>100]);
    check(!array_filter($publicRows,static fn($r)=>isset($r['score'])),'Learning workspace does not revive a managed revoked grade');
    $runtimeProperty=new ReflectionProperty(\OjCodeLab\Addon\Runtime_Bridge::class,'runtime');$connectedRuntime=$runtimeProperty->getValue();$runtimeProperty->setValue(null,null);
    check(status(Student::index())===503&&status(Student::show(req(['id'=>$pid])))===503,'Missing public gateway is HTTP503 and cannot revive a legacy published grade');
    $runtimeProperty->setValue(null,$connectedRuntime);
    as_user(1);$workflow=$commonWorkflow['workflow'];$v=$workflow->read(1,$wfContext);
    $workflow->execute(1,['action'=>'publication.save','context'=>$wfContext,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision'],'commandId'=>'codelab-archive-publication','payload'=>['fields'=>['score','rubric','feedback','note','report']]]);
    $repo=(new ReflectionProperty($workflow,'repository'))->getValue($workflow);$ledger=(new ReflectionProperty($repo,'database'))->getValue($repo);
    $ledgerSnapshot=static fn()=>array_map(static fn($table)=>$ledger->rows('SELECT * FROM '.$table.' ORDER BY id'),['assessment_workflow_records','assessment_workflow_history','assessment_workflow_commands']);
    $ledgerBefore=$ledgerSnapshot();$sourceBefore=\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,$wfContext,'read');
    as_user(10);$publishedBefore=$commonWorkflow['gateway']->publishedResult(10,$wfContext);$pdfContext=$wfContext+['reportRevision'=>$publishedBefore['publication']['report']['revision']];$pdfBefore=$commonWorkflow['gateway']->reportSnapshot(10,$pdfContext,'published');
    as_user(1);data(Teacher::status(req(['id'=>$pid,'archived'=>true])));
    check(\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,$wfContext,'read')['sourceRevision']===$sourceBefore['sourceRevision'],'Archiving does not stale the teacher common document basis.');
    as_user(10);foreach([fn()=>$commonWorkflow['gateway']->publishedResult(10,$wfContext),fn()=>$commonWorkflow['gateway']->publishedResults(10,[$wfContext]),fn()=>$commonWorkflow['gateway']->reportSnapshot(10,$pdfContext,'published')] as $read){$blocked=false;try{$read();}catch(Throwable){$blocked=true;}check($blocked,'Archived project denies common detail, batch and published PDF.');}
    as_user(1);check($workflow->read(1,$wfContext)['outputs']['report']['approved']['body']===$pdfBefore['report']['body'],'Teacher retains the original approved report while the assignment is archived.');
    data(Teacher::status(req(['id'=>$pid,'archived'=>false])));
    check(\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,$wfContext,'read')['sourceRevision']===$sourceBefore['sourceRevision']&&$ledgerSnapshot()===$ledgerBefore,'Same-ID restore keeps frozen basis and every common ledger/history/command byte.');
    as_user(10);check($commonWorkflow['gateway']->publishedResult(10,$wfContext)===$publishedBefore&&$commonWorkflow['gateway']->reportSnapshot(10,$pdfContext,'published')===$pdfBefore,'Restore revives exactly the original published result and report PDF without reapproval.');
    as_user(1);$v=$workflow->read(1,$wfContext);$workflow->execute(1,['action'=>'publication.save','context'=>$wfContext,'expectedRevision'=>$v['revision'],'sourceRevision'=>$v['source']['sourceRevision'],'rubricRevision'=>$v['source']['rubricRevision'],'commandId'=>'codelab-archive-revoke','payload'=>['revoke'=>true]]);
    data(Teacher::status(req(['id'=>$pid,'archived'=>true])));data(Teacher::status(req(['id'=>$pid,'archived'=>false])));as_user(10);check($commonWorkflow['gateway']->publishedResult(10,$wfContext)['publication']===null,'Restoration preserves an unpublished document as unpublished.');
    use_gateway($gateway);
    as_user(1);
    $statusQuery = ['id'=>$pid, 'view'=>'submissions'];
    $header = data(Teacher::show(req($statusQuery)));
    check(!array_diff(array_keys($header), ['id','kind','title','status','context','revision','legacyClassTarget','brief','settings'])
        && array_keys($header['brief']) === ['checklist'] && !array_diff(array_keys($header['settings']),['dueAt','maxSubmissions','reflection']), 'Status header excludes solution, rubric and private settings.');
    $statusRows = data(Teacher::roster(req($statusQuery)))['rows'];
    check(array_keys($statusRows[0]) === ['userId','displayName','submissionId','submittedAt','started'] && $statusRows[0]['submissionId'] === $sid
        && $statusRows[0]['started'] === true && $statusRows[1]['submissionId'] === null && $statusRows[1]['started'] === false,
        'Score-free status distinguishes submitted, saved and unstarted work without exposing grades.');
    $source = data(Teacher::learner(req($statusQuery + ['user_id'=>10])));
    check(array_keys($source) === ['submissions'] && array_keys($source['submissions'][0]) === ['id','attemptNo','submittedAt','snapshot','checklist','reflection']
        && $source['submissions'][0]['snapshot'] === $detail['submissions'][0]['snapshot'], 'Only the frozen notebook and student evidence leave the status endpoint after a private grade exists.');
    as_user(10);
    $view = data(Student::show(req(array('id' => $pid))));
    check(null === $view['submissions'][0]['score'] && '' === $view['submissions'][0]['feedback'], 'private grade hidden from the learner');
    as_user(2);
    check(403 === status(Teacher::grade(req(array('id' => $pid, 'submission_id' => $sid, 'grade' => array('levels' => $levels), 'release' => true)))), 'teachers outside the class cannot grade');
    check(403 === status(Teacher::learner(req(array('id' => $pid, 'user_id' => 10)))), 'teachers outside the class cannot read work');
    check(403 === status(Teacher::learner(req($statusQuery + ['user_id'=>10]))), 'Source-only status still enforces group authority.');
    as_user(1);
    data(Teacher::grade(req(array('id' => $pid, 'submission_id' => $sid, 'grade' => array('levels' => $levels), 'feedback' => '좋아요', 'release' => true))));
    as_user(10);
    $view = data(Student::show(req(array('id' => $pid))));
    check(100.0 === $view['submissions'][0]['score'] && '좋아요' === $view['submissions'][0]['feedback'], 'released grade visible to the learner');
    check('released' === data(Student::index())['items'][0]['state'] && 100.0 === data(Student::index())['items'][0]['score'], 'list shows the released score');

    // Second attempt, then the limit.
    $cells[1]['code'] .= "# 개선\n";
    data(Student::save(req(array('id' => $pid, 'formatVersion' => 3, 'revision' => 1, 'cells' => $cells))));
    $sub2 = data(Student::submit(req(array('id' => $pid, 'revision' => 2, 'reflection' => $answers))));
    check(2 === $sub2['submission']['attemptNo'] && 'submitted' === data(Student::index())['items'][0]['state'], 'resubmission resets the visible state to submitted');
    $cells[1]['code'] .= "# 또 개선\n";
    data(Student::save(req(array('id' => $pid, 'formatVersion' => 3, 'revision' => 2, 'cells' => $cells))));
    check(409 === status(Student::submit(req(array('id' => $pid, 'revision' => 3, 'reflection' => $answers)))), 'maximum submissions enforced');

    // Published settings: limits, deadline, solution.
    as_user(1);
    $reportDraft = \OjCodeLab\Projects\Deployment_Report::draft(\OjCodeLab\Projects\Project_Repository::find($pid), 1, 'rev1')['evidence'];
    check(str_contains($reportDraft, '대상 2명 · 제출 1명 · 미제출 1명 · 평가 미확정 1명 · 확정 0명') && str_contains($reportDraft, '집계 대상 없음'), 'report does not turn missing or newly ungraded work into a zero or reuse an earlier grade');
    check(str_contains($reportDraft, '2번째 제출') && str_contains($reportDraft, '# 개선') && !str_contains($reportDraft, '# 또 개선'), 'report uses latest submitted snapshot, not current unsent edits');
    $fresh = data(Teacher::show(req(array('id' => $pid))));
    check(400 === status(Teacher::update(req(array('id' => $pid, 'revision' => $fresh['revision'], 'title' => $fresh['title'], 'settings' => array_merge($fresh['settings'], array('maxSubmissions' => 1)))))), 'published limit cannot shrink');
    $extended = data(Teacher::update(req(array('id' => $pid, 'revision' => $fresh['revision'], 'title' => $fresh['title'], 'settings' => array_merge($fresh['settings'], array('maxSubmissions' => 3, 'dueAt' => '2026-11-01 09:00', 'solutionReleased' => true))))));
    check(3 === $extended['settings']['maxSubmissions'] && $extended['settings']['solutionReleased'], 'teacher raises the limit, sets a deadline and releases the solution');
    as_user(10);
    check(409 === status(Student::submit(req(array('id' => $pid, 'revision' => 3, 'reflection' => $answers)))), 'no submission after the deadline');
    check(is_array(data(Student::show(req(array('id' => $pid))))['project']['solution']), 'manually released solution is visible');

    // Archive hides the assignment from learners; work stays.
    as_user(1);
    $sourceBeforeArchive=\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,$wfContext,'read');
    data(Teacher::status(req(array('id' => $pid, 'archived' => true))));
    check(\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,$wfContext,'read')['sourceRevision']===$sourceBeforeArchive['sourceRevision'],'Archive-only CAS changes preserve the exact prior workflow source hash.');
    as_user(10);
    check(array() === data(Student::index())['items'] && 404 === status(Student::show(req(array('id' => $pid)))), 'archived assignments leave the learner list');
    check(2 === (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM wp_oj_code_lab_project_submissions WHERE user_id = 10'), 'archiving keeps submissions');
    foreach (['read','publication.read.batch'] as $operation) {
        $blocked=false;
        try { \OjCodeLab\Addon\Assessment_Workflow_Source::load(10,$operation==='read'?$wfContext:['publicationContexts'=>[$wfContext]],$operation); }
        catch (\DomainException $error) { $blocked=$error->getCode()===403 || $operation==='read'; }
        check($blocked,'Archived assignment denies student source single and batch publication authorization.');
    }
    foreach (['save','submit','start','workflow'] as $operation) {
        check(status(Student::$operation(req(['id'=>$pid,'formatVersion'=>\OjCodeLab\Projects\Project_Cells::FORMAT_VERSION,'revision'=>0])))===404,'Archived assignment denies direct student '.$operation.' before loading saved work or report.');
    }
    as_user(1);
    $archivedOriginal=data(Teacher::learner(req(['id'=>$pid,'user_id'=>10])));
    check(count($archivedOriginal['submissions'])===2 && is_array($archivedOriginal['submissions'][0]['snapshot']),'Teacher retains archived original submissions.');
    $archiveInternal=\OjCodeLab\Projects\Project_Repository::find($pid)['internalId'];
    $storedBeforeRestore=$GLOBALS['wpdb']->get_results('SELECT * FROM wp_oj_code_lab_project_submissions WHERE project_id='.(int)$archiveInternal.' ORDER BY id',ARRAY_A);
    data(Teacher::status(req(['id'=>$pid,'archived'=>false])));
    check(\OjCodeLab\Addon\Assessment_Workflow_Source::load(1,$wfContext,'read')['sourceRevision']===$sourceBeforeArchive['sourceRevision'],'Same-ID restore preserves the workflow source hash and approved publication basis.');
    $protectedProject=\OjCodeLab\Projects\Project_Repository::find($pid);
    $protectedSettings=\OjCodeLab\Projects\Project_Schema::settings(array_replace($protectedProject['settings'],['_lifecycleRevisionOffset'=>-10]),$protectedProject['settings']);
    check($protectedSettings['_lifecycleRevisionOffset']===$protectedProject['settings']['_lifecycleRevisionOffset'],'Normal editor input cannot forge the lifecycle offset.');
    foreach([-1,$protectedProject['revision'],PHP_INT_MAX] as $badOffset) {
        $bad=$protectedProject;$bad['settings']['_lifecycleRevisionOffset']=$badOffset;
        check(is_wp_error(\OjCodeLab\Projects\Project_Schema::content_revision($bad)),'Invalid lifecycle offsets fail closed.');
    }
    as_user(10);
    check(!\OjCodeLab\Addon\Assessment_Workflow_Source::load(10,$wfContext,'read')['teacher'] && !is_wp_error(Student::show(req(['id'=>$pid]))),'Restoring the same assignment reopens only the authorized learner source and work.');
    check($GLOBALS['wpdb']->get_results('SELECT * FROM wp_oj_code_lab_project_submissions WHERE project_id='.(int)$archiveInternal.' ORDER BY id',ARRAY_A)===$storedBeforeRestore,'Archive restore does not rewrite submission, score, release or approval rows.');
    as_user(1);data(Teacher::status(req(['id'=>$pid,'archived'=>true])));as_user(10);

    // ---- P3: optional AI draft through OJ AI Dashboard's common API --------

    $aiRoot = dirname(__DIR__, 2) . '/oj-ai-dashboard/src/ExternalAssessment/';
    require_once $aiRoot . 'Assessment_Profile.php';
    require_once $aiRoot . 'Common_Assessment_Profile.php';
    $Common = \OJAI\Dashboard\ExternalAssessment\Common_Assessment_Profile::class;
    $GLOBALS['users'][10] = '학생 가';
    $submissionFull = \OjCodeLab\Projects\Submission_Repository::find_with_snapshot($sid);
    $projectFull = \OjCodeLab\Projects\Project_Repository::find($pid);
    $submissionFull['snapshot'][1]['outputs'] = array(array('type' => 'stream', 'text' => "점검 통과!\n"), array('type' => 'image', 'image' => 'iVBORw0KGgo='));
    $built = \OjCodeLab\Projects\Ai_Evidence::build($projectFull, $submissionFull);
    $evidence = $built['evidence'];
    $normalized = $Common::snapshot($evidence, 'submission-' . $sid);
    check('submission-' . $sid === $normalized['source_id'] && count($normalized['rubric']) === count($projectFull['rubric']['criteria']), 'evidence passes the real AI Dashboard common-input validator');
    $json = json_encode($evidence, JSON_UNESCAPED_UNICODE);
    check(! str_contains($json, '학생 가') && ! str_contains($json, 'iVBORw0KGgo') && ! str_contains($json, '"user'), 'no learner name, account or graph image is sent');
    check(str_contains($evidence['assignment']['instructions'], '퀴즈 프로그램') && str_contains($json, '점검 셀(학생 브라우저 결과는 참고용)') && str_contains($json, '[회고]'), 'guide text goes to instructions, check cells are labelled, reflections are answers');
    check(str_contains($json, '그래프 1개는 전달하지 않음') && str_contains($evidence['rubric'][0]['description'], '등급 사이의 점수는 쓰지 마세요'), 'omitted graphs are noted and the level table is in each criterion');
    $hintText = $projectFull['brief']['steps'][1]['hints'][0];
    $solutionText = $projectFull['solution'][0]['code'] ?? 'no-solution';
    check(! str_contains($json, $hintText) && ! str_contains($json, json_encode($solutionText, JSON_UNESCAPED_UNICODE)) && ! str_contains($json, '오답, 정답은'), 'hint text and the sample solution are not sent');

    $huge = $submissionFull;
    $huge['snapshot'] = array();
    for ($i = 0; $i < 90; $i++) {
        $huge['snapshot'][] = array('id' => 'h' . $i, 'type' => 'code', 'role' => 'work', 'locked' => false, 'code' => str_repeat("print('한글 코드')\n", 2500), 'outputs' => array(array('type' => 'stream', 'text' => str_repeat('출력', 5000))));
    }
    $big = \OjCodeLab\Projects\Ai_Evidence::build($projectFull, $huge);
    $bigNormalized = $Common::snapshot($big['evidence'], 'submission-' . $sid);
    check(strlen($Common::encode($bigNormalized)) <= 120000 && $big['notes']['answers_trimmed'] && in_array('긴 셀은 앞부분만 전달했습니다.', $big['evidence']['limitations'], true), 'a 4 MB notebook is reduced within the 120 KB contract and the cut is disclosed');
    foreach ($big['evidence']['answers'] as $answer) {
        if (! mb_check_encoding($answer['text'], 'UTF-8')) { throw new RuntimeException('FAIL: truncation broke UTF-8'); }
    }
    check(true, 'reduced answers stay valid UTF-8');

    // Real result validation, then the rubric mapping.
    $output = array('schema' => 'external_submission_assessment.v1', 'needs_review' => false, 'summary' => '대체로 잘 했습니다.', 'limitations' => array(), 'criteria' => array());
    foreach ($normalized['rubric'] as $index => $criterion) {
        $output['criteria'][] = array('id' => $criterion['id'], 'score' => 0 === $index ? $criterion['max_score'] : 17.5, 'feedback' => '<b>의견</b>', 'evidence' => '셀 2 근거');
    }
    $result = $Common::output($output, $normalized);
    $draft = \OjCodeLab\Projects\Ai_Evidence::suggest($projectFull['rubric'], $result);
    check(0 === $draft['criteria'][0]['level'] && '충분히 충족' === $draft['criteria'][0]['levelLabel'], 'an exact level score becomes a suggested level');
    check(null === $draft['criteria'][1]['level'] && 17.5 === $draft['criteria'][1]['score'] && $draft['criteria'][1]['needsReview'] && $draft['needsReview'], 'an off-grid score is shown but never rounded into a level');
    $pointsDraft = \OjCodeLab\Projects\Ai_Evidence::suggest(array('mode' => 'points', 'maxPoints' => 100), array('criteria' => array(array('id' => 'total', 'score' => 88, 'feedback' => 'ok'))));
    check(88.0 === $pointsDraft['criteria'][0]['score'] && ! $pointsDraft['needsReview'], 'total-score rubrics map the score directly');
    $pointsEvidence = \OjCodeLab\Projects\Ai_Evidence::build(array_merge($projectFull, array('rubric' => array('mode' => 'points', 'maxPoints' => 100))), $submissionFull)['evidence'];
    check('total' === $Common::snapshot($pointsEvidence, 'submission-' . $sid)['rubric'][0]['id'], 'total-score rubric is a single valid criterion');

    // Source provider: re-checks the actor's evaluate right on every call.
    \OjCodeLab\Projects\Ai_Assessment::register();
    $sources = apply_filters('oj_ai_external_assessment_sources_v1', array());
    $source = $sources['oj-code-lab-project'] ?? null;
    check(is_object($source) && '1.0' === $source->version(), 'source provider is registered under its own key');
    check($Common::snapshot($source->snapshot('submission-' . $sid, 1), 'submission-' . $sid)['source_id'] === 'submission-' . $sid, 'assigned teacher snapshot is valid');
    $denied = 0;
    foreach (array(array('submission-' . $sid, 2), array('submission-' . $sid, 10), array('submission-999999', 1), array('../etc', 1)) as $case) {
        try { $source->snapshot($case[0], $case[1]); } catch (RuntimeException) { $denied++; }
    }
    check(4 === $denied, 'other teachers, learners, unknown and malformed ids are refused');

    // REST: no AI Dashboard -> manual only; with a gateway -> consent, enqueue, mapped draft.
    as_user(1);
    check(false === data(Teacher::learner(req(array('id' => $pid, 'user_id' => 10))))['aiAvailable'], 'without AI Dashboard the grading sheet shows no AI section');
    check(false === data(Teacher::ai_status(req(array('id' => $pid, 'submission_id' => $sid))))['installed'], 'AI status reports not installed and grading stays manual');
    $fakeAi = new class($Common, $source) {
        public array $calls = array();
        public ?array $stored = null;
        public function __construct(private string $common, private object $source) {}
        public function version(): string { return '1.0'; }
        public function contracts(): array { return array('oj_ml_ai_evidence.v1', 'oj_ai_assessment_evidence.v1'); }
        public function status(string $src, string $id, int $actor): array {
            $snapshot = ($this->common)::snapshot($this->source->snapshot($id, $actor), $id);
            $this->calls[] = array('status', $src, $id, $actor);
            return array('available' => true, 'code' => '', 'consent_fingerprint' => 'fp-1', 'result' => $this->stored);
        }
        public function get(string $src, string $id, int $actor): array { return $this->status($src, $id, $actor); }
        public function enqueue(string $src, string $id, int $actor, array $consent): array {
            $this->calls[] = array('enqueue', $src, $id, $actor, $consent);
            if (true !== $consent['approved'] || 'fp-1' !== $consent['routingFingerprint']) {
                return array('available' => false, 'code' => 'assessment_consent_required', 'consent_fingerprint' => '', 'result' => null);
            }
            $this->stored = array('state' => 'queued', 'error_code' => '', 'created_at' => '2026-11-23 12:00:00');
            return $this->status($src, $id, $actor);
        }
    };
    add_filter('oj_ai_external_assessment_gateway_v1', static fn ($prior) => $fakeAi);
    check(true === data(Teacher::learner(req(array('id' => $pid, 'user_id' => 10))))['aiAvailable'], 'with AI Dashboard ready the AI section is offered');
    $st = data(Teacher::ai_status(req(array('id' => $pid, 'submission_id' => $sid))));
    check($st['installed'] && $st['routingReady'] && 'fp-1' === $st['consentFingerprint'] && null === $st['run'] && $st['sent']['reflections'] >= 2, 'status exposes routing, consent fingerprint and what will be sent');
    check(400 === status(Teacher::ai_request(req(array('id' => $pid, 'submission_id' => $sid)))), 'requests without explicit consent are refused before reaching AI Dashboard');
    $queued = data(Teacher::ai_request(req(array('id' => $pid, 'submission_id' => $sid, 'approved' => true, 'routingFingerprint' => 'fp-1'))));
    check('queued' === $queued['run']['state'] && 'enqueue' === $fakeAi->calls[count($fakeAi->calls) - 2][0] && 'oj-code-lab-project' === $fakeAi->calls[count($fakeAi->calls) - 2][1], 'consented request is queued under this addon source');
    $fakeAi->stored = array('state' => 'ready', 'error_code' => '', 'created_at' => '2026-11-23 12:00:00') + $result;
    $ready = data(Teacher::ai_status(req(array('id' => $pid, 'submission_id' => $sid))));
    check(0 === $ready['draft']['criteria'][0]['level'] && $ready['draft']['needsReview'], 'ready result arrives as a mapped, teacher-only draft');
    as_user(2);
    check(403 === status(Teacher::ai_status(req(array('id' => $pid, 'submission_id' => $sid)))), 'teachers outside the class cannot read or request AI drafts');
    $learnerRoutes = array_filter(array_keys($GLOBALS['routes']), static fn (string $route): bool => str_starts_with($route, '/my-projects'));
    check(array() === array_filter($learnerRoutes, static fn (string $route): bool => str_contains($route, '/ai')), 'no learner route exposes AI drafts');
    as_user(10);
    check(403 === status(Teacher::can_manage()), 'learners cannot reach the teacher AI routes');
    $GLOBALS['filters']['oj_ai_external_assessment_gateway_v1'] = array();

    // The real AI Dashboard gateway (memory store, scripted model) end to end.
    require_once $aiRoot . 'Assessment_Store.php';
    require_once $aiRoot . 'Assessment_Gateway_V1.php';
    $memoryStore = new class implements \OJAI\Dashboard\ExternalAssessment\Assessment_Store {
        public array $runs = array();
        public function latest(string $source, string $source_id): ?array {
            $match = array_values(array_filter($this->runs, static fn ($run) => $run['source'] === $source && $run['source_id'] === $source_id));
            return $match ? end($match) : null;
        }
        public function enqueue(array $metadata): array {
            $existing = $this->latest($metadata['source'], $metadata['source_id']);
            if ($existing && $existing['input_hash'] === $metadata['input_hash'] && in_array($existing['state'], array('queued', 'running', 'ready', 'needs_review'), true)) { return $existing; }
            $run = $metadata + array('run_id' => 'run-' . (count($this->runs) + 1), 'state' => 'queued', 'error_code' => '', 'created_at' => '2026-11-23 12:00:00');
            $this->runs[$run['run_id']] = $run;
            return $run;
        }
        public function claim(): ?array {
            foreach ($this->runs as $id => $run) { if ('queued' === $run['state']) { $this->runs[$id]['state'] = 'running'; return $this->runs[$id]; } }
            return null;
        }
        public function finish(array $run, string $state, ?array $result, string $error_code = ''): void {
            $this->runs[$run['run_id']] = array_merge($this->runs[$run['run_id']], array('state' => $state, 'error_code' => $error_code, 'stored' => $result));
        }
        public function result(array $run): ?array { return $this->runs[$run['run_id']]['stored'] ?? null; }
        public function release(): void {}
    };
    $sent = array();
    $realGateway = new \OJAI\Dashboard\ExternalAssessment\Assessment_Gateway_V1(
        $memoryStore,
        static fn (): mixed => apply_filters('oj_ai_external_assessment_sources_v1', array()),
        static fn (string $task): ?array => 'addon.oj_ai_dashboard.external_submission_assessment' === $task ? array('fingerprint' => 'fp-real') : null,
        static function (array $run, array $input) use (&$sent): array {
            $sent[] = $input;
            $criteria = array();
            foreach ($input['rubric'] as $index => $criterion) {
                $criteria[] = array('id' => $criterion['id'], 'score' => 0 === $index ? $criterion['max_score'] : 12.5, 'feedback' => '의견 ' . $index, 'evidence' => 'cell-002')
                    + (0 === $index && isset($criterion['levels']) ? array('levelId' => $criterion['levels'][0]['id']) : array());
            }
            return array('success' => true, 'routing_fingerprint' => 'fp-real', 'output' => array('schema' => 'external_submission_assessment.v1', 'needs_review' => false, 'criteria' => $criteria, 'summary' => '종합 의견', 'limitations' => array()));
        },
        static function (): void {}
    );
    add_filter('oj_ai_external_assessment_gateway_v1', static fn ($prior) => $realGateway);
    as_user(1);
    $before = data(Teacher::ai_status(req(array('id' => $pid, 'submission_id' => $sid))));
    check($before['routingReady'] && 'fp-real' === $before['consentFingerprint'] && null === $before['run'], 'real gateway accepts the source and reports routing');
    $wrong = data(Teacher::ai_request(req(array('id' => $pid, 'submission_id' => $sid, 'approved' => true, 'routingFingerprint' => 'stale-fp'))));
    check('assessment_consent_required' === $wrong['code'] && array() === $memoryStore->runs, 'a stale routing fingerprint is refused by the real gateway');
    $queuedReal = data(Teacher::ai_request(req(array('id' => $pid, 'submission_id' => $sid, 'approved' => true, 'routingFingerprint' => 'fp-real'))));
    check('queued' === $queuedReal['run']['state'], 'real gateway queues the consented request');
    as_user(0);
    $realGateway->run_once();
    check(1 === count($sent) && ! str_contains(json_encode($sent[0], JSON_UNESCAPED_UNICODE), '학생 가') && ! isset($sent[0]['source_id']), 'the queued run re-reads the source as the teacher and sends no identity');
    as_user(1);
    $readyReal = data(Teacher::ai_status(req(array('id' => $pid, 'submission_id' => $sid))));
    check('needs_review' === $readyReal['run']['state'] || 'ready' === $readyReal['run']['state'], 'the run completes through real result validation');
    check(isset($sent[0]['rubric'][0]['levels'], $sent[0]['output_contract']) && 'level-0' === $sent[0]['rubric'][0]['levels'][0]['id'] && ! str_contains($sent[0]['rubric'][0]['description'], '점:'), 'with AI Dashboard 1.2.31 the rubric levels are sent as a fixed choice');
    check(0 === $readyReal['draft']['criteria'][0]['level'] && null === $readyReal['draft']['criteria'][1]['level'] && null === $readyReal['draft']['criteria'][1]['score'] && $readyReal['draft']['needsReview'], 'the chosen level ID maps back; an off-grid score is dropped for teacher review');
    check(! \OjCodeLab\Projects\Ai_Assessment::supports_levels($fakeAi) && \OjCodeLab\Projects\Ai_Assessment::supports_levels($realGateway), 'levels are sent only when the gateway advertises them');
    $lvRubric = \OjCodeLab\Projects\Project_Repository::find($pid)['rubric'];
    $older = \OjCodeLab\Projects\Ai_Evidence::build(\OjCodeLab\Projects\Project_Repository::find($pid), \OjCodeLab\Projects\Submission_Repository::find_with_snapshot($sid), false)['evidence'];
    check(! isset($older['rubric'][0]['levels']) && str_contains($older['rubric'][0]['description'], '점'), 'an older AI Dashboard still gets the level table in the description');
    $forged = \OjCodeLab\Projects\Ai_Evidence::suggest($lvRubric, array('criteria' => array(array('id' => $lvRubric['criteria'][0]['id'], 'score' => (float) $lvRubric['criteria'][0]['levels'][0]['points'], 'levelId' => 'level-1'))));
    check(0 === $forged['criteria'][0]['level'], 'a level ID that disagrees with the score never overrides the score match');
    $again = data(Teacher::ai_request(req(array('id' => $pid, 'submission_id' => $sid, 'approved' => true, 'routingFingerprint' => 'fp-real'))));
    check(1 === count($memoryStore->runs) && null !== $again['draft'], 'the same input is not sent twice');
    // Losing the class role invalidates later reads.
    $gateway->teachers['group|7'] = array(2);
    check(403 === status(Teacher::ai_status(req(array('id' => $pid, 'submission_id' => $sid)))), 'a teacher removed from the class can no longer read the draft');
    check('assessment_source_unavailable' === $realGateway->status('oj-code-lab-project', 'submission-' . $sid, 1)['code'], 'the gateway itself refuses the source for that teacher');
    $gateway->teachers['group|7'] = array(1);
    $GLOBALS['filters']['oj_ai_external_assessment_gateway_v1'] = array();

    // ---- P2 (1.7.0): teacher-browser execution check and bulk grading ------

    $V = \OjCodeLab\Projects\Verification::class;
    $logic = $projectFull['rubric']['criteria'][1];
    check(400 === status($V::config(array('mode' => 'browser', 'checks' => ''), $projectFull['rubric'])), 'checks are required when the execution check is on');
    check(400 === status($V::config(array('mode' => 'browser', 'checks' => 'check("a", True)', 'correctness' => array('criterionId' => 'nope')), $projectFull['rubric'])), 'the correctness criterion must exist in the rubric');
    check(400 === status($V::config(array('mode' => 'browser', 'checks' => 'x', 'correctness' => array('criterionId' => $logic['id'], 'thresholds' => array(50, 80, 0))), $projectFull['rubric'])), 'higher levels need equal or higher thresholds');
    $cfg = $V::config(array('mode' => 'browser', 'checks' => "check('a', True)", 'datasets' => array(1, '1', 0, -3), 'correctness' => array('criterionId' => $logic['id'], 'thresholds' => array(90, 60))), $projectFull['rubric']);
    check(array(1) === $cfg['datasets'] && array(90.0, 60.0, 0.0) === $cfg['correctness']['thresholds'], 'datasets are deduplicated and the last threshold defaults to 0');
    $res = $V::result(array('tests' => array(array('name' => 'a', 'passed' => true, 'points' => 3), array('name' => 'b', 'passed' => 'yes', 'points' => 1), array('name' => str_repeat('가', 500), 'passed' => true)), 'outputs' => array(array('cell' => 'c1', 'text' => str_repeat('출', 3000)))), $cfg);
    check(false === $res['tests'][1]['passed'] && strlen($res['tests'][2]['name']) <= 200 && strlen($res['outputs'][0]['text']) <= 2000 && mb_check_encoding($res['outputs'][0]['text'], 'UTF-8'), 'posted results are normalized (strict booleans, bounded UTF-8 text)');
    check(array('passed' => 2, 'total' => 3, 'points' => 4.0, 'maxPoints' => 5.0, 'rate' => 80.0) === $V::summary($res), 'pass rate is weighted by points');
    check(1 === $V::suggest($cfg, 'done', $res)['level'] && null === $V::suggest($cfg, 'failed', $res), 'the rule picks the highest level whose threshold is met, never from a failed run');
    $other = $cfg; $other['checks'] = "check('b', True)";
    check(null === $V::suggest($other, 'done', $res) && 'outdated' === $V::present($other, 'done', $res)['status'], 'results from different check code are outdated');
    $DG = \OjCodeLab\Projects\Draft_Grade::class;
    $ids = array_column($projectFull['rubric']['criteria'], 'id');
    $partial = $DG::compose($projectFull['rubric'], array('criterionId' => $ids[1], 'level' => 1, 'rate' => 80.0), array('criteria' => array(array('id' => $ids[0], 'level' => 0), array('id' => $ids[1], 'level' => 2), array('id' => $ids[2], 'level' => null)), 'summary' => 's'));
    check(null === $partial['grade'] && 'check' === $partial['sources'][$ids[1]] && 1 === count($partial['missing']), 'the check rule wins for its criterion and a missing AI level blocks the proposal');
    $full = $DG::compose($projectFull['rubric'], array('criterionId' => $ids[1], 'level' => 1, 'rate' => 80.0), array('criteria' => array(array('id' => $ids[0], 'level' => 0), array('id' => $ids[2], 'level' => 1)), 'summary' => 's'));
    check(array($ids[0] => 0, $ids[1] => 1, $ids[2] => 1) === $full['grade']['levels'], 'a complete proposal combines the check rule and AI levels');

    // An assignment with the check on.
    as_user(1);
    $tpl = data(Teacher::show(req(array('id' => $copy['id']))));
    $tplSettings = $tpl['settings'];
    $tplSettings['verification'] = array('mode' => 'browser', 'checks' => "check('목록 3개', len(quiz) >= 3)\ncheck('대소문자', check('A', 'a'))", 'datasets' => array(), 'correctness' => array('criterionId' => $logic['id'], 'thresholds' => array(100, 50, 0)));
    $tpl = data(Teacher::update(req(array('id' => $tpl['id'], 'revision' => $tpl['revision'], 'title' => $tpl['title'], 'summary' => '', 'brief' => $tpl['brief'], 'starter' => $tpl['starter'], 'solution' => $tpl['solution'], 'rubric' => $tpl['rubric'], 'settings' => $tplSettings))));
    check('browser' === $tpl['settings']['verification']['mode'], 'teacher turns the execution check on in the template');
    $pid2 = data(Teacher::assign(req(array('id' => $tpl['id'], 'contextType' => 'group', 'contextId' => '7'))))['id'];
    as_user(10);
    $open2 = data(Student::show(req(array('id' => $pid2))));
    check(! isset($open2['project']['settings']['verification']) && ! str_contains(json_encode($open2, JSON_UNESCAPED_UNICODE), '목록 3개'), 'learners never receive the hidden check code');
    $cells2 = $open2['cells']; $cells2[1]['code'] .= "\n# 완성\n";
    data(Student::save(req(array('id' => $pid2, 'formatVersion' => 3, 'revision' => 0, 'cells' => $cells2))));
    $sub2 = data(Student::submit(req(array('id' => $pid2, 'revision' => 1, 'reflection' => $answers))))['submission'];
    as_user(2);
    check(403 === status(Teacher::verification(req(array('id' => $pid2)))), 'other teachers cannot open the check queue');
    as_user(1);
    $queue = data(Teacher::verification(req(array('id' => $pid2))));
    check(1 === count($queue['queue']) && $queue['queue'][0]['id'] === $sub2['id'] && str_contains($queue['verification']['checks'], '목록 3개'), 'the check page receives the queue and the hidden checks');
    $snap = data(Teacher::snapshot(req(array('id' => $pid2, 'submission_id' => $sub2['id']))));
    check(is_array($snap['cells']) && 64 === strlen($snap['contentHash']), 'the check page loads the stored snapshot and its hash');
    check(409 === status(Teacher::save_check(req(array('id' => $pid2, 'submission_id' => $sub2['id'], 'contentHash' => str_repeat('0', 64), 'status' => 'done', 'result' => array())))), 'a result for different content is refused');
    $saved = data(Teacher::save_check(req(array('id' => $pid2, 'submission_id' => $sub2['id'], 'contentHash' => $snap['contentHash'], 'status' => 'done', 'result' => array('tests' => array(array('name' => '목록 3개', 'passed' => true, 'points' => 1), array('name' => '대소문자', 'passed' => false, 'points' => 1, 'message' => 'False')), 'outputs' => array(array('cell' => 'cell-2', 'text' => '점검 통과!'), array('cell' => 'cell-3', 'text' => '', 'error' => 'AssertionError')), 'runtime' => 'Pyodide 0.26.4')))));
    check(50.0 === $saved['summary']['rate'] && 1 === $saved['suggestion']['level'], 'saved check returns the pass rate and the rule-based level');
    check(array() === data(Teacher::verification(req(array('id' => $pid2))))['queue'], 'checked submissions leave the queue');
    $detail2 = data(Teacher::learner(req(array('id' => $pid2, 'user_id' => 10))));
    check('done' === $detail2['submissions'][0]['check']['status'] && ! isset($detail2['submissions'][0]['checkResult']), 'the grading view shows the check summary, not the raw result');
    $roster2 = data(Teacher::roster(req(array('id' => $pid2))));
    $row10 = array_values(array_filter($roster2['rows'], static fn ($r) => 10 === $r['userId']))[0];
    check('done' === $row10['checkStatus'] && $row10['submissionId'] === $sub2['id'], 'the roster lists check status and the latest submission id');
    $withCheck = \OjCodeLab\Projects\Submission_Repository::find_with_snapshot($sub2['id']);
    $ev2 = \OjCodeLab\Projects\Ai_Evidence::build(\OjCodeLab\Projects\Project_Repository::find($pid2), $withCheck);
    $ev2json = json_encode($ev2['evidence'], JSON_UNESCAPED_UNICODE);
    check(str_contains($ev2json, '교사 환경 재실행 검증 결과') && str_contains($ev2json, '대소문자: 실패') && ! str_contains($ev2json, '[실행 출력]') && $ev2['notes']['verified'], 'AI input uses the verified re-run instead of learner-browser outputs');
    check(str_contains(implode(' ', $ev2['evidence']['limitations']), '교사 브라우저에서 제출본을 다시 실행'), 'AI is told the outputs come from the teacher re-run');
    $Common::snapshot($ev2['evidence'], 'submission-' . $sub2['id']);
    check(true, 'verified evidence still passes the real AI Dashboard validator');

    // Bulk actions.
    check(400 === status(Teacher::bulk(req(array('id' => $pid2, 'action' => 'approve', 'submissionIds' => array())))), 'bulk needs a selection');
    check(400 === status(Teacher::bulk(req(array('id' => $pid2, 'action' => 'ai_request', 'submissionIds' => array($sub2['id']))))), 'bulk AI requests need explicit consent');
    $approve = data(Teacher::bulk(req(array('id' => $pid2, 'action' => 'approve', 'submissionIds' => array($sub2['id'], 999999)))));
    check(0 === $approve['done'] && str_contains($approve['results'][0]['reason'], '제안이 없는 항목') && '제출을 찾을 수 없습니다.' === $approve['results'][1]['reason'], 'without AI drafts approval is skipped with the missing criteria named');
    $release = data(Teacher::bulk(req(array('id' => $pid2, 'action' => 'release', 'submissionIds' => array($sub2['id'])))));
    check(0 === $release['done'] && '아직 평가하지 않은 제출입니다.' === $release['results'][0]['reason'], 'ungraded submissions are not released');
    $levelsAll = array(); foreach ($projectFull['rubric']['criteria'] as $c) { $levelsAll[$c['id']] = 1; }
    data(Teacher::grade(req(array('id' => $pid2, 'submission_id' => $sub2['id'], 'grade' => array('levels' => $levelsAll), 'feedback' => '수동', 'release' => false))));
    $release = data(Teacher::bulk(req(array('id' => $pid2, 'action' => 'release', 'submissionIds' => array($sub2['id'])))));
    check(1 === $release['done'], 'graded submissions are released in bulk');
    $again = data(Teacher::bulk(req(array('id' => $pid2, 'action' => 'approve', 'submissionIds' => array($sub2['id'])))));
    check('이미 평가한 제출입니다. 바꾸려면 개별로 수정하세요.' === $again['results'][0]['reason'], 'bulk approval never overwrites an existing grade');
    as_user(10);
    check(null !== data(Student::show(req(array('id' => $pid2))))['submissions'][0]['score'], 'the bulk-released grade reaches the learner');
    as_user(2);
    $denied = data(Teacher::bulk(req(array('id' => $pid2, 'action' => 'release', 'submissionIds' => array($sub2['id'])))));
    check('이 학생을 평가할 권한이 없습니다.' === $denied['results'][0]['reason'], 'bulk actions re-check each learner');

    // ---- D-016: score approval, feedback approval and release are separate --
    as_user(1);
    $pid3 = data(Teacher::assign(req(array('id' => $tpl['id'], 'contextType' => 'group', 'contextId' => '7'))))['id'];
    $p3 = Projects::find($pid3);
    $Subs = \OjCodeLab\Projects\Submission_Repository::class;
    $s10 = (int) $Subs::insert($p3['internalId'], 10, 1, array(), str_repeat('a', 64), array(), array(), '2026-11-30 09:00:00');
    $s11 = (int) $Subs::insert($p3['internalId'], 11, 1, array(), str_repeat('b', 64), array(), array(), '2026-11-30 09:00:00');
    $bulk3 = static fn (string $action, array $ids, array $options = []): array => data(Teacher::bulk(req(array('id' => $pid3, 'action' => $action, 'submissionIds' => $ids) + $options)));
    $preview3 = static fn (array $ids, array $options = []): array => data(Teacher::publication_preview(req(['id'=>$pid3, 'submissionIds'=>implode(',', $ids)] + $options)))['items'];
    $row3 = static function (int $uid) use ($pid3): array { return array_column(data(Teacher::roster(req(array('id' => $pid3))))['rows'], null, 'userId')[$uid]; };
    $fb = $bulk3('approve_feedback', array($s10));
    check(0 === $fb['done'] && '점수를 먼저 승인해야 합니다.' === $fb['results'][0]['reason'], 'feedback approval skips learners whose score is not approved');
    check('아직 평가하지 않은 제출입니다.' === $bulk3('release', array($s10))['results'][0]['reason'], 'publishing skips learners whose score is not approved');
    check(null === $row3(10)['feedbackApproved'] && 'submitted' === $row3(10)['state'], 'skipped approvals leave the learner untouched');
    $draftGrade = array('id' => $pid3, 'submission_id' => $s10, 'grade' => array('levels' => $levelsAll), 'feedback' => '반복문을 잘 썼어요', 'strengths' => '조건문 활용', 'next' => '함수로 나누기', 'overall' => '성실함', 'release' => false);
    $saved3 = data(Teacher::grade(req($draftGrade + array('feedbackApproved' => false))));
    check(false === $saved3['feedbackApproved'] && '함수로 나누기' === $saved3['feedbackDetails']['next'] && array('levels' => $levelsAll) === $saved3['grade'], 'saving the score keeps the feedback bundle as an unapproved draft');
    check(false === $row3(10)['feedbackApproved'] && 'graded' === $row3(10)['state'], 'the roster shows score approved, feedback not approved');
    check(str_contains($bulk3('approve_score', array($s10))['results'][0]['reason'], '이미 평가한 제출'), 'score approval never overwrites an approved score');
    $beforePreview = $Subs::find($s10);
    $plan = $preview3([$s10, $s11]);
    check($plan[0] === ['id'=>$s10,'outcome'=>'ready','reason'=>'','republish'=>false,'feedbackApproved'=>false,'noteIncluded'=>false]
        && $plan[1]['outcome'] === 'skipped' && $Subs::find($s10) === $beforePreview, 'publication preview plans new approved scores without writing or exposing private text');
    check(400 === status(Teacher::publication_preview(req(['id'=>$pid3,'submissionIds'=>(string)$s10,'scoreScope'=>'invalid']))), 'publication preview validates the selected scope');
    $rel = $bulk3('release', array($s10));
    check(1 === $rel['done'] && '피드백 미승인 · 점수만 공개' === $rel['results'][0]['reason'], 'publishing an unapproved bundle publishes the score only and says so');
    $learnerView = Student::present_submission($Subs::find($s10));
    check(null !== $learnerView['score'] && '' === $learnerView['feedback'] && '' === $learnerView['strengths'] && false === $learnerView['feedbackApproved'], 'learners see only the score while feedback is unapproved');
    check(false === $row3(10)['feedbackApproved'], 'publishing does not approve feedback');
    check($preview3([$s10])[0]['outcome'] === 'skipped' && $bulk3('release', [$s10])['done'] === 0, 'unchanged effective public snapshot is skipped by preview and write path');
    $before = $Subs::find($s10);
    $fb = $bulk3('approve_feedback', array($s10, $s11));
    $after = $Subs::find($s10);
    check(1 === $fb['done'] && '점수를 먼저 승인해야 합니다.' === $fb['results'][1]['reason'], 'feedback approval runs per learner');
    check($after['feedbackApproved'] && $after['releasedAt'] === $before['releasedAt'] && $after['score'] === $before['score'] && $after['gradeRevision'] === $before['gradeRevision'] && $after['grade'] === $before['grade'], 'feedback approval leaves score, revision and release state alone');
    $learnerView = Student::present_submission($after);
    check('' === $learnerView['feedback'] && '' === $learnerView['strengths'] && '' === $learnerView['overall'] && false === $learnerView['feedbackApproved'], 'approving feedback keeps the earlier score-only release until explicitly released again');
    $beforePreview = $Subs::find($s10);
    $plan = $preview3([$s10]);
    check($plan[0]['outcome'] === 'ready' && $plan[0]['republish'] === true && $plan[0]['feedbackApproved'] === true && $Subs::find($s10) === $beforePreview, 'changed approved feedback is selectable for manual republishing without changing its public snapshot');
    check(1 === $bulk3('release', array($s10))['done'], 'approved feedback requires an explicit re-release');
    $learnerView = Student::present_submission($Subs::find($s10));
    check('반복문을 잘 썼어요' === $learnerView['feedback'] && '조건문 활용' === $learnerView['strengths'] && '성실함' === $learnerView['overall'] && true === $learnerView['feedbackApproved'], 'explicit re-release publishes the approved feedback bundle');
    check($preview3([$s10], ['scoreScope'=>'total'])[0]['outcome'] === 'ready', 'changed score-scope option is a republish target even when the result is up to date');
    check($bulk3('release', [$s10], ['scoreScope'=>'total'])['done'] === 1 && Student::present_submission($Subs::find($s10))['grade'] === null
        && $preview3([$s10], ['scoreScope'=>'total'])[0]['outcome'] === 'skipped', 'explicit total-only republish hides criteria and then becomes up to date');
    check($bulk3('release', [$s10], ['scoreScope'=>'criteria'])['done'] === 1, 'criteria may be explicitly republished after a total-only release');
    check('이미 피드백을 승인했습니다.' === $bulk3('approve_feedback', array($s10))['results'][0]['reason'], 'feedback approval is not repeated');
    $kept = data(Teacher::grade(req(array_replace($draftGrade, array('release' => true, 'feedbackApproved' => true)))));
    check($kept['feedbackApproved'] && $kept['feedbackApprovedAt'] === $after['feedbackApprovedAt'], 'resaving unchanged feedback keeps the approval');
    $edited = data(Teacher::grade(req(array_replace($draftGrade, array('next' => '테스트 추가하기', 'feedbackApproved' => false)))));
    check(false === $edited['feedbackApproved'] && null === $edited['releasedAt'], 'editing the feedback clears its approval (saved privately)');
    check('조건문 활용' === Student::present_submission($Subs::find($s10))['strengths'], 'the earlier published feedback stays until the next release');
    $beforePreview = $Subs::find($s10);
    $plan = $preview3([$s10]);
    check($plan[0]['outcome'] === 'ready' && $plan[0]['republish'] === true && $Subs::find($s10) === $beforePreview,
        'a private regrade with an earlier public snapshot is a manual republish target, not a new automatic publication');
    // Results saved before D-016 carry no flag: an existing confirmation means score and feedback approved.
    $GLOBALS['wpdb']->update('wp_oj_code_lab_project_submissions', array('grade' => json_encode(array('levels' => $levelsAll)), 'feedback' => '예전 의견', 'score' => 3, 'graded_by' => 1, 'graded_at' => '2026-10-01 10:00:00', 'released_at' => '2026-10-02 10:00:00'), array('id' => $s11));
    $legacy11 = $Subs::find($s11);
    check(true === $legacy11['feedbackApproved'] && true === $row3(11)['feedbackApproved'] && '예전 의견' === Student::present_submission($legacy11)['feedback'], 'legacy confirmed results read as score and feedback approved');
    check('이미 피드백을 승인했습니다.' === $bulk3('approve_feedback', array($s11))['results'][0]['reason'], 'legacy results need no second approval');
    $sheets = data(Teacher::report_sheets(req(array('id' => $pid3, 'submissionIds' => $s10 . ',' . $s11 . ',999999'))));
    check(2 === count($sheets['sheets']) && 1 === $sheets['skipped'] && '학생 가' === $sheets['sheets'][0]['displayName'], 'report sheets cover the chosen learners and count what is left out');
    check('테스트 추가하기' === $sheets['sheets'][0]['next'] && false === $sheets['sheets'][0]['feedbackApproved'] && null === $sheets['sheets'][0]['releasedAt'] && count($sheets['criteria']) === count($levelsAll), 'teacher sheets include unapproved content with its state');
    check(400 === status(Teacher::report_sheets(req(array('id' => $pid3, 'submissionIds' => '')))), 'report sheets need a selection');
    as_user(2);
    check(403 === status(Teacher::publication_preview(req(['id'=>$pid3,'submissionIds'=>(string)$s10]))), 'publication preview denies an unrelated teacher');
    check(403 === status(Teacher::report_sheets(req(array('id' => $pid3, 'submissionIds' => (string) $s10)))), 'teachers outside the group cannot print sheets');
    check('이 학생을 평가할 권한이 없습니다.' === $bulk3('approve_feedback', array($s10))['results'][0]['reason'], 'feedback approval re-checks the evaluate right');
    as_user(1);

    // ---- 1.11.0: assignments made for a class earlier keep working ----------

    $legacyRow = Projects::find($pid2);
    $legacyMade = Projects::create(array(
        'kind' => 'assignment', 'sourceId' => $legacyRow['sourceId'], 'ownerUserId' => 1, 'visibility' => 'private', 'status' => 'published',
        'contextType' => 'class', 'contextId' => '5', 'contextLabel' => '1학년 5반',
        'title' => '이전 수업 과제', 'summary' => '', 'brief' => $legacyRow['brief'], 'starter' => $legacyRow['starter'],
        'rubric' => $legacyRow['rubric'], 'solution' => $legacyRow['solution'], 'settings' => $legacyRow['settings'],
    ));
    check(is_array($legacyMade) && 'class' === $legacyMade['context']['type'], 'a class-targeted assignment from before 1.11.0 exists');
    $legacyId = $legacyMade['id'];
    as_user(1);
    $listedLegacy = array_values(array_filter(data(Teacher::index(req(array('view' => 'assignments'))))['items'], static fn ($i) => $i['id'] === $legacyId));
    check(1 === count($listedLegacy) && true === $listedLegacy[0]['legacyClassTarget'], 'the teacher still lists the class assignment, marked as 이전 수업 대상');
    as_user(10);
    check(in_array($legacyId, array_column(data(Student::index())['items'], 'id'), true), 'class members keep seeing the old assignment');
    $legacyOpen = data(Student::show(req(array('id' => $legacyId))));
    $legacyCells = $legacyOpen['cells']; $legacyCells[1]['code'] .= "\n# 이전 수업\n";
    check(1 === data(Student::save(req(array('id' => $legacyId, 'formatVersion' => 3, 'revision' => 0, 'cells' => $legacyCells))))['revision'], 'class members keep saving work on the old assignment');
    as_user(1);
    $legacyRoster = data(Teacher::roster(req(array('id' => $legacyId))));
    check(2 === count($legacyRoster['rows']), 'the teacher still reads the class roster of the old assignment');
    $legacyShown = data(Teacher::show(req(array('id' => $legacyId))));
    check($legacyShown['legacyClassTarget'] && array('7') === array_column($legacyShown['assignableGroups'], 'id'), 'the old assignment offers only the teacher groups for retargeting');
    $base = array('id' => $legacyId, 'revision' => $legacyShown['revision'], 'title' => $legacyShown['title'], 'settings' => $legacyShown['settings']);
    check('class' === data(Teacher::update(req($base)))['context']['type'], 'saving settings alone never converts the target');
    $base['revision']++;
    check(400 === status(Teacher::update(req($base + array('contextType' => 'class', 'contextId' => '6')))), 'retargeting to another class is refused');
    check(403 === status(Teacher::update(req($base + array('contextType' => 'group', 'contextId' => '8')))), 'retargeting to a group the teacher cannot assign is refused');
    $moved = data(Teacher::update(req($base + array('contextType' => 'group', 'contextId' => '7'))));
    check('group' === $moved['context']['type'] && '1학년 5반 그룹' === $moved['context']['label'] && false === $moved['legacyClassTarget'], 'retargeting to a group changes only the target');
    check(409 === status(Teacher::update(req(array('id' => $legacyId, 'revision' => $moved['revision'], 'title' => $moved['title'], 'settings' => $moved['settings'], 'contextType' => 'group', 'contextId' => '8')))), 'a group assignment is not retargeted again');
    as_user(10);
    check(1 === data(Student::show(req(array('id' => $legacyId))))['revision'], 'learner work survives the retarget');

    // Learning workspace reads the same real grades through an independently authorized group.
    $gateway->teachers['group|group:7']=[1]; $gateway->learners['group|group:7']=[10,11];
    use_gateway($gateway);
    $GLOBALS['wpdb']->query("UPDATE wp_oj_code_lab_projects SET context_id='group:7' WHERE context_type='group' AND context_id='7'");
    $workspace = [\OjCodeLab\Addon\Learning_Workspace::class, 'query'];
    $builder = new \CodingPanda\OjPlatform\Kernel\Addon\AddonManifestBuilder();
    \OjCodeLab\Addon\Oj_Platform_Registration::manifest($builder);
    $manifest = $builder->close();
    if (method_exists($builder,'registerLearningWorkspace')) {
        check($manifest->contributionCounts()['learning_workspace']===1 && $manifest->learningWorkspace()['label']==='코드랩 프로젝트','One Code Lab workspace in native builder.');
        $workspace=$manifest->learningWorkspace()['query'];
    }
    $GLOBALS['caps'][1][] = \CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_projects');
    $GLOBALS['caps'][10][] = \CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_use');
    as_user(1);
    $q=['actor_id'=>1,'teacher'=>true,'scope'=>'assessments','class_id'=>0,'group_ids'=>[7,8],'offset'=>0,'limit'=>100];
    $all=$workspace($q); check(count($all)>=4 && count(array_unique(array_column($all,'student_id')))===2,'Workspace includes the authorized group roster.');
    $candidateRoster=$gateway->learners['group|group:7'];$gateway->learners['group|group:7']=[];
    $rosterCalls=$gateway->workspaceRosterCalls;
    try {
        $candidates=$workspace($q+['view'=>'gradebook_candidates']);
        check(count($candidates)===count(array_unique(array_column($all,'ref')))&&$gateway->workspaceRosterCalls===$rosterCalls,'Candidate projects exist with no learners and do not query their roster.');
        check(!array_intersect(['student_id','state','score','rubric','metrics'],array_keys($candidates[0])),'Project candidates carry deployment metadata only.');
        check($workspace(array_replace($q,['view'=>'gradebook_candidates','limit'=>1,'offset'=>1]))===[$candidates[1]],'Project candidate page counts projects, not students.');
        check(!$workspace(array_replace($q,['view'=>'gradebook_candidates','group_ids'=>[0,99]]))&&!$workspace(array_replace($q,['view'=>'gradebook_candidates','actor_id'=>2])),'Project candidates reject foreign group and actor.');
        as_user(10);
        check(!$workspace(array_replace($q,['view'=>'gradebook_candidates','teacher'=>false,'actor_id'=>10])),'Learner cannot request project candidates.');
    } finally { $gateway->learners['group|group:7']=$candidateRoster;as_user(1); }
    for($i=0;$i<count($all);$i++) {
        check($workspace(array_replace($q,['offset'=>$i,'limit'=>1]))===[$all[$i]],'Flattened roster page replays exactly.');
    }
    $choices=array_replace($q,['scope'=>'choices']);$list=$workspace($choices);
    check(count($list)>=2 && $workspace(array_replace($choices,['offset'=>1,'limit'=>1]))===[$list[1]],'Bounded chooser pages.');
    $exact=array_replace($choices,['scope'=>'resolve','ref'=>'code-lab:'.$pid2]);
    check(count($workspace($exact))===1 && $workspace(array_replace($exact,['group_ids'=>[8]]))===[],'Resolve only exact assigned target.');
    $s=array_replace($q,['actor_id'=>10,'teacher'=>false]);
    $GLOBALS['wpdb']->query("UPDATE wp_oj_code_lab_project_submissions SET released_at=NULL,score=17,previous_public=NULL WHERE id=".(int)$sub2['id']);
    as_user(10);$mine=$workspace($s);
    $one=array_values(array_filter($mine,static fn($r)=>$r['ref']==='code-lab:'.$pid2))[0];
    check(array_unique(array_column($mine,'student_id'))===[10] && $one['state']==='submitted' && !array_key_exists('score',$one) && !array_key_exists('rubric',$one), 'Student has only self and no private score or rubric.');
    $GLOBALS['wpdb']->update('wp_oj_code_lab_project_submissions',['previous_public'=>json_encode(['releasedAt'=>'2026-01-01','score'=>0,'feedback'=>'private text','grade'=>'{}'])],['id'=>$sub2['id']]);
    $pub=array_values(array_filter($workspace($s),static fn($r)=>$r['ref']==='code-lab:'.$pid2))[0];
    check($pub['state']==='published' && $pub['score']===0.0 && !isset($pub['feedback']),'Native previous public zero survives private regrade.');
    as_user(1);
    $zeroBefore=$GLOBALS['wpdb']->get_results('SELECT * FROM wp_oj_code_lab_project_submissions WHERE project_id='.(int)\OjCodeLab\Projects\Project_Repository::find($pid2)['internalId'].' ORDER BY id',ARRAY_A);
    data(Teacher::status(req(['id'=>$pid2,'archived'=>true])));
    as_user(10);
    check(!in_array('code-lab:'.$pid2,array_column($workspace($s),'ref'),true) && status(Student::show(req(['id'=>$pid2])))===404,'Archived published-zero assignment is absent from learner workspace and direct native URL.');
    as_user(1);data(Teacher::status(req(['id'=>$pid2,'archived'=>false])));as_user(10);
    $restoredZero=array_values(array_filter($workspace($s),static fn($r)=>$r['ref']==='code-lab:'.$pid2))[0];
    check($restoredZero['state']==='published' && $restoredZero['score']===0.0,'Restoration reveals the original public zero rather than an unpublished private regrade.');
    check($GLOBALS['wpdb']->get_results('SELECT * FROM wp_oj_code_lab_project_submissions WHERE project_id='.(int)\OjCodeLab\Projects\Project_Repository::find($pid2)['internalId'].' ORDER BY id',ARRAY_A)===$zeroBefore,'Public zero archive/restore preserves exact submission and publication ledger bytes.');
    foreach (['rubric','previous_public','.grade','.score'] as $unused) {
        $GLOBALS['wpdb']->failSql=$unused;
        $today=$workspace($s+['view'=>'today']);
        $summary=array_values(array_filter($today,static fn($r)=>$r['ref']==='code-lab:'.$pid2))[0];
        check($summary['student_id']===10 && $summary['state']==='submitted' && !isset($summary['score'],$summary['rubric'])
            && array_column($today,'ref')===array_column($mine,'ref'), 'Student home skips grade data without changing page order.');
    }
    $GLOBALS['wpdb']->failSql='';
    check($workspace($q)===[] && $workspace(array_replace($q,['actor_id'=>10]))===[],'Teacher flag cannot grant access.');
    $gateway->learners['group|group:7']=[11];
    check($workspace(array_replace($exact,['teacher'=>false,'actor_id'=>10]))===[],'Resolve reflects revoked membership.');
    check(!class_exists('OJML\\Playgrounds\\Platform\\LearningWorkspace',false),'No ML dependency.');
    as_user(1); $db=$GLOBALS['wpdb'];
    $gateway->learners['group|group:7']=range(10,109);
    $gateway->workspacePageSize=50; $gateway->workspaceRosterCalls=0; $db->reads=0;
    $large=$workspace($q);
    check(count($large)===100 && $db->reads<=4 && $gateway->workspaceRosterCalls===1,'100-row workspace page batches project and grade reads and one real-sized roster page.');
    $db->reads=0;
    check($workspace(array_replace($q,['limit'=>40,'view'=>'today']))===array_slice($large,0,40) && $db->reads<=4,
        '40-row teacher page preserves grades and ignores a student-only projection.');
    $mustFail=static function(array $input) use ($workspace): void {
        try { $workspace($input); }
        catch (RuntimeException $error) {
            check(get_class($error)===RuntimeException::class && $error->getMessage()==='코드랩 프로젝트 자료를 조회할 수 없습니다.' && $error->getPrevious()===null,'Only a sanitized source failure escapes.');
            return;
        }
        throw new RuntimeException('Expected unavailable source, not partial results.');
    };
    foreach (['SELECT COUNT(*)','SELECT id,uuid,title','SELECT w.id AS work_id'] as $bad) {
        $db->failSql=$bad; $mustFail($q);
    }
    $db->failSql=''; $gateway->workspacePageSize=1;
    foreach (['decision','throw','roster_unavailable'] as $fault) { $gateway->workspaceFault=$fault; $mustFail($q); }
    $gateway->workspaceFault='roster_denied';
    check($workspace($q)===[],'Explicit roster denial returns no records, including previous partial pages.');
    $gateway->workspaceFault='';

    // A frozen assignment packed with a class must open the new teacher's deployment through the original class link.
    $GLOBALS['caps'][2][] = $sharingCapability;
    as_user(1);
    $sourceRef = $share['from_workspace'](1,'code-lab:'.$pid2);
    $frozen = $share['export'](1,$sourceRef);
    $old = \OjCodeLab\Projects\Project_Repository::find($pid2);
    check($frozen['definition']['starter']===$old['starter'] && $frozen['definition']['rubric']===$old['rubric']
        && $frozen['definition']['solution']===$old['solution'],'Export uses the actual frozen assignment, including its own rubric and answer.');
    as_user(2);
    $restored=$share['import'](2,$frozen['definition'],$frozen['files']);
    $ref=$share['to_workspace'](2,$restored);
    $gateway->teachers['group|group:8']=[2];
    $gateway->learners['group|group:8']=[10];
    $ask=['scope'=>'resolve','ref'=>$ref,'group_ids'=>[8],'limit'=>1,'actor_id'=>2,'teacher'=>true];
    check(str_contains($workspace($ask)[0]['url'],'view=editor'),'New teacher can open the private template before deployment.');
    $learn=array_replace($ask,['actor_id'=>10,'teacher'=>false]);
    as_user(10);
    check($workspace($learn)===[],'No assignment or student records created by the import.');
    as_user(2);
    $deployment=data(Teacher::assign(req(['id'=>$restored['ref'],'contextType'=>'group','contextId'=>'group:8',
        'templateRevision'=>1,'settings'=>['solutionRelease'=>'manual']])));
    $newId=$deployment['id'];
    check($newId!==$pid2 && $newId!==$restored['ref'],'Imported deployment has its own identity.');
    as_user(10);
    $resolved=$workspace($learn);
    check(count($resolved)===1 && $resolved[0]['ref']===$ref && str_ends_with($resolved[0]['url'],'project?id='.$newId)
        && $resolved[0]['group_id']===8,'Stable class reference opens only its newly authorized group assignment.');
    $opened=data(Student::show(req(['id'=>$newId])));
    check($opened['project']['brief']===$old['brief'] && $opened['project']['rubric']===$old['rubric'] && $opened['project']['solution']===null
        && $opened['state']==='not_started' && !$opened['submissions'],'Native student endpoint opens the same assignment with fresh records and no early solution.');
    check($workspace(array_replace($learn,['group_ids'=>[7]]))===[],'An unrelated group deployment is excluded.');
    $gateway->learners['group|group:8']=[];
    check($workspace($learn)===[] && status(Student::show(req(['id'=>$newId])))===403,'Revoking group access closes the class link and the student endpoint.');

    // Privacy erase.
    check(false !== \OjCodeLab\Support\Privacy::delete_user(10), 'erase succeeds');
    check(0 === (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM wp_oj_code_lab_project_submissions WHERE user_id = 10') && 0 === (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM wp_oj_code_lab_project_work WHERE user_id = 10'), 'learner work and submissions erased');
    \OjCodeLab\Support\Privacy::delete_user(1);
    check(0 === (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM wp_oj_code_lab_projects WHERE owner_user_id = 1') && 0 < (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM wp_oj_code_lab_projects'), 'authored projects stay with the owner unlinked');

    echo json_encode(array('suite' => 'projects', 'assertions' => $passed, 'passed' => true), JSON_UNESCAPED_UNICODE), "\n";
}
