<?php
declare(strict_types=1);
$root = dirname(__DIR__); $platform = dirname($root) . '/oj-integration-rebuild/oj-platform';
require_once $platform . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);
require_once $root . '/src/Core/Autoloader.php'; \OjOsLab\Core\Autoloader::register();
define('OJ_OS_LAB_VERSION', '1.1.0-rc.1'); define('OJ_OS_LAB_FILE', $root . '/oj-os-lab.php'); define('ARRAY_A', 'ARRAY_A');
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjOsLab\Core\Plugin;
use OjOsLab\Addon\RestController;
use OjOsLab\Storage\Projects;
use OjOsLab\Storage\ProjectValidator;
use OjOsLab\Storage\ExpressionValidator;
function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
function sanitize_text_field(string $v): string { return strip_tags($v); }
function is_user_logged_in(): bool { return $GLOBALS['actor'] > 0; }
function get_current_user_id(): int { return $GLOBALS['actor']; }
function current_user_can(string $cap): bool { return ($GLOBALS['teacher'] ?? false) && $cap === Api\AddonCapabilityKeyV1::wordpress('oj_os_lab_teach') || ($GLOBALS['siteAdmin'] ?? false) && $cap === 'manage' . '_options' || $GLOBALS['allowed'] && $cap === Api\AddonCapabilityKeyV1::wordpress('oj_os_lab_learn'); }
function wp_verify_nonce(string $nonce, string $action): bool { return $nonce === 'test-nonce'; }
function get_option(string $name, mixed $fallback = null): mixed { return $name === 'oj_os_lab_schema' ? ($GLOBALS['schemaOption'] ?? '2') : $fallback; }
function get_user_by(string $field, string $value): object|false { return $field === 'email' && $value === 'erase@example.test' ? (object) ['ID' => 31] : false; }
function do_action(string $name, mixed ...$args): void {}
function rest_ensure_response(mixed $data): object { return new class($data) { public array $headers = []; public function __construct(public mixed $data) {} public function header(string $k, string $v): void { $this->headers[$k] = $v; } }; }
class WP_Error { public function __construct(public string $code, public string $message, public array $data = []) {} }
class WP_REST_Request {
    public function __construct(private array $params = [], private array $body = [], private string $nonce = 'test-nonce', private ?string $raw = null) {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function get_body(): string { return $this->raw ?? json_encode($this->body); }
    public function get_header(string $key): string { return $this->nonce; }
    public function get_json_params(): array { return $this->body; }
}
class TestDb {
    public string $prefix = 'test_'; public int $insert_id = 0; public bool $locked = false; public PDO $pdo;
    public function __construct() { $this->pdo = new PDO('sqlite::memory:'); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $this->pdo->exec('CREATE TABLE test_oj_os_lab_projects (id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,client_id TEXT,title TEXT,project_json TEXT,project_hash TEXT,participation_parent TEXT NULL,revision INTEGER,published INTEGER DEFAULT 0,updated_at TEXT,UNIQUE(user_id,client_id))'); }
    public function prepare(string $sql, mixed ...$args): string { $i = 0; return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $args) { $v = $args[$i++]; return $m[0] === '%d' ? (string) (int) $v : $this->pdo->quote((string) $v); }, $sql); }
    public function get_var(string $sql): mixed { if (str_contains($sql, 'GET_LOCK')) { return $this->locked ? '0' : '1'; } if (str_contains($sql, 'RELEASE_LOCK')) { return '1'; } return $this->pdo->query($sql)->fetchColumn(); }
    public function get_results(string $sql, string $format): array { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
    public function get_row(string $sql, string $format): ?array { $row = $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC); return $row === false ? null : $row; }
    public function query(string $sql): int|false { return $this->pdo->exec($sql); }
    public function insert(string $table, array $data, array $formats): int { $stmt = $this->pdo->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')'); $stmt->execute(array_values($data)); $this->insert_id = (int) $this->pdo->lastInsertId(); return $stmt->rowCount(); }
    public function delete(string $table, array $where, array $formats): int { return $this->query($this->prepare('DELETE FROM ' . $table . ' WHERE user_id=%d', $where['user_id'])); }
}

$GLOBALS['wpdb'] = new TestDb(); $GLOBALS['actor'] = 7; $GLOBALS['allowed'] = true; $GLOBALS['teacher'] = false;
Plugin::$runtime = new class implements Api\AddonRuntimeContextV1 {
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { return new Api\AddonRuntimeSnapshotV1('oj-os-lab', OJ_OS_LAB_VERSION, '>=2.17.1 <3.0.0', '2.17.1', '^1.16', '1.16.0', 'accepted', '', 'test-revision', [], 'test:os'); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException(); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
};
$checks = 0;
function check(bool $value, string $label): void { global $checks; if (!$value) { throw new RuntimeException($label); } $checks++; echo 'PASS: ' . $label . PHP_EOL; }
function rejects(callable $fn, string $label, ?int $code = null, string $exception = Throwable::class): void { try { $fn(); } catch (Throwable $e) { check(($code === null || $e->getCode() === $code) && $e instanceof $exception, $label); return; } throw new RuntimeException('Expected rejection: ' . $label); }
$project = ['schema' => 1, 'engine' => '1.0.0-rc.1', 'title' => '운영체제 테스트', 'definition' => ['id' => 'custom', 'title' => '실습', 'goal' => '틱 관찰', 'processes' => [['name' => 'P1', 'code' => [['op' => 'cpu', 'ticks' => 2]]]]], 'checkpoint' => ['config' => ['scheduler' => 'FCFS'], 'state' => ['version' => '1.0.0-rc.1', 'time' => 1, 'tasks' => [['id' => 1, 'pid' => 1, 'name' => 'P1', 'pc' => 0, 'remaining' => 1, 'code' => [['op' => 'cpu', 'ticks' => 2]], 'locals' => ['result' => 14]]]]]];
$project['hardware'] = json_decode(file_get_contents($root . '/tests/fixtures/hardware-state.json'), true, 64, JSON_THROW_ON_ERROR);
$project['presentation'] = ['labMode' => 'hardware', 'mode' => 'advanced', 'theme' => 'dark'];
$flowValues = [7, -3, 11];
$flowOperations = ['add', 'divide'];
$project['intro'] = ['example' => 'flow', 'cursor' => 9, 'values' => $flowValues, 'operations' => $flowOperations];
check(ProjectValidator::validate($project)['hardware']['engine'] === 'hardware-1', 'hardware checkpoint coexists with the independent OS execution format');
check(OJ_OS_LAB_VERSION !== $project['engine'] && ProjectValidator::validate($project) === $project, 'new UI release accepts an unchanged earlier engine checkpoint');
$store = new Projects($GLOBALS['wpdb']); $client = '11111111-1111-4111-8111-111111111111';
check(RestController::authorize(new WP_REST_Request()) === true, 'accepted runtime and declared capability authorize');
$runtime = Plugin::$runtime; Plugin::$runtime = null; check(RestController::authorize(new WP_REST_Request())->data['status'] === 503, 'unaccepted runtime rejected'); Plugin::$runtime = $runtime;
$GLOBALS['actor'] = 0; check(RestController::authorize(new WP_REST_Request())->data['status'] === 401, 'guest rejected'); $GLOBALS['actor'] = 7;
check(RestController::authorize(new WP_REST_Request([], [], 'wrong'))->data['status'] === 403, 'nonce rejected');
$GLOBALS['allowed'] = false; check(RestController::authorize(new WP_REST_Request())->data['status'] === 403, 'capability checked');
$GLOBALS['siteAdmin'] = true; check(RestController::authorize(new WP_REST_Request())->data['status'] === 403, 'site administrator capability alone is not an addon permission'); $GLOBALS['siteAdmin'] = false; $GLOBALS['allowed'] = true;
check(RestController::authorize(new WP_REST_Request([], [], 'test-nonce', str_repeat('x', 2162689)))->data['status'] === 413, 'oversized request rejected');
$saved = $store->save(7, 0, ['clientId' => $client, 'project' => $project]); check($saved['revision'] === 1 && $saved['id'] > 0, 'project create persists');
check($saved['project']->hardware->cursor === 8 && $saved['project']->hardware->state->regs->AC === $project['hardware']['state']['regs']['AC'], 'hardware registers and microtick survive storage');
check(is_object($saved['project']->hardware->options->data), 'empty hardware address maps remain JSON objects');
check($saved['project']->presentation->mode === 'advanced', 'learning view choice survives storage independently of execution state');
check($saved['project']->intro->example === 'flow' && $saved['project']->intro->cursor === 9 && $saved['project']->intro->values === $flowValues, 'custom flow values and stage survive storage alongside the independent engines');
check(Projects::response($store->read(7, $saved['id']))['project']->intro->values === $flowValues, 'stored custom flow values restore as an ordered JSON array');
check($saved['project']->intro->operations === $flowOperations && Projects::response($store->read(7, $saved['id']))['project']->intro->operations === $flowOperations, 'selected flow operations survive storage and restore in order');
$apiBody = ['revision' => 1, 'project' => json_decode(ProjectValidator::encode($project), false, 64, JSON_THROW_ON_ERROR)];
$apiSaved = RestController::dispatch('save', new WP_REST_Request(['id' => $saved['id']], ['revision' => 1, 'project' => $project], 'test-nonce', json_encode($apiBody, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
check($apiSaved->data['revision'] === 1 && $apiSaved->data['project']->intro->values === $flowValues && $apiSaved->data['project']->intro->operations === $flowOperations && $apiSaved->data['project']->intro->cursor === 9, 'REST save preserves custom flow values, operations and cursor without changing an identical revision');
check($saved['project']->engine === '1.0.0-rc.1' && $saved['project']->checkpoint->state->version === '1.0.0-rc.1' && $saved['project']->checkpoint->state->time === 1 && $saved['project']->checkpoint->state->tasks[0]->locals->result === 14, 'compatible checkpoint retains its engine version and execution values through storage');
check($store->save(7, 0, ['clientId' => $client, 'project' => $project])['id'] === $saved['id'], 'create retry is idempotent');
rejects(fn () => $store->read(8, $saved['id']), 'other user cannot read');
rejects(fn () => $store->save(8, $saved['id'], ['revision' => 1, 'project' => $project]), 'other user cannot update');
rejects(fn () => $store->delete(8, $saved['id'], 1), 'other user cannot delete');
$changed = $project; $changed['title'] = '수정'; $changed['presentation']['mode'] = 'intro';
rejects(fn () => $store->save(7, $saved['id'], ['revision' => 0, 'project' => $changed]), 'stale revision rejected', 409);
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00'");
$updated = $store->save(7, $saved['id'], ['revision' => 1, 'project' => $changed]); check($updated['revision'] === 2, 'compare-and-swap increments revision');
check($store->save(7, $saved['id'], ['revision' => 1, 'project' => $changed])['revision'] === 2, 'lost update response retry is idempotent');
rejects(fn () => $store->delete(7, $saved['id'], 1), 'stale delete rejected', 409);
$GLOBALS['wpdb']->locked = true; rejects(fn () => $store->save(7, 0, ['clientId' => $client, 'project' => $project]), 'concurrent save bounded', 429); $GLOBALS['wpdb']->locked = false;
rejects(fn () => ProjectValidator::validate([...$project, 'engine' => 'old']), 'engine compatibility enforced');
rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'disk', 'cursor' => 9]]), 'intro cursor past lesson end rejected');
rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'unknown', 'cursor' => 0]]), 'unknown intro lesson rejected');
rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 1.5]]), 'fractional intro cursor rejected');
rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 1, 'state' => []]]), 'untrusted intro execution state rejected');
check(ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 13]])['intro'] === ['example' => 'flow', 'cursor' => 13], 'legacy flow without custom values retains the model defaults');
check(ProjectValidator::validate([...$project, 'intro' => ['example' => 'disk', 'cursor' => 5]])['intro'] === ['example' => 'disk', 'cursor' => 5], 'legacy disk lesson without values remains compatible');
check(ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 0, 'values' => [-999, 0, 999]]])['intro']['values'] === [-999, 0, 999], 'flow accepts the inclusive integer bounds and zero');
foreach (['add', 'subtract', 'multiply', 'divide'] as $firstOperation) {
    foreach (['add', 'subtract', 'multiply', 'divide'] as $secondOperation) {
        $operations = [$firstOperation, $secondOperation];
        $intro = ['example' => 'flow', 'cursor' => 13, 'values' => [8, 2, 4], 'operations' => $operations];
        check(ProjectValidator::validate([...$project, 'intro' => $intro])['intro'] === $intro, 'flow accepts ordered ' . $firstOperation . '/' . $secondOperation . ' operations');
        foreach (['none', 'left', 'right'] as $grouping) { check(ProjectValidator::validate([...$project, 'intro' => [...$intro, 'grouping' => $grouping]])['intro']['grouping'] === $grouping, $grouping . ' grouping accepts ' . $firstOperation . '/' . $secondOperation); }
    }
}
check(ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 13, 'values' => [8, 0, 0]]])['intro']['cursor'] === 13, 'omitted operations retain legacy multiplication and permit zero operands');
check(ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 13, 'operations' => ['divide', 'divide']]])['intro']['operations'] === ['divide', 'divide'], 'omitted values use the nonzero legacy denominators');
foreach ([
    'null' => null, 'string' => 'add,multiply', 'object' => (object) ['first' => 'add', 'second' => 'multiply'],
    'empty' => [], 'short' => ['add'], 'long' => ['add', 'multiply', 'divide'],
    'named keys' => ['first' => 'add', 'second' => 'multiply'], 'nonzero keys' => [1 => 'add', 2 => 'multiply'], 'sparse keys' => [0 => 'add', 2 => 'multiply'],
    'number' => [1, 'multiply'], 'boolean' => [true, 'multiply'], 'null member' => [null, 'multiply'], 'nested array' => [['add'], 'multiply'],
    'unknown domain' => ['power', 'multiply'], 'wrong case' => ['ADD', 'multiply'], 'symbol' => ['+', 'multiply'], 'empty operation' => ['', 'multiply'],
] as $kind => $operations) {
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 0, 'operations' => $operations]]), 'flow rejects ' . $kind . ' operations', null, InvalidArgumentException::class);
}
foreach (['cpu', 'memory', 'disk'] as $exampleId) { rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => $exampleId, 'cursor' => 0, 'operations' => ['add', 'multiply']]]), 'custom operations rejected for ' . $exampleId . ' lesson', null, InvalidArgumentException::class); }
foreach ([null, '', 'LEFT', 'center', 0, true, []] as $index => $grouping) { rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 0, 'grouping' => $grouping]]), 'invalid grouping rejected #' . $index, null, InvalidArgumentException::class); }
foreach (['cpu', 'memory', 'disk'] as $exampleId) { rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => $exampleId, 'cursor' => 0, 'grouping' => 'left']]), 'grouping rejected for ' . $exampleId . ' lesson', null, InvalidArgumentException::class); }
foreach (['cpu', 'memory', 'disk'] as $exampleId) { rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => $exampleId, 'cursor' => 0, 'grouping' => 'none']]), 'no-parentheses grouping rejected for ' . $exampleId . ' lesson', null, InvalidArgumentException::class); }
foreach ([
    ['divide', 'add', [8, 0, 4], 6], ['divide', 'subtract', [8, 0, 4], 6],
    ['divide', 'multiply', [8, 0, 4], 6], ['divide', 'divide', [8, 0, 0], 6],
    ['add', 'divide', [8, 2, 0], 10], ['subtract', 'divide', [8, 2, 0], 10],
    ['multiply', 'divide', [8, 2, 0], 10], ['divide', 'divide', [8, 2, 0], 10],
    ['add', 'divide', [8, 0, 0], 10],
] as [$firstOperation, $secondOperation, $values, $end]) {
    $faultIntro = ['example' => 'flow', 'cursor' => 0, 'values' => $values, 'operations' => [$firstOperation, $secondOperation]];
    $label = $firstOperation . '/' . $secondOperation . ' with ' . implode(',', $values);
    check(ProjectValidator::validate([...$project, 'intro' => $faultIntro])['intro'] === $faultIntro, 'zero-divisor configuration can start: ' . $label);
    check(ProjectValidator::validate([...$project, 'intro' => [...$faultIntro, 'cursor' => $end]])['intro']['cursor'] === $end, 'earliest division fault boundary is retained: ' . $label);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$faultIntro, 'cursor' => $end + 1]]), 'cursor beyond division fault rejected: ' . $label, null, InvalidArgumentException::class);
}
foreach ([
    ['add', 'divide', [8, 2, 0], 6], ['subtract', 'divide', [8, 2, 0], 6],
    ['multiply', 'divide', [8, 2, 0], 6], ['divide', 'divide', [8, 0, 0], 6],
    ['divide', 'add', [8, 2, -2], 10], ['divide', 'subtract', [8, 2, 2], 10],
    ['divide', 'multiply', [8, 0, 2], 10], ['divide', 'multiply', [8, 2, 0], 10],
    ['divide', 'divide', [8, 0, 2], 10],
] as [$firstOperation, $secondOperation, $values, $end]) {
    $faultIntro = ['example' => 'flow', 'cursor' => 0, 'values' => $values, 'operations' => [$firstOperation, $secondOperation], 'grouping' => 'right'];
    $label = $firstOperation . '/' . $secondOperation . ' with ' . implode(',', $values);
    check(ProjectValidator::validate([...$project, 'intro' => $faultIntro])['intro'] === $faultIntro, 'right-grouped zero-divisor configuration can start: ' . $label);
    check(ProjectValidator::validate([...$project, 'intro' => [...$faultIntro, 'cursor' => $end]])['intro']['cursor'] === $end, 'right-grouped earliest fault boundary retained: ' . $label);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$faultIntro, 'cursor' => $end + 1]]), 'right-grouped cursor beyond fault rejected: ' . $label, null, InvalidArgumentException::class);
}
foreach ([
    ['add', 'divide', [8, 2, 0], 6], ['subtract', 'divide', [8, 2, 0], 6],
    ['divide', 'add', [8, 0, 2], 6], ['divide', 'multiply', [8, 0, 2], 6],
    ['divide', 'divide', [8, 2, 0], 10], ['multiply', 'divide', [8, 2, 0], 10],
    ['multiply', 'divide', [8, 0, 0], 10],
] as [$firstOperation, $secondOperation, $values, $end]) {
    $noBrackets = ['example' => 'flow', 'cursor' => 0, 'values' => $values, 'operations' => [$firstOperation, $secondOperation], 'grouping' => 'none'];
    $label = $firstOperation . '/' . $secondOperation . ' with ' . implode(',', $values);
    check(ProjectValidator::validate([...$project, 'intro' => $noBrackets])['intro'] === $noBrackets, 'no-parentheses fault settings can start: ' . $label);
    check(ProjectValidator::validate([...$project, 'intro' => [...$noBrackets, 'cursor' => $end]])['intro']['cursor'] === $end, 'precedence and left associativity determine the fault boundary: ' . $label);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$noBrackets, 'cursor' => $end + 1]]), 'no-parentheses cursor beyond fault rejected: ' . $label, null, InvalidArgumentException::class);
}
$comparisonSettings = ['values' => [2, 4, 6], 'operations' => ['add', 'multiply'], 'cursor' => 9];
$comparisonProject = [...$project, 'presentation' => [...$project['presentation'], 'mode' => 'intro'], 'intro' => ['example' => 'flow', 'cursor' => 9, 'values' => [2, 4, 6], 'operations' => ['add', 'multiply'], 'grouping' => 'right'], 'introComparison' => $comparisonSettings];
check(ProjectValidator::validate($comparisonProject) === $comparisonProject, '36 versus 26 comparison retains matching values, operations and selected right grouping');
$defaultComparison = [...$project, 'intro' => ['example' => 'flow', 'cursor' => 3], 'introComparison' => ['values' => [5, 3, 10], 'operations' => ['multiply', 'multiply'], 'cursor' => 3]];
check(ProjectValidator::validate($defaultComparison) === $defaultComparison, 'comparison canonical settings agree with legacy default values, operations and left grouping');
foreach ([['left', 'right'], ['none', 'left'], ['none', 'right']] as $groupings) {
    foreach ($groupings as $selectedGrouping) {
        $pairProject = [...$comparisonProject, 'intro' => [...$comparisonProject['intro'], 'grouping' => $selectedGrouping], 'introComparison' => [...$comparisonSettings, 'groupings' => $groupings]];
        check(ProjectValidator::validate($pairProject) === $pairProject, 'comparison preserves ordered ' . implode('/', $groupings) . ' pair and selected ' . $selectedGrouping);
    }
}
$noneComparison = [...$comparisonProject, 'intro' => [...$comparisonProject['intro'], 'grouping' => 'none'], 'introComparison' => [...$comparisonSettings, 'groupings' => ['none', 'left']]];
foreach ([
    'null' => null, 'string' => 'none,left', 'empty' => [], 'short' => ['none'], 'long' => ['none', 'left', 'right'],
    'object' => (object) ['none', 'left'], 'sparse' => [0 => 'none', 2 => 'left'], 'named keys' => ['first' => 'none', 'second' => 'left'],
    'reversed legacy' => ['right', 'left'], 'reversed none/left' => ['left', 'none'], 'reversed none/right' => ['right', 'none'],
    'same left' => ['left', 'left'], 'same right' => ['right', 'right'], 'same none' => ['none', 'none'],
    'unknown member' => ['none', 'other'], 'nonstring member' => [0, 'left'],
] as $kind => $groupings) { rejects(fn () => ProjectValidator::validate([...$noneComparison, 'introComparison' => [...$noneComparison['introComparison'], 'groupings' => $groupings]]), 'comparison rejects ' . $kind . ' grouping pair', null, InvalidArgumentException::class); }
rejects(fn () => ProjectValidator::validate([...$comparisonProject, 'intro' => [...$comparisonProject['intro'], 'grouping' => 'none']]), 'legacy comparison pair cannot select a nonexistent none panel', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$noneComparison, 'intro' => [...$noneComparison['intro'], 'grouping' => 'right']]), 'none/left comparison cannot select right', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$noneComparison, 'intro' => [...$noneComparison['intro'], 'grouping' => 'left'], 'introComparison' => [...$noneComparison['introComparison'], 'groupings' => ['none', 'right']]]), 'none/right comparison cannot select left', null, InvalidArgumentException::class);
foreach ([
    'null' => null, 'string' => 'comparison', 'empty' => [],
    'unknown flag' => [...$comparisonSettings, 'active' => true], 'extra grouping' => [...$comparisonSettings, 'grouping' => 'right'],
    'missing values' => ['operations' => ['add', 'multiply'], 'cursor' => 9], 'missing operations' => ['values' => [2, 4, 6], 'cursor' => 9],
    'missing cursor' => ['values' => [2, 4, 6], 'operations' => ['add', 'multiply']],
    'different values' => [...$comparisonSettings, 'values' => [2, 4, 7]], 'different operations' => [...$comparisonSettings, 'operations' => ['multiply', 'add']],
    'value object' => [...$comparisonSettings, 'values' => (object) [2, 4, 6]], 'sparse values' => [...$comparisonSettings, 'values' => [0 => 2, 1 => 4, 3 => 6]],
    'string value' => [...$comparisonSettings, 'values' => ['2', 4, 6]], 'value outside bound' => [...$comparisonSettings, 'values' => [1000, 4, 6]],
    'operation object' => [...$comparisonSettings, 'operations' => (object) ['add', 'multiply']], 'sparse operations' => [...$comparisonSettings, 'operations' => [0 => 'add', 2 => 'multiply']],
    'unknown operation' => [...$comparisonSettings, 'operations' => ['eval', 'multiply']], 'negative cursor' => [...$comparisonSettings, 'cursor' => -1],
    'fractional cursor' => [...$comparisonSettings, 'cursor' => 9.5], 'string cursor' => [...$comparisonSettings, 'cursor' => '9'],
    'boolean cursor' => [...$comparisonSettings, 'cursor' => true], 'past end' => [...$comparisonSettings, 'cursor' => 14],
    'inconsistent cursor' => [...$comparisonSettings, 'cursor' => 8],
] as $kind => $comparison) {
    rejects(fn () => ProjectValidator::validate([...$comparisonProject, 'introComparison' => $comparison]), 'comparison rejects ' . $kind, null, InvalidArgumentException::class);
}
foreach (['cpu', 'memory', 'disk'] as $exampleId) { rejects(fn () => ProjectValidator::validate([...$comparisonProject, 'intro' => ['example' => $exampleId, 'cursor' => 0]]), 'comparison requires flow rather than ' . $exampleId, null, InvalidArgumentException::class); }
$missingIntro = $comparisonProject; unset($missingIntro['intro']);
rejects(fn () => ProjectValidator::validate($missingIntro), 'comparison requires a primary flow lesson', null, InvalidArgumentException::class);
$expressionCases = [
    ['7', 1, 0, 3, null, [7, 1]], ['.5', 1, 0, 3, null, [1, 2]], ['-.5', 1, 1, 7, null, [-1, 2]],
    ['2+4*6', 3, 2, 13, null, [26, 1]], ['(2+4)*6', 3, 2, 13, null, [36, 1]],
    ['8/4*2', 3, 2, 13, null, [4, 1]], ['8/(4*2)', 3, 2, 13, null, [1, 1]],
    ['−(.5 + +2.25) × 4', 3, 4, 21, null, [-11, 1]], ['1/3+1', 3, 2, 13, null, [4, 3]],
    ['(1+2)*(3+4)/(5-2)', 6, 5, 28, null, [7, 1]], ['0.1+0.2', 2, 1, 8, null, [3, 10]],
    ['999999.000000', 1, 0, 3, null, [999999, 1]], ['999998.999999', 1, 0, 3, null, [999998999999, 1000000]],
    ['000000000000001.500000', 1, 0, 3, null, [3, 2]],
    ['1/0', 2, 1, 5, 'division-by-zero', null], ['(2+3)/(4-4)', 4, 3, 15, 'division-by-zero', null],
    ['1/(2/0)', 3, 2, 6, 'division-by-zero', null],
    ['999999*999999*9007', 3, 2, 13, null, [9006981986009007, 1]],
    ['999999*999999*9008', 3, 2, 10, 'range', null], ['999999*999999*999999', 3, 2, 10, 'range', null],
    ['0*(999999*999999*999999)', 4, 3, 11, 'range', null],
    ['1/999999+1/999998+1/999997', 6, 5, 25, 'range', null],
    ['(999999*999999/999998)-(999999*999999/999998)', 6, 5, 25, 'range', null],
];
foreach ($expressionCases as [$source, $leaves, $operations, $end, $fault, $result]) {
    $analysis = ExpressionValidator::analyze($source);
    check($analysis === ['literalCount' => $leaves, 'operationCount' => $operations, 'end' => $end, 'fault' => $fault, 'result' => ($result === null ? null : ['n' => $result[0], 'd' => $result[1]])], 'source plan and exact arithmetic match: ' . $source);
    $expressionIntro = ['example' => 'flow', 'expression' => $source, 'cursor' => $end];
    check(ProjectValidator::validate([...$project, 'intro' => $expressionIntro])['intro'] === $expressionIntro, 'dynamic cursor can reach the true expression end: ' . $source);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$expressionIntro, 'cursor' => $end + 1]]), 'dynamic cursor cannot pass the expression end: ' . $source, null, InvalidArgumentException::class);
}
$longExpression = implode('+', array_fill(0, 33, '1'));
check(ExpressionValidator::analyze($longExpression)['end'] === 163, '32 binary operations use 33 inputs and a dynamic 163-stage plan');
check(ExpressionValidator::analyze(str_repeat(' ', 191) . implode('×', array_fill(0, 33, '1')))['end'] === 163, '256 normalized characters allow Unicode multiplication without a byte-length penalty');
check(ExpressionValidator::analyze(str_repeat('(', 16) . '1' . str_repeat(')', 16))['end'] === 3, '16 parenthesis levels are accepted');
check(ExpressionValidator::analyze(str_repeat('-', 16) . '1')['end'] === 67, '16 unary levels count as real computation stages');
check(ExpressionValidator::analyze(str_repeat('(-', 8) . '1' . str_repeat(')', 8))['end'] === 35, 'combined parentheses and unary depth share the 16-level limit');
check(ExpressionValidator::analyze(" 1\t+\n2\r\f\v")['result'] === ['n' => 3, 'd' => 1], 'ASCII whitespace is accepted between expression tokens');
foreach ([null, true, 1, [], (object) ['source' => '1']] as $index => $source) { rejects(fn () => ExpressionValidator::analyze($source), 'expression source must be a string #' . $index, null, InvalidArgumentException::class); }
foreach (['', '   ', '5.', '.', '1.1234567', '1000000', '999999.1', '1e3', '0x10', 'NaN', 'Infinity', '2(3)', '(2)3', '1 2', '1..2', '1**2', '1//2', '()', '(1+2', '1+2)', 'a+1', '1,2', '1_000', '√4', '1=2', '1' . chr(194) . chr(160) . '+2', str_repeat(' ', 256) . '1', implode('+', array_fill(0, 34, '1')), str_repeat('(', 17) . '1' . str_repeat(')', 17), str_repeat('-', 17) . '1'] as $index => $source) {
    rejects(fn () => ExpressionValidator::analyze($source), 'invalid or over-limit expression rejected #' . $index, null, InvalidArgumentException::class);
}
foreach (['values' => null, 'operations' => null, 'grouping' => null, 'ast' => [], 'plan' => []] as $key => $extra) { rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'expression' => '1+2', 'cursor' => 0, $key => $extra]]), 'expression DTO excludes untrusted or legacy field ' . $key, null, InvalidArgumentException::class); }
foreach (['cpu', 'memory', 'disk'] as $exampleId) { rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => $exampleId, 'expression' => '1+2', 'cursor' => 0]]), 'expression DTO is unavailable for ' . $exampleId, null, InvalidArgumentException::class); }
$freeSettings = ['expressions' => ['7', '(2 + 4) × 6'], 'cursor' => 13, 'selected' => 'left'];
$freeProject = [...$project, 'presentation' => [...$project['presentation'], 'mode' => 'intro'], 'intro' => ['example' => 'flow', 'expression' => '7', 'cursor' => 3], 'introComparison' => $freeSettings];
check(ProjectValidator::validate($freeProject) === $freeProject, 'independent expressions share the longer end while a selected literal is clamped at stage three');
check(ProjectValidator::validate([...$freeProject, 'intro' => ['example' => 'flow', 'expression' => '(2 + 4) × 6', 'cursor' => 13], 'introComparison' => [...$freeSettings, 'selected' => 'right']])['introComparison']['selected'] === 'right', 'a selected right expression uses its own independent source and end');
check(ProjectValidator::validate([...$freeProject, 'intro' => ['example' => 'flow', 'expression' => '1', 'cursor' => 3], 'introComparison' => ['expressions' => ['1', '1'], 'cursor' => 3, 'selected' => 'right']])['introComparison']['selected'] === 'right', 'two identical free expressions remain a valid comparison');
foreach ([
    'null expressions' => [...$freeSettings, 'expressions' => null], 'object expressions' => [...$freeSettings, 'expressions' => (object) ['7', '1+2']],
    'short tuple' => [...$freeSettings, 'expressions' => ['7']], 'long tuple' => [...$freeSettings, 'expressions' => ['7', '1+2', '3']],
    'sparse tuple' => [...$freeSettings, 'expressions' => [0 => '7', 2 => '1+2']], 'nonstring source' => [...$freeSettings, 'expressions' => ['7', 1]],
    'invalid source' => [...$freeSettings, 'expressions' => ['7', '2(3)']], 'missing selected' => ['expressions' => ['7', '1+2'], 'cursor' => 3],
    'null selected' => [...$freeSettings, 'selected' => null], 'unknown selected' => [...$freeSettings, 'selected' => 'none'],
    'past both ends' => [...$freeSettings, 'cursor' => 14], 'negative cursor' => [...$freeSettings, 'cursor' => -1],
    'fractional cursor' => [...$freeSettings, 'cursor' => 1.5], 'legacy values' => [...$freeSettings, 'values' => [1, 2, 3]],
    'legacy operations' => [...$freeSettings, 'operations' => ['add', 'multiply']], 'legacy groupings' => [...$freeSettings, 'groupings' => ['none', 'left']],
    'untrusted AST' => [...$freeSettings, 'ast' => []],
] as $kind => $comparison) { rejects(fn () => ProjectValidator::validate([...$freeProject, 'introComparison' => $comparison]), 'free comparison rejects ' . $kind, null, InvalidArgumentException::class); }
rejects(fn () => ProjectValidator::validate([...$freeProject, 'intro' => ['example' => 'flow', 'expression' => '7 ', 'cursor' => 3]]), 'selected free source must match exactly including whitespace', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$freeProject, 'intro' => ['example' => 'flow', 'expression' => '7', 'cursor' => 2]]), 'selected free cursor cannot lag behind its clamped end', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$freeProject, 'intro' => ['example' => 'flow', 'cursor' => 3]]), 'free comparison cannot use a legacy primary intro', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$freeProject, 'introComparison' => $comparisonSettings]), 'free primary intro cannot use a legacy comparison', null, InvalidArgumentException::class);
$variableCases = [
    ['(a+b)*(a+c)', ['a' => 2, 'b' => 4, 'c' => 6], 3, 3, 17, null, [48, 1]],
    ['a+a', ['a' => 3], 1, 1, 7, null, [6, 1]], ['a+a+a', ['a' => 2], 1, 2, 11, null, [6, 1]],
    ['a+2+a', ['a' => 2], 2, 2, 12, null, [6, 1]], ['a+A', ['a' => 2, 'A' => 3], 2, 1, 8, null, [5, 1]],
    ['a', ['a' => -0.5], 1, 0, 3, null, [-1, 2]], ['a*a', ['a' => -0.5], 1, 1, 7, null, [1, 4]],
    ['a+b', ['a' => 0.1, 'b' => 0.2], 2, 1, 8, null, [3, 10]],
    ['a+b', ['a' => 1.000001, 'b' => 0.000001], 2, 1, 8, null, [500001, 500000]],
    ['a/a', ['a' => 0], 1, 1, 4, 'division-by-zero', null],
    ['a/(b-b)', ['a' => 2, 'b' => 4], 2, 2, 9, 'division-by-zero', null],
    ['a*a*a', ['a' => 999999], 1, 2, 8, 'range', null],
    ['a*a*b', ['a' => 999999, 'b' => 9007], 2, 2, 12, null, [9006981986009007, 1]],
    ['a+a', ['unused' => -4.5, 'a' => 2], 1, 1, 7, null, [4, 1]],
    ['_a12345678901234', ['_a12345678901234' => 2], 1, 0, 3, null, [2, 1]],
    ['Constructor', ['Constructor' => 7], 1, 0, 3, null, [7, 1]],
];
foreach ($variableCases as [$source, $variables, $inputs, $operations, $end, $fault, $result]) {
    check(ExpressionValidator::analyze($source, $variables) === ['literalCount' => $inputs, 'operationCount' => $operations, 'end' => $end, 'fault' => $fault, 'result' => $result === null ? null : ['n' => $result[0], 'd' => $result[1]]], 'unique variable input and exact arithmetic match: ' . $source);
    $variableIntro = ['example' => 'flow', 'expression' => $source, 'variables' => $variables, 'cursor' => $end];
    check(ProjectValidator::validate([...$project, 'intro' => $variableIntro])['intro'] === $variableIntro, 'variable expression reaches its own dynamic end: ' . $source);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$variableIntro, 'cursor' => $end + 1]]), 'variable expression cannot pass its dynamic end: ' . $source, null, InvalidArgumentException::class);
}
check(ExpressionValidator::bindings(['a' => 2.0, 'zero' => -0.0, 'small' => 0.000001]) === ['a' => 2, 'zero' => 0, 'small' => 0.000001], 'binding normalization treats integer floats and negative zero canonically');
$oldPrecision = ini_get('serialize_precision'); ini_set('serialize_precision', '14');
check(ExpressionValidator::bindings(['a' => 1.000001])['a'] === 1.000001 && ini_get('serialize_precision') === '14', 'canonical six-decimal binding validation preserves the site precision setting');
rejects(fn () => ExpressionValidator::bindings(['a' => 0.30000000000000004]), 'canonical binding precision does not hide a long decimal under a site setting', null, InvalidArgumentException::class);
ini_set('serialize_precision', $oldPrecision);
foreach (['' => 1, '1a' => 1, 'a-b' => 1, 'a b' => 1, '한글' => 1, 'abcdefghijklmnopq' => 1, '__proto__' => 1, 'prototype' => 1, 'constructor' => 1] as $name => $number) { rejects(fn () => ExpressionValidator::bindings([$name => $number]), 'invalid or reserved binding name rejected: ' . $name, null, InvalidArgumentException::class); }
foreach (['2', '1e-6', true, null, (object) [], NAN, INF, -INF, 1000000, -1000000, 0.0000001, 0.1234567, 0.30000000000000004] as $index => $number) { rejects(fn () => ExpressionValidator::bindings(['unused' => $number]), 'invalid unused binding value rejected #' . $index, null, InvalidArgumentException::class); }
foreach ([null, false, 'a=2', 2, new ArrayObject(['a' => 2]), [2, 3]] as $index => $variables) { rejects(fn () => ExpressionValidator::bindings($variables), 'invalid binding map rejected #' . $index, null, InvalidArgumentException::class); }
$sixteenVariables = array_combine(array_map(fn ($index) => 'a' . $index, range(0, 15)), range(0, 15));
check(count(ExpressionValidator::bindings($sixteenVariables)) === 16 && ExpressionValidator::analyze('a0+a0', $sixteenVariables)['literalCount'] === 1, 'sixteen bindings are retained while unused variables add no input stages');
rejects(fn () => ExpressionValidator::bindings([...$sixteenVariables, 'extra' => 1]), 'more than sixteen bindings rejected', null, InvalidArgumentException::class);
foreach ([['a', []], ['A', ['a' => 2]], ['a+b', ['a' => 2]], ['constructor', []], ['abcdefghijklmnopq', []], ['a(2)', ['a' => 2]]] as [$source, $variables]) { rejects(fn () => ExpressionValidator::analyze($source, $variables), 'undefined/reserved/implicit variable expression rejected: ' . $source, null, InvalidArgumentException::class); }
rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 0, 'variables' => ['a' => 2]]]), 'legacy intro cannot carry a variables map', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$comparisonProject, 'introComparison' => [...$comparisonSettings, 'variables' => ['a' => 2]]]), 'legacy comparison cannot carry a variables map', null, InvalidArgumentException::class);
$variableBindings = ['a' => 2, 'b' => 4, 'c' => 6, 'unused' => -0.5];
$variableSettings = ['expressions' => ['(a+b)*(a+c)', 'a+a'], 'variables' => $variableBindings, 'cursor' => 17, 'selected' => 'right'];
$variableProject = [...$freeProject, 'intro' => ['example' => 'flow', 'expression' => 'a+a', 'variables' => ['unused' => -0.5, 'c' => 6.0, 'b' => 4.0, 'a' => 2.0], 'cursor' => 7], 'introComparison' => $variableSettings];
check(ProjectValidator::validate($variableProject) === $variableProject, 'comparison binding equality ignores key order and numeric integer representation');
$assignmentCases = [
    ['a=a+1', ['a' => 2], 2, 1, 8, null, [3, 1]],
    ['a=7', ['a' => 2], 2, 0, 7, null, [7, 1]], ['a=b', ['a' => 2, 'b' => 4], 2, 0, 7, null, [4, 1]],
    ['a=a', ['a' => 2], 1, 0, 6, null, [2, 1]], ['a=(a)', ['a' => 2], 1, 0, 6, null, [2, 1]],
    ['a=(7)', ['a' => 2], 2, 0, 7, null, [7, 1]], ['a=.5', ['a' => 2], 2, 0, 7, null, [1, 2]],
    ['a=-a', ['a' => 2], 1, 1, 7, null, [-2, 1]], ['a=+a', ['a' => 2], 1, 1, 7, null, [2, 1]],
    ['a=b+1', ['a' => 99, 'b' => 4], 3, 1, 9, null, [5, 1]],
    ['a=(b+2)*(a+3)', ['a' => 2, 'b' => 4], 4, 3, 18, null, [30, 1]],
    ['A=a+1', ['a' => 2, 'A' => 7], 3, 1, 9, null, [3, 1]],
    ['a=1/3', ['a' => 2], 3, 1, 9, null, [1, 3]],
    ['a=a+1', ['a' => 999999], 2, 1, 8, null, [1000000, 1]],
    ['a=a/0', ['a' => 2], 2, 1, 5, 'division-by-zero', null],
    ['a=1/(b-b)', ['a' => 2, 'b' => 4], 3, 2, 10, 'division-by-zero', null],
    ['a=a*a*a', ['a' => 999999], 1, 2, 8, 'range', null],
    ['a=999999*999999*999999', ['a' => 2], 4, 2, 11, 'range', null],
];
foreach ($assignmentCases as [$source, $variables, $inputs, $operations, $end, $fault, $result]) {
    $initialBindings = $variables;
    check(ExpressionValidator::analyze($source, $variables) === ['literalCount' => $inputs, 'operationCount' => $operations, 'end' => $end, 'fault' => $fault, 'result' => $result === null ? null : ['n' => $result[0], 'd' => $result[1]]], 'assignment source obeys target input, RHS arithmetic and real end: ' . $source);
    check($variables === $initialBindings, 'assignment analysis leaves the saved initial bindings unchanged: ' . $source);
    $assignmentIntro = ['example' => 'flow', 'expression' => $source, 'variables' => $variables, 'cursor' => $end];
    check(ProjectValidator::validate([...$project, 'intro' => $assignmentIntro])['intro'] === $assignmentIntro, 'assignment DTO reaches its actual end: ' . $source);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$assignmentIntro, 'cursor' => $end + 1]]), 'assignment DTO cannot pass its actual end: ' . $source, null, InvalidArgumentException::class);
}
check(ExpressionValidator::analyze('a=' . $longExpression, ['a' => 2])['end'] === 164, 'an otherwise-unused assignment target adds the first input and permits the true maximum 164 stages');
check(ExpressionValidator::analyze(" a \t= 1\n+2 ", ['a' => 2])['end'] === 9, 'assignment whitespace does not change source semantics');
foreach (['a=', 'a==1', 'a=1=2', 'a=b=1', '(a)=1', 'a[0]=1', 'a+=1', 'a-=1', 'a*=1', 'a/=1', '1=a', 'a+1=2', 'a,b=1', 'a=(b=1)', '(a=1)+2', 'a=1,2', 'a=>1', 'a===1', '=1'] as $source) { rejects(fn () => ExpressionValidator::analyze($source, ['a' => 2, 'b' => 4]), 'non-single or malformed assignment rejected: ' . $source, null, InvalidArgumentException::class); }
foreach ([['a=7', []], ['a=b+1', ['b' => 4]], ['A=a+1', ['a' => 2]], ['a=b', ['a' => 2]], ['constructor=1', []]] as [$source, $variables]) { rejects(fn () => ExpressionValidator::analyze($source, $variables), 'assignment requires a valid defined target and RHS variables: ' . $source, null, InvalidArgumentException::class); }
$sequentialCases = [
    ['a=a+1; b=a*2', ['a' => 2, 'b' => 0], 4, 2, 14, null, [6, 1]],
    ['a=a+1; a=a*2', ['a' => 2], 3, 2, 13, null, [6, 1]],
    ['a=a+1; b=a', ['a' => 2, 'b' => 0], 3, 1, 12, null, [3, 1]],
    ['a=b; b=a', ['a' => 2, 'b' => 4], 2, 0, 10, null, [4, 1]],
    ['a=7; b=a*2', ['a' => 2, 'b' => 0], 4, 1, 13, null, [14, 1]],
    ['a=1/3; b=a+a', ['a' => 2, 'b' => 0], 4, 2, 14, null, [2, 3]],
    ['a=a+1; b=a/0', ['a' => 2, 'b' => 0], 4, 2, 11, 'division-by-zero', null],
    ['a=a/0; b=a+1', ['a' => 2, 'b' => 0], 4, 2, 7, 'division-by-zero', null],
    ['a=7; b=a/0', ['a' => 2, 'b' => 0], 4, 1, 10, 'division-by-zero', null],
    ['a=b+1; b=a+b', ['a' => 2, 'b' => 4], 3, 2, 13, null, [9, 1]],
    ['a=a*a; a=a*a', ['a' => 999999], 1, 2, 8, 'range', null],
    ['a=-a; b=-a', ['a' => 2, 'b' => 0], 2, 2, 12, null, [2, 1]],
    ['a=1; b=2', ['a' => 2, 'b' => 0], 4, 0, 12, null, [2, 1]],
    ["a=a+1\nb=a*2", ['a' => 2, 'b' => 0], 4, 2, 14, null, [6, 1]],
    ["a=a+1\r\n\r\n b=a*2;", ['a' => 2, 'b' => 0], 4, 2, 14, null, [6, 1]],
    ["a=a+\n1; b=(a\n*2)", ['a' => 2, 'b' => 0], 4, 2, 14, null, [6, 1]],
    ['a=1;', ['a' => 2], 2, 0, 7, null, [1, 1]],
];
foreach ($sequentialCases as [$source, $variables, $inputs, $operations, $end, $fault, $result]) {
    $initial = $variables;
    check(ExpressionValidator::analyze($source, $variables) === ['literalCount' => $inputs, 'operationCount' => $operations, 'end' => $end, 'fault' => $fault, 'result' => $result === null ? null : ['n' => $result[0], 'd' => $result[1]]], 'sequential statements read prior exact writes and stop at their actual end: ' . $source);
    check($variables === $initial, 'sequential evaluation preserves saved initial bindings: ' . $source);
    $sequenceIntro = ['example' => 'flow', 'expression' => $source, 'variables' => $variables, 'cursor' => $end];
    check(ProjectValidator::validate([...$project, 'intro' => $sequenceIntro])['intro'] === $sequenceIntro, 'sequential source restores at its true cursor: ' . $source);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$sequenceIntro, 'cursor' => $end + 1]]), 'sequential cursor cannot continue after completion or fault: ' . $source, null, InvalidArgumentException::class);
}
$sequenceNames = range('a', 'p'); $sequenceBindings = array_fill_keys($sequenceNames, 0);
$maximumSequence = 'a=' . $longExpression . ';' . implode(';', array_map(fn ($name) => $name . '=1', array_slice($sequenceNames, 1)));
check(ExpressionValidator::analyze($maximumSequence, $sequenceBindings)['end'] === 239, '16 global targets, 32 arithmetic operations and 15 copies reach the real 239-stage maximum');
check(ExpressionValidator::analyze(implode(';', array_fill(0, 16, 'a=a')), ['a' => 2])['end'] === 51, '16 self-copies share one global input and output only once');
foreach ([';a=1', 'a=1;;b=2', 'a=1; ;b=2', 'a=1;;', 'a=(1;2)', 'a=1;2+3', '1+2;b=3', 'a=1; b', 'a=1; b=(a=2)', 'a=a+1 b=a*2', implode(';', array_fill(0, 17, 'a=a')), 'a=' . implode('+', array_fill(0, 18, '1')) . ';b=' . implode('+', array_fill(0, 17, '1'))] as $source) {
    rejects(fn () => ExpressionValidator::analyze($source, ['a' => 2, 'b' => 0]), 'empty, mixed, nested or over-limit statement program is rejected: ' . $source, null, InvalidArgumentException::class);
}
foreach ([['a=1;b=a', ['a' => 2]], ['a=b;b=1', ['a' => 2]], ["a=1\nB=a", ['a' => 2, 'b' => 0]]] as [$source, $variables]) {
    rejects(fn () => ExpressionValidator::analyze($source, $variables), 'every sequential target and reference requires an initial binding: ' . $source, null, InvalidArgumentException::class);
}
rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'expression' => 'a=a+1', 'variables' => ['a' => 2], 'cursor' => 0, 'assignment' => ['target' => 'a']]]), 'assignment metadata is reconstructed and cannot be supplied in the saved DTO', null, InvalidArgumentException::class);

$listCases = [
    ['values[0]', ['values' => [2,4,6]], 5, 0, 9, null, 2],
    ['a=values[i+1]', ['a' => 0, 'i' => 0, 'values' => [2,4,6]], 7, 1, 18, null, 4],
    ['values[i]=values[i]+1', ['i' => 0, 'values' => [2,4,6]], 6, 1, 16, null, 3],
    ['values[0]=7', ['values' => [2,4,6]], 6, 0, 13, null, 7],
    ['a=a+1; if(a>2){b=a*2;}else{b=0;}', ['a' => 2, 'b' => 0], 6, 2, 20, null, 6],
    ['a=a+1; if(a>2){b=a*2;}else{b=0;}', ['a' => 0, 'b' => 0], 6, 2, 19, null, 0],
    ['if(a>0){}else{b=7;}', ['a' => 2, 'b' => 0], 4, 0, 8, null, null],
    ['if(a>0){}else{b=7;}', ['a' => 0, 'b' => 0], 4, 0, 13, null, 7],
    ['if(a>0){b=1/0;}else{b=7;}', ['a' => 0, 'b' => 0], 6, 1, 15, null, 7],
    ['if(1/0>0){a=7;}', ['a' => 0], 5, 1, 9, 'division-by-zero', null],
    ['if(a>0){b=values[9];}else{b=7;}', ['a' => 0, 'b' => 0, 'values' => [2,4,6]], 9, 0, 18, null, 7],
    ['if(a>0){b=values[9];}else{b=7;}', ['a' => 1, 'b' => 0, 'values' => [2,4,6]], 9, 0, 15, 'index-range', null],
    ['values[.5]', ['values' => [2,4,6]], 5, 0, 7, 'index-not-integer', null],
    ['values[-1]', ['values' => [2,4,6]], 5, 1, 11, 'index-range', null],
    ['values[1/0]', ['values' => [2,4,6]], 6, 1, 9, 'division-by-zero', null],
    ['values[1]', ['values' => []], 2, 0, 4, 'index-range', null],
    ['values.append(7)', ['values' => [2,4,6]], 5, 0, 12, null, [2,4,6,7]],
    ['values.insert(1,7)', ['values' => [2,4,6]], 6, 0, 17, null, [2,7,4,6]],
    ['values.pop()', ['values' => [2,4,6]], 4, 0, 12, null, [2,4]],
    ['values.pop(0)', ['values' => [2,4,6]], 5, 0, 17, null, [4,6]],
    ['values.pop(1)', ['values' => [2,4,6]], 5, 0, 15, null, [2,6]],
    ['values.insert(values.length,7)', ['values' => [2,4,6]], 5, 0, 12, null, [2,4,6,7]],
    ['values.append(values[0])', ['values' => [2,4,6]], 5, 0, 14, null, [2,4,6,2]],
    ['values.insert(0,values[2])', ['values' => [2,4,6]], 6, 0, 21, null, [6,2,4,6]],
    ['values.pop(0);values.append(7)', ['values' => [2,4,6]], 6, 0, 23, null, [4,6,7]],
    ['if(values.length>0){values.pop();}', ['values' => []], 2, 0, 6, null, null],
    ['if(values.length>0){values.pop();}', ['values' => [2,4,6]], 5, 0, 17, null, [2,4]],
    ['values.pop()', ['values' => []], 1, 0, 4, 'index-range', null],
    ['values.append(7)', ['values' => range(0,15)], 18, 0, 21, 'list-capacity', null],
    ['values.insert(.5,7)', ['values' => range(0,15)], 19, 0, 22, 'index-not-integer', null],
    ['values.length', ['values' => [2,4,6]], 4, 0, 6, null, 3],
    ['values.length+1', ['values' => [2,4,6]], 5, 1, 11, null, 4],
    ['values.append(7);a=values.length', ['a' => 0, 'values' => [2,4,6]], 6, 0, 16, null, 4],
    ['i=i+1; values[i]=values[0]+1', ['i' => 0, 'values' => [2,4,6]], 8, 2, 22, null, 3],
    ["if(a>0){b=1;}\nvalues.append(b)", ['a' => 1, 'b' => 0, 'values' => []], 5, 0, 19, null, [1]],
];
foreach ($listCases as [$source, $variables, $inputs, $operations, $end, $fault, $expected]) {
    $initial = $variables;
    $exact = $expected === null ? null : (is_array($expected) ? array_map(fn ($number) => ['n' => $number, 'd' => 1], $expected) : ['n' => $expected, 'd' => 1]);
    check(ExpressionValidator::analyze($source, $variables) === ['literalCount' => $inputs, 'operationCount' => $operations, 'end' => $end, 'fault' => $fault, 'result' => $exact], 'selected branch, index, mutation cost and exact output agree: ' . $source);
    check($variables === $initial, 'extended execution does not change the saved initial list or scalar: ' . $source);
    $listIntro = ['example' => 'flow', 'expression' => $source, 'variables' => $variables, 'cursor' => $end];
    check(ProjectValidator::validate([...$project, 'intro' => $listIntro])['intro'] === $listIntro, 'extended source restores at its path-dependent end: ' . $source);
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => [...$listIntro, 'cursor' => $end + 1]]), 'extended cursor cannot exceed selected completion or fault: ' . $source, null, InvalidArgumentException::class);
}
check(ExpressionValidator::bindings(['values' => [2.0,-0.0,.000001], 'empty' => []]) === ['values' => [2,0,.000001], 'empty' => []], 'flat lists normalize integer floats and negative zero while preserving an empty array');
rejects(fn () => ExpressionValidator::analyze('if(a>0){b=1;} values.append(b)', ['a'=>1,'b'=>0,'values'=>[]]), 'a closing condition block still requires a semicolon or newline before the next statement', null, InvalidArgumentException::class);
$fullReservation = ['first' => [], 'second' => [], 'third' => [], ...array_fill_keys(array_map(fn ($n) => 'a'.$n, range(0,12)), 0)];
check(count(ExpressionValidator::bindings($fullReservation)) === 16 && ExpressionValidator::analyze('a0', $fullReservation)['literalCount'] === 1, 'three list reservations and thirteen scalars fill 64 cells without adding unused inputs');
foreach ([[range(0,16)], [[[1]]], [[null]], [['2']], [[true]], [[INF]], [[.0000001]], [[0=>2,2=>4]], [(object) [2,4]], [new ArrayObject([2])]] as [$badList]) {
    rejects(fn () => ExpressionValidator::bindings(['unused' => $badList]), 'list bindings reject long, nested, nonnumeric or non-dense values', null, InvalidArgumentException::class);
}
rejects(fn () => ExpressionValidator::bindings(['a'=>[], 'b'=>[], 'c'=>[], 'd'=>[]]), 'four empty list reservations exceed the full-map 64-cell limit', null, InvalidArgumentException::class);
foreach (['values=1', 'values=other', 'values.length=1', 'values.length()', 'len(values)', 'values.sort()', 'values.append()', 'values.append(1,2)', 'values.insert(1)', 'values.pop(0,1)', 'values.append(other)', 'if(a){a=1;}', 'if(a>0&&a<2){a=1;}', 'if(a>0){a=1;', 'if(a>0){missing=1;}else{a=2;}', 'if(a>0){a=1;}else if(a<0){a=2;}', 'values[0][0]', 'values[0]=[1,2]'] as $source) {
    rejects(fn () => ExpressionValidator::analyze($source, ['a'=>0, 'values'=>[2,4,6], 'other'=>[1]]), 'unsupported conditional, alias, array literal or arbitrary call is rejected: ' . $source, null, InvalidArgumentException::class);
}
foreach (['<'=>true, '<='=>true, '>'=>false, '>='=>false, '=='=>false, '!='=>true] as $operator=>$truth) {
    $source = 'if(-1/3'.$operator.'-1/4){a=1;}else{a=2;}';
    check(ExpressionValidator::analyze($source, ['a'=>0])['result'] === ['n'=>$truth ? 1 : 2,'d'=>1], 'negative exact fractions support comparison '.$operator);
}
$closeFractions = '(999999*999999-1)/(999999*999999)';
$nearFractions = '(999998*999998-1)/(999998*999998)';
check(ExpressionValidator::analyze('if('.$closeFractions.'>'.$nearFractions.'){a=1;}else{a=2;}', ['a'=>0])['result'] === ['n'=>1,'d'=>1], 'near fractions compare without overflowing cross products or introducing a fake arithmetic range fault');
check(ExpressionValidator::analyze('if(1/3==2/6){a=1;}else{a=2;}', ['a'=>0])['result'] === ['n'=>1,'d'=>1], 'different exact fraction representations compare equal');
rejects(fn () => ExpressionValidator::analyze(str_repeat('if(a>0){',5).'a=1;'.str_repeat('}',5), ['a'=>1]), 'condition blocks reject nesting beyond four', null, InvalidArgumentException::class);
rejects(fn () => ExpressionValidator::analyze('if(a>0){'.implode(';',array_fill(0,16,'a=1')).'}', ['a'=>1]), 'conditions and all branch assignments share the sixteen-statement limit', null, InvalidArgumentException::class);


$whileCases = [
    ['while(i<values.length){sum=sum+values[i];i=i+1;}', ['values'=>[2,4,6],'i'=>0,'sum'=>0], 7, 2, 58, null, 3],
    ['while(i<values.length){sum=sum+values[i];i=i+1;};sum=sum', ['values'=>[2,4,6],'i'=>0,'sum'=>0], 7, 2, 61, null, 12],
    ['while(i<3){i=i+1;}', ['i'=>0], 3, 1, 36, null, 3],
    ['while(i<3){i=i+1;}', ['i'=>3], 3, 1, 7, null, null],
    ['while(i<values.length){sum=sum+values[i];i=i+1;}', ['values'=>[],'i'=>0,'sum'=>0], 4, 2, 8, null, null],
    ['while(i<3){}', ['i'=>0], 2, 0, 647, 'loop-limit', null],
    ['while(i<999999){i=i+1;}', ['i'=>0], 3, 1, 1160, 'loop-limit', null],
    ['while(i<128){i=i+1;}', ['i'=>0], 3, 1, 1161, null, 128],
    ['while(i<=128){i=i+1;}', ['i'=>0], 3, 1, 1160, 'loop-limit', null],
    ['while(a<1){a=1;}', ['a'=>0], 3, 0, 17, null, 1],
    ['while(a<1){a=1/0;}', ['a'=>0], 4, 1, 11, 'division-by-zero', null],
    ['while(i<1){values[i+1]=7;}', ['i'=>0,'values'=>[2]], 6, 1, 16, 'index-range', null],
    ['while(i<1){values[i+1]=7;}', ['i'=>1,'values'=>[2]], 6, 1, 10, null, null],
    ['while(values.length>0){values.pop();}', ['values'=>[2,4,6]], 5, 0, 44, null, []],
    ['while(values.length<3){values.append(2);}', ['values'=>[]], 3, 0, 39, null, [2,2,2]],
    ['while(values.length>0){values.pop(0);}', ['values'=>[2,4,6]], 6, 0, 51, null, []],
    ['while(i<2){j=0;while(j<2){j=j+1;};i=i+1;}', ['i'=>0,'j'=>0], 7, 2, 81, null, 2],
    ['while(a==0){while(a==0){};}', ['a'=>0], 3, 0, 647, 'loop-limit', null],
    ['if(a<0){while(a==0){values[99]=1;};}else{a=7;}', ['a'=>0,'values'=>[2]], 8, 0, 17, null, 7],
];
foreach ($whileCases as [$source,$variables,$inputs,$operations,$end,$fault,$expected]) {
    $initial = $variables;
    $exact = $expected === null ? null : (is_array($expected) ? array_map(fn ($number)=>['n'=>$number,'d'=>1],$expected) : ['n'=>$expected,'d'=>1]);
    check(ExpressionValidator::analyze($source,$variables) === ['literalCount'=>$inputs,'operationCount'=>$operations,'end'=>$end,'fault'=>$fault,'result'=>$exact], 'while checks current RAM, visible loop-back and selected runtime fault: '.$source);
    check($variables === $initial, 'loop execution preserves its source initial map: '.$source);
    $whileIntro=['example'=>'flow','expression'=>$source,'variables'=>$variables,'cursor'=>$end];
    check(ProjectValidator::validate([...$project,'intro'=>$whileIntro])['intro'] === $whileIntro, 'while dynamic completion or limit remains a valid saved cursor: '.$source);
    rejects(fn()=>ProjectValidator::validate([...$project,'intro'=>[...$whileIntro,'cursor'=>$end+1]]), 'while cursor cannot pass its dynamic final frame: '.$source,null,InvalidArgumentException::class);
}
$programDetails = new ReflectionMethod(ExpressionValidator::class,'programAnalyze');
$bindingDetails = new ReflectionMethod(ExpressionValidator::class,'bindingData');
$sumDetails = $programDetails->invoke(null,'while(i<values.length){sum=sum+values[i];i=i+1;}',$bindingDetails->invoke(null,['values'=>[2,4,6],'i'=>0,'sum'=>0]),true);
check($sumDetails['bodyEntries'] === 3 && $sumDetails['memory']['sum'] === ['n'=>12,'d'=>1] && $sumDetails['memory']['i'] === ['n'=>3,'d'=>1], 'sum remains twelve in RAM while the last assignment outputs index three');
$stepSource='while(a<999999){a=a+1;b=b+1;c=c+1;d=d+1;e=e+1;f=f+1;g=g+1;h=h+1;}';
$stepVariables=array_fill_keys(range('a','h'),0);
$stepDetails=$programDetails->invoke(null,$stepSource,$bindingDetails->invoke(null,$stepVariables),true);
check($stepDetails['analysis']['end'] === 2048 && $stepDetails['analysis']['fault'] === 'step-limit' && $stepDetails['bodyEntries'] === 55, 'frame 2048 is an actual STEP_LIMIT fault before the attempted stage applies');
check($stepDetails['memory']['g'] === ['n'=>55,'d'=>1] && $stepDetails['memory']['h'] === ['n'=>54,'d'=>1], 'step budget keeps completed writes from the partial final body');
$loopDetails=$programDetails->invoke(null,'while(i<999999){i=i+1;}',$bindingDetails->invoke(null,['i'=>0]),true);
check($loopDetails['bodyEntries'] === 128 && $loopDetails['memory']['i'] === ['n'=>128,'d'=>1], 'global 128-body limit preserves the last completed assignment before the rejected entry');
foreach (['while(i<1)i=i+1;', 'while(i<1){i=i+1;', 'while(i){i=i+1;}', 'while(i<1){missing=1;}', 'while(i<1){break;}', 'while(i<1){}else{i=1;}', str_repeat('while(i<1){',5).'i=1;'.str_repeat('}',5)] as $source) {
    rejects(fn()=>ExpressionValidator::analyze($source,['i'=>0]), 'while syntax, bindings and shared block depth are validated before execution: '.$source,null,InvalidArgumentException::class);
}

$advancedCases=[
 ['for(i=0;i<values.length;i=i+1){sum=sum+values[i];}',['values'=>[2,4,6],'i'=>0,'sum'=>0],8,2,62,null,3],
 ['for(i=0;i<values.length;i=i+1){sum=sum+values[i];}sum;',['values'=>[2,4,6],'i'=>0,'sum'=>0],8,2,62,null,12],
 ['for(i=3;i<3;i=i+1){sum=sum+values[i];}',['values'=>[2,4,6],'i'=>0,'sum'=>0],9,2,18,null,3],
 ['function add(x,y){return x+y;}sum=add(2,4);',['sum'=>0],3,1,22,null,6],
 ['function f(x){return x+1;}sum=f(f(2));',['sum'=>0],3,1,32,null,4],
 ['function inc(x){x=x+1;return x;}sum=inc(a);',['a'=>3,'sum'=>0],3,1,20,null,4],
 ['function inc(){a=a+1;return a;}b=a+inc();',['a'=>3,'b'=>0],3,2,20,null,7],
 ['function inc(){a=a+1;return a;}function f(x,y){return x*10+y;}sum=f(a,inc());',['a'=>3,'sum'=>0],4,3,37,null,34],
 ['function total(items){let acc=0;let j=0;for(j=0;j<items.length;j=j+1){acc=acc+items[j];}return acc;}sum=total(values);',['values'=>[2,4,6],'i'=>0,'sum'=>0],9,2,80,null,12],
 ['function fact(n){if(n<=1){return 1;}return n*fact(n-1);}sum=fact(5);',['sum'=>0],5,2,106,null,120],
 ['function fact(n){if(n<=1){return 1;}return n*fact(n-1);}sum=fact(8);',['sum'=>0],5,2,169,null,40320],
 ['function fact(n){if(n<=1){return 1;}return n*fact(n-1);}sum=fact(9);',['sum'=>0],5,2,120,'call-depth-limit',null],
 ['function f(){return 2;}sum=f();',['sum'=>0],2,0,13,null,2],
 ['function f(){return;}f();',[],0,0,5,null,null],
 ['function f(){return;}sum=f();',['sum'=>0],1,0,6,'void-return',null],
 ['function f(){return x;let x=2;}sum=f();',['sum'=>0],2,0,6,'uninitialized-local',null],
 ['function f(){x=1;let x=2;return x;}sum=f();',['sum'=>0],3,0,8,'uninitialized-local',null],
 ['function f(){if(a<0){return x;}let x=2;return x;}sum=f();',['a'=>0,'sum'=>0],4,0,22,null,2],
];
foreach($advancedCases as[$source,$variables,$inputs,$operations,$end,$fault,$expected]){
 $initial=$variables;$exact=$expected===null?null:['n'=>$expected,'d'=>1];
 check(ExpressionValidator::analyze($source,$variables)===['literalCount'=>$inputs,'operationCount'=>$operations,'end'=>$end,'fault'=>$fault,'result'=>$exact],'for/function stages, exact return and bounded faults agree: '.$source);
 check($variables===$initial,'calls preserve the saved initial map and numeric argument values: '.$source);
 $advancedIntro=['example'=>'flow','expression'=>$source,'variables'=>$variables,'cursor'=>$end];
 check(ProjectValidator::validate([...$project,'intro'=>$advancedIntro])['intro']===$advancedIntro,'for/function source restores at its actual endpoint: '.$source);
 rejects(fn()=>ProjectValidator::validate([...$project,'intro'=>[...$advancedIntro,'cursor'=>$end+1]]),'for/function cursor cannot pass its execution or fault: '.$source,null,InvalidArgumentException::class);
}
$advancedDetails=new ReflectionMethod(ExpressionValidator::class,'advancedAnalyze');
$incDetails=$advancedDetails->invoke(null,'function inc(){a=a+1;return a;}b=a+inc();',$bindingDetails->invoke(null,['a'=>3,'b'=>0]),true);
check($incDetails['memory']['a']===['n'=>4,'d'=>1]&&$incDetails['memory']['b']===['n'=>7,'d'=>1],'left operand is captured before the right function changes global RAM');
$byValue=$advancedDetails->invoke(null,'function inc(x){x=x+1;return x;}sum=inc(a);',$bindingDetails->invoke(null,['a'=>3,'sum'=>0]),true);
check($byValue['memory']['a']===['n'=>3,'d'=>1]&&$byValue['memory']['sum']===['n'=>4,'d'=>1]&&$byValue['stackCells']===0,'numeric parameters are copied and normal return releases the frame');
$byReference=$advancedDetails->invoke(null,'function touch(xs){xs[0]=xs[0]+1;return xs[0];}sum=touch(values);',$bindingDetails->invoke(null,['values'=>[2,4,6],'sum'=>0]),true);
check($byReference['memory']['values']['slots'][0]===['n'=>3,'d'=>1]&&$byReference['memory']['sum']===['n'=>3,'d'=>1],'list parameters reference the original fixed RAM cells');
foreach([[[2,4],1,22],[[2],0,21]]as[$values,$targetIndex,$end]){
 $initialBindings=['values'=>$values];$source='function cut(){values.pop();return 9;}values['.$targetIndex.']=cut();';
 $cut=$advancedDetails->invoke(null,$source,$bindingDetails->invoke(null,$initialBindings),true);
 check($cut['analysis']['end']===$end&&$cut['analysis']['fault']==='index-range'&&$cut['analysis']['result']===null,'indexed assignment faults at final write if its RHS removed the target');
 check($cut['memory']['values']['length']===count($values)-1&&$cut['memory']['values']['slots'][$targetIndex]===null,'a committed pop remains and its cleared inactive slot is not overwritten');
 check($initialBindings===['values'=>$values]&&$cut['depth']===0,'failed indexed assignment keeps initial bindings and completed call unwind');
}
$inserted=$advancedDetails->invoke(null,'function add(){values.insert(0,7);i=0;return 9;}values[i]=add();',$bindingDetails->invoke(null,['values'=>[2,4],'i'=>1]),true);
check($inserted['analysis']['end']===33&&$inserted['analysis']['fault']===null&&$inserted['memory']['i']===['n'=>0,'d'=>1]&&$inserted['memory']['values']['length']===3&&array_slice($inserted['memory']['values']['slots'],0,3)===[['n'=>7,'d'=>1],['n'=>9,'d'=>1],['n'=>4,'d'=>1]],'RHS insertion preserves the previously resolved target index rather than evaluating a changed index again');
$arithmeticCut=$advancedDetails->invoke(null,'function cut(){values.pop();return 9;}values[1]=1+cut();',$bindingDetails->invoke(null,['values'=>[2,4]]),true);
check($arithmeticCut['analysis']['end']===25&&$arithmeticCut['analysis']['fault']==='index-range'&&$arithmeticCut['memory']['values']['slots'][1]===null,'arithmetic RHS also rechecks the target at its final write');
$callLimitSource='function f(){return;}for(i=0;i<100;i=i+1){f();f();}';
$callLimit=$advancedDetails->invoke(null,$callLimitSource,$bindingDetails->invoke(null,['i'=>0]),true);
check($callLimit['analysis']['fault']==='call-limit'&&$callLimit['analysis']['end']===1229&&$callLimit['calls']===128&&$callLimit['memory']['i']===['n'=>64,'d'=>1],'129th call faults at frame push while retaining completed iterations');
$stackSource='function f(n){'.implode('',array_map(fn($n)=>'let l'.$n.'=0;',range(0,9))).'return f(n+1)+1+1+1;}sum=f(0);';
$stackLimit=$advancedDetails->invoke(null,$stackSource,$bindingDetails->invoke(null,['sum'=>0]),true);
check($stackLimit['analysis']['fault']==='stack-limit'&&$stackLimit['stackCells']===119&&$stackLimit['depth']===7,'128 stack cells are checked after call-count and depth guards before pushing a new frame');
foreach(['function f(){return 1;}sum=missing();','function f(x){return x;}sum=f();','return 1;','function f(x,x){return 1;}sum=f(1,2);','function f(x){let x=1;return x;}sum=f(1);','function f(){let x=1;let x=2;return x;}sum=f();','function f(){if(a>0){let x=1;}return 1;}sum=f();','let x=1;for(i=0;i<1;i=i+1){}','for(let i=0;i<1;i=i+1){}','for(i=0;i<1;i++){}','function f(x){return x;}sum=f(values);','function f(x){let y=x;return y;}sum=f(values);','function f(x){x.append(1);return 1;}sum=f(2);','function f(){function g(){return 1;}return g();}sum=f();']as$source){
 rejects(fn()=>ExpressionValidator::analyze($source,['a'=>0,'i'=>0,'sum'=>0,'values'=>[2,4,6]]),'unsupported scope, undeclared call, arity or static type is rejected: '.$source,null,InvalidArgumentException::class);
}
$largeFrame='function f(x){return x'.str_repeat('+1',128).';}sum=f(0);';
rejects(fn()=>ExpressionValidator::analyze($largeFrame,['sum'=>0]),'one frame larger than 128 cells is rejected before execution',null,InvalidArgumentException::class);
check(ExpressionValidator::analyze(str_repeat(' ',2048-strlen('for(i=0;i<0;i=0){}')).'for(i=0;i<0;i=0){}',['i'=>0])['result']===['n'=>0,'d'=>1],'new for syntax accepts exactly 2048 source characters');
rejects(fn()=>ExpressionValidator::analyze(str_repeat(' ',2049-strlen('for(i=0;i<0;i=0){}')).'for(i=0;i<0;i=0){}',['i'=>0]),'new syntax rejects source beyond 2048 characters',null,InvalidArgumentException::class);
$assignmentSettings = ['expressions' => ['a=a+1', 'a+a'], 'variables' => ['a' => 2, 'unused' => -4.5], 'cursor' => 8, 'selected' => 'left'];
$assignmentProject = [...$variableProject, 'intro' => ['example' => 'flow', 'expression' => 'a=a+1', 'variables' => ['a' => 2, 'unused' => -4.5], 'cursor' => 8], 'introComparison' => $assignmentSettings];
check(ProjectValidator::validate($assignmentProject) === $assignmentProject, 'comparison assignment and pure expression share initial bindings without sharing runtime mutation');
check(ProjectValidator::validate([...$assignmentProject, 'intro' => [...$assignmentProject['intro'], 'expression' => 'a+a', 'cursor' => 7], 'introComparison' => [...$assignmentSettings, 'selected' => 'right']])['intro']['cursor'] === 7, 'assignment comparison clamps the selected pure expression to its independent end');
rejects(fn () => ProjectValidator::validate([...$variableProject, 'introComparison' => [...$variableSettings, 'variables' => [...$variableBindings, 'unused' => 0.5]]]), 'comparison rejects a changed unused binding', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$variableProject, 'introComparison' => [...$variableSettings, 'variables' => ['a' => 2, 'b' => 4, 'c' => 6]]]), 'comparison rejects a missing unused binding', null, InvalidArgumentException::class);
$emptyVariables = [...$freeProject, 'intro' => [...$freeProject['intro'], 'variables' => []], 'introComparison' => [...$freeSettings, 'variables' => []]];
check(ProjectValidator::validate($emptyVariables) === $emptyVariables, 'decoded explicit empty objects agree when both variable fields are present');
$emptyEncoded = json_decode(ProjectValidator::encode($emptyVariables), false, 64, JSON_THROW_ON_ERROR);
check($emptyEncoded->intro->variables instanceof stdClass && $emptyEncoded->introComparison->variables instanceof stdClass, 'empty decoded variable maps encode back to JSON objects');
rejects(fn () => ProjectValidator::validate([...$emptyVariables, 'introComparison' => $freeSettings]), 'an omitted comparison map differs from an explicit empty primary map', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$emptyVariables, 'intro' => $freeProject['intro']]), 'an omitted primary map differs from an explicit empty comparison map', null, InvalidArgumentException::class);
rejects(fn () => ProjectValidator::validate([...$emptyVariables, 'introComparison' => [...$freeSettings, 'variables' => null]]), 'explicit null variables do not default to an empty object', null, InvalidArgumentException::class);
foreach ([
    [[8, 0, 2], ['divide', 'add'], 6, 13], [[8, 2, 0], ['add', 'divide'], 10, 6],
    [[8, 0, 0], ['divide', 'divide'], 6, 6], [[8, 0, 2], ['divide', 'divide'], 6, 10],
    [[8, 2, -2], ['divide', 'add'], 13, 10], [[8, 2, 2], ['divide', 'subtract'], 13, 10],
    [[8, 2, 0], ['divide', 'multiply'], 13, 10],
] as [$values, $operations, $leftEnd, $rightEnd]) {
    $end = max($leftEnd, $rightEnd);
    foreach (['left' => $leftEnd, 'right' => $rightEnd] as $grouping => $selectedEnd) {
        $clampedProject = [...$project, 'intro' => ['example' => 'flow', 'values' => $values, 'operations' => $operations, 'grouping' => $grouping, 'cursor' => $selectedEnd], 'introComparison' => ['values' => $values, 'operations' => $operations, 'cursor' => $end]];
        $label = $grouping . ' ' . implode('/', $operations) . ' with ' . implode(',', $values);
        check(ProjectValidator::validate($clampedProject) === $clampedProject, 'comparison clamps only the selected side at its own end: ' . $label);
        rejects(fn () => ProjectValidator::validate([...$clampedProject, 'introComparison' => [...$clampedProject['introComparison'], 'cursor' => $end + 1]]), 'comparison cursor cannot exceed both ends: ' . $label, null, InvalidArgumentException::class);
        rejects(fn () => ProjectValidator::validate([...$clampedProject, 'intro' => [...$clampedProject['intro'], 'cursor' => $selectedEnd - 1]]), 'selected side cannot lag behind the common cursor: ' . $label, null, InvalidArgumentException::class);
    }
}
foreach ([
    [[8, 2, 0], ['add', 'divide'], ['none', 'left'], [6, 10]],
    [[8, 2, 0], ['add', 'divide'], ['none', 'right'], [6, 6]],
    [[8, 0, 2], ['divide', 'add'], ['none', 'right'], [6, 13]],
    [[8, 0, 2], ['divide', 'add'], ['none', 'left'], [6, 6]],
    [[8, 0, 2], ['divide', 'multiply'], ['none', 'right'], [6, 10]],
    [[8, 2, 0], ['divide', 'divide'], ['none', 'right'], [10, 6]],
] as [$values, $operations, $groupings, $ends]) {
    $end = max($ends);
    foreach ($groupings as $index => $grouping) {
        $pairedFault = [...$project, 'intro' => ['example' => 'flow', 'values' => $values, 'operations' => $operations, 'grouping' => $grouping, 'cursor' => $ends[$index]], 'introComparison' => ['values' => $values, 'operations' => $operations, 'cursor' => $end, 'groupings' => $groupings]];
        $label = implode('/', $groupings) . ' selecting ' . $grouping . ' for ' . implode('/', $operations);
        check(ProjectValidator::validate($pairedFault) === $pairedFault, 'chosen pair uses its own maximum and precedence-clamped cursor: ' . $label);
        rejects(fn () => ProjectValidator::validate([...$pairedFault, 'introComparison' => [...$pairedFault['introComparison'], 'cursor' => $end + 1]]), 'common cursor cannot use the end of an absent grouping: ' . $label, null, InvalidArgumentException::class);
        rejects(fn () => ProjectValidator::validate([...$pairedFault, 'intro' => [...$pairedFault['intro'], 'cursor' => $ends[$index] - 1]]), 'chosen pair primary cursor cannot contradict common cursor: ' . $label, null, InvalidArgumentException::class);
    }
}
foreach ([
    'null' => null, 'string' => '1,2,3', 'object' => (object) ['a' => 1, 'b' => 2, 'c' => 3],
    'empty' => [], 'short' => [1, 2], 'long' => [1, 2, 3, 4],
    'named keys' => ['a' => 1, 'b' => 2, 'c' => 3], 'nonzero keys' => [1 => 1, 2 => 2, 3 => 3], 'sparse keys' => [0 => 1, 1 => 2, 3 => 3],
    'numeric string' => ['1', 2, 3], 'integer-valued float' => [1.0, 2, 3], 'fraction' => [1.5, 2, 3],
    'boolean' => [true, 2, 3], 'null member' => [null, 2, 3], 'nested array' => [[1], 2, 3],
    'NaN' => [NAN, 2, 3], 'infinity' => [INF, 2, 3], 'negative infinity' => [-INF, 2, 3],
    'below bound' => [-1000, 2, 3], 'above bound' => [1, 2, 1000],
] as $kind => $values) {
    rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => 'flow', 'cursor' => 0, 'values' => $values]]), 'flow rejects ' . $kind . ' input values', null, InvalidArgumentException::class);
}
foreach (['cpu', 'memory', 'disk'] as $exampleId) { rejects(fn () => ProjectValidator::validate([...$project, 'intro' => ['example' => $exampleId, 'cursor' => 0, 'values' => [1, 2, 3]]]), 'custom values rejected for ' . $exampleId . ' lesson', null, InvalidArgumentException::class); }
$invalidFlow = [...$project, 'intro' => ['example' => 'flow', 'cursor' => 0, 'values' => [1, 2, 1000]]];
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $invalidFlow]))->data['status'] === 400 && count($store->list(7)) === 1, 'invalid custom flow returns HTTP 400 without creating a project');
$objectFlow = json_decode(ProjectValidator::encode($project), false, 64, JSON_THROW_ON_ERROR); $objectFlow->intro->values = (object) $flowValues;
$objectBody = json_encode(['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $objectFlow], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $project], 'test-nonce', $objectBody))->data['status'] === 400 && count($store->list(7)) === 1, 'REST rejects a numeric-key JSON object masquerading as a values array');
$objectOperations = json_decode(ProjectValidator::encode($project), false, 64, JSON_THROW_ON_ERROR); $objectOperations->intro->operations = (object) $flowOperations;
$operationsBody = json_encode(['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $objectOperations], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $project], 'test-nonce', $operationsBody))->data['status'] === 400 && count($store->list(7)) === 1, 'REST rejects a numeric-key JSON object masquerading as an operations array');
$pastFault = [...$project, 'intro' => ['example' => 'flow', 'cursor' => 11, 'values' => [8, 2, 0], 'operations' => ['add', 'divide']]];
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $pastFault]))->data['status'] === 400 && count($store->list(7)) === 1, 'REST rejects a cursor beyond a division fault without creating a project');
foreach (['values', 'operations'] as $field) {
    $nativeComparison = json_decode(ProjectValidator::encode($comparisonProject), false, 64, JSON_THROW_ON_ERROR);
    $nativeComparison->introComparison->{$field} = (object) $comparisonSettings[$field];
    $comparisonBody = json_encode(['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $nativeComparison], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $comparisonProject], 'test-nonce', $comparisonBody))->data['status'] === 400 && count($store->list(7)) === 1, 'REST rejects a numeric-key JSON object masquerading as comparison ' . $field);
}
$nativeGroupingPair = json_decode(ProjectValidator::encode($noneComparison), false, 64, JSON_THROW_ON_ERROR); $nativeGroupingPair->introComparison->groupings = (object) ['none', 'left'];
$groupingPairBody = json_encode(['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $nativeGroupingPair], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $noneComparison], 'test-nonce', $groupingPairBody))->data['status'] === 400 && count($store->list(7)) === 1, 'REST rejects a numeric-key JSON object masquerading as comparison groupings');
$GLOBALS['actor'] = 9;
$comparisonSaved = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '33333333-3333-4333-8333-333333333333', 'project' => $comparisonProject]));
$comparisonId = $comparisonSaved->data['id'];
check($comparisonSaved->data['project']->intro->grouping === 'right' && $comparisonSaved->data['project']->intro->cursor === 9 && (array) $comparisonSaved->data['project']->introComparison === $comparisonSettings, 'REST stores 36 versus 26 comparison settings and the selected right panel');
$comparisonRestored = Projects::response($store->read(9, $comparisonId));
check($comparisonRestored['project']->introComparison->values === [2, 4, 6] && $comparisonRestored['project']->introComparison->operations === ['add', 'multiply'] && $comparisonRestored['project']->introComparison->cursor === 9, 'comparison configuration and common cursor restore without derived execution state');
$GLOBALS['siteAdmin'] = true; check(RestController::dispatch('publish', new WP_REST_Request(['id' => $comparisonId], ['published' => true, 'revision' => 1]))->data['status'] === 403, 'publishing an example needs the teacher capability, not site administration'); $GLOBALS['siteAdmin'] = false;
$GLOBALS['teacher'] = true;
$comparisonPublished =RestController::dispatch('publish', new WP_REST_Request(['id' => $comparisonId], ['published' => true, 'revision' => 1]));
check($comparisonPublished->data['revision'] === 2, 'teacher can publish a saved comparison');
$comparisonExample = RestController::dispatch('example', new WP_REST_Request(['id' => $comparisonId]));
check($comparisonExample->data['project']['intro'] === [...$comparisonProject['intro'], 'cursor' => 0] && $comparisonExample->data['project']['introComparison'] === [...$comparisonSettings, 'cursor' => 0] && !isset($comparisonExample->data['project']['presentation']['theme']), 'public comparison preserves the expression and grouping while both cursors restart at zero');
check(ProjectValidator::validate(json_decode(wp_json_encode($comparisonExample->data['project']), true, 64, JSON_THROW_ON_ERROR))['introComparison']['cursor'] === 0 && Projects::response($store->read(9, $comparisonId))['project']->introComparison->cursor === 9, 'public comparison is reloadable and does not alter the owner common cursor');
$comparisonJson = $store->read(9, $comparisonId)['project_json'];
$comparisonStatement = $GLOBALS['wpdb']->pdo->prepare('UPDATE test_oj_os_lab_projects SET project_json=? WHERE id=?');
$comparisonStatement->execute([ProjectValidator::encode(ProjectValidator::validate($noneComparison)), $comparisonId]);
$noneExample = RestController::dispatch('example', new WP_REST_Request(['id' => $comparisonId]));
check($noneExample->data['project']['intro']['grouping'] === 'none' && $noneExample->data['project']['intro']['cursor'] === 0 && $noneExample->data['project']['introComparison'] === [...$noneComparison['introComparison'], 'cursor' => 0], 'public none/left comparison preserves the ordered pair and resets both cursors');
check(ProjectValidator::validate(json_decode(wp_json_encode($noneExample->data['project']), true, 64, JSON_THROW_ON_ERROR))['introComparison']['groupings'] === ['none', 'left'], 'published no-parentheses comparison reloads with precedence semantics');
foreach ([['labMode' => 'hardware', 'mode' => 'advanced'], ['labMode' => 'algorithms', 'mode' => 'basic']] as $presentation) {
    $comparisonStatement->execute([ProjectValidator::encode([...$noneComparison, 'presentation' => $presentation]), $comparisonId]);
    $inactiveExample = RestController::dispatch('example', new WP_REST_Request(['id' => $comparisonId]));
    check(!isset($inactiveExample->data['project']['introComparison']) && !isset($inactiveExample->data['project']['intro']), 'public ' . $presentation['labMode'] . '/' . $presentation['mode'] . ' excludes inactive intro comparison settings');
}
$comparisonStatement->execute([$comparisonJson, $comparisonId]);
$clampedComparison = [...$comparisonProject, 'intro' => ['example' => 'flow', 'cursor' => 6, 'values' => [8, 0, 2], 'operations' => ['divide', 'add'], 'grouping' => 'none'], 'introComparison' => ['values' => [8, 0, 2], 'operations' => ['divide', 'add'], 'cursor' => 13, 'groupings' => ['none', 'right']]];
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00' WHERE id=" . $comparisonId);
$clampedSaved = RestController::dispatch('save', new WP_REST_Request(['id' => $comparisonId], ['revision' => 2, 'project' => $clampedComparison]));
check($clampedSaved->data['revision'] === 3 && $clampedSaved->data['project']->intro->grouping === 'none' && $clampedSaved->data['project']->intro->cursor === 6 && $clampedSaved->data['project']->introComparison->cursor === 13 && $clampedSaved->data['project']->introComparison->groupings === ['none', 'right'], 'REST persists the none/right pair and an earlier no-parentheses fault while the other side reaches its end');
$clampedPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $comparisonId], ['published' => true, 'revision' => 3]));
$clampedExample = RestController::dispatch('example', new WP_REST_Request(['id' => $comparisonId]));
check($clampedPublished->data['revision'] === 4 && $clampedExample->data['project']['intro']['cursor'] === 0 && $clampedExample->data['project']['intro']['grouping'] === 'none' && $clampedExample->data['project']['introComparison'] === [...$clampedComparison['introComparison'], 'cursor' => 0], 'public clamped none/right comparison retains fault-causing settings and restarts both panels');
$store->delete(9, $comparisonId, 4); $GLOBALS['actor'] = 7; $GLOBALS['teacher'] = false;
check($store->list(9) === [] && count($store->list(7)) === 1, 'comparison fixture cleanup preserves existing owner quota and permission checks');
$objectExpressions = json_decode(ProjectValidator::encode($freeProject), false, 64, JSON_THROW_ON_ERROR); $objectExpressions->introComparison->expressions = (object) $freeSettings['expressions'];
$objectExpressionsBody = json_encode(['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $objectExpressions], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $freeProject], 'test-nonce', $objectExpressionsBody))->data['status'] === 400 && count($store->list(7)) === 1, 'REST rejects a numeric-key JSON object masquerading as the expressions tuple');
$badSource = [...$project, 'intro' => ['example' => 'flow', 'expression' => '2(3)', 'cursor' => 0]];
$sourceError = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $badSource]));
check($sourceError->data['status'] === 400 && str_contains($sourceError->message, '수식') && count($store->list(7)) === 1, 'REST reports a friendly expression syntax error without creating a record');
$pastExpressionFault = [...$project, 'intro' => ['example' => 'flow', 'expression' => '1/0', 'cursor' => 6]];
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $pastExpressionFault]))->data['status'] === 400, 'REST rejects a dynamic cursor after the true divide-by-zero compute stage');
$GLOBALS['actor'] = 10;
$apiFreeProject = [...$freeProject, 'intro' => ['example' => 'flow', 'expression' => '(2 + 4) × 6', 'cursor' => 13], 'introComparison' => [...$freeSettings, 'selected' => 'right']];
$freeSaved = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '44444444-4444-4444-8444-444444444444', 'project' => $apiFreeProject]));
$freeId = $freeSaved->data['id'];
check($freeSaved->data['project']->intro->expression === '(2 + 4) × 6' && $freeSaved->data['project']->introComparison->expressions === $freeSettings['expressions'] && $freeSaved->data['project']->introComparison->selected === 'right' && count((array) $freeSaved->data['project']->intro) === 3, 'REST stores only expression source and cursor with the independent selected comparison source');
$freeRestored = Projects::response($store->read(10, $freeId));
check($freeRestored['project']->introComparison->cursor === 13 && $freeRestored['project']->intro->cursor === 13 && $freeRestored['project']->introComparison->selected === 'right', 'free expression comparison restores its selected panel and common cursor');
$GLOBALS['teacher'] = true;
$freePublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $freeId], ['published' => true, 'revision' => 1]));
$freeExample = RestController::dispatch('example', new WP_REST_Request(['id' => $freeId]));
check($freePublished->data['revision'] === 2 && $freeExample->data['project']['intro'] === ['example' => 'flow', 'cursor' => 0, 'expression' => '(2 + 4) × 6'] && $freeExample->data['project']['introComparison'] === [...$freeSettings, 'cursor' => 0, 'selected' => 'right'] && !isset($freeExample->data['project']['presentation']['theme']), 'public free comparison preserves raw sources and selection while both cursors reset to zero');
check(ProjectValidator::validate(json_decode(wp_json_encode($freeExample->data['project']), true, 64, JSON_THROW_ON_ERROR))['introComparison']['selected'] === 'right', 'published free comparison is source-validated and reloadable');
$freeJson = $store->read(10, $freeId)['project_json'];
$freeStatement = $GLOBALS['wpdb']->pdo->prepare('UPDATE test_oj_os_lab_projects SET project_json=? WHERE id=?');
$singleSource = '- ( .5 + 2.25 ) × 4'; $singleProject = [...$apiFreeProject, 'intro' => ['example' => 'flow', 'expression' => $singleSource, 'cursor' => 17]]; unset($singleProject['introComparison']);
$freeStatement->execute([ProjectValidator::encode(ProjectValidator::validate($singleProject)), $freeId]);
$singleExample = RestController::dispatch('example', new WP_REST_Request(['id' => $freeId]));
check($singleExample->data['project']['intro'] === ['example' => 'flow', 'cursor' => 0, 'expression' => $singleSource] && !isset($singleExample->data['project']['introComparison']), 'public single expression preserves exact source without introducing comparison settings');
foreach ([['labMode' => 'hardware', 'mode' => 'advanced'], ['labMode' => 'algorithms', 'mode' => 'basic']] as $presentation) {
    $freeStatement->execute([ProjectValidator::encode([...$apiFreeProject, 'presentation' => $presentation]), $freeId]);
    $inactiveExpression = RestController::dispatch('example', new WP_REST_Request(['id' => $freeId]));
    check(!isset($inactiveExpression->data['project']['intro']) && !isset($inactiveExpression->data['project']['introComparison']), 'public ' . $presentation['labMode'] . '/' . $presentation['mode'] . ' excludes inactive free expressions');
}
$freeStatement->execute([$freeJson, $freeId]);
$faultSources = ['1/0', $longExpression];
$faultExpressionProject = [...$apiFreeProject, 'intro' => ['example' => 'flow', 'expression' => '1/0', 'cursor' => 5], 'introComparison' => ['expressions' => $faultSources, 'cursor' => 163, 'selected' => 'left']];
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00' WHERE id=" . $freeId);
$faultExpressionSaved = RestController::dispatch('save', new WP_REST_Request(['id' => $freeId], ['revision' => 2, 'project' => $faultExpressionProject]));
check($faultExpressionSaved->data['revision'] === 3 && $faultExpressionSaved->data['project']->intro->cursor === 5 && $faultExpressionSaved->data['project']->introComparison->cursor === 163 && $faultExpressionSaved->data['project']->introComparison->selected === 'left', 'REST keeps a selected dynamic fault at stage five while an independent expression reaches stage 163');
$faultExpressionPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $freeId], ['published' => true, 'revision' => 3]));
$faultExpressionExample = RestController::dispatch('example', new WP_REST_Request(['id' => $freeId]));
check($faultExpressionPublished->data['revision'] === 4 && $faultExpressionExample->data['project']['intro'] === ['example' => 'flow', 'cursor' => 0, 'expression' => '1/0'] && $faultExpressionExample->data['project']['introComparison'] === ['expressions' => $faultSources, 'cursor' => 0, 'selected' => 'left'], 'public faulting expressions remain valid configurations and restart both plans at zero');
$store->delete(10, $freeId, 4); $GLOBALS['actor'] = 7; $GLOBALS['teacher'] = false;
check($store->list(10) === [] && count($store->list(7)) === 1, 'free-expression fixture cleanup preserves owner quotas and permission regressions');
foreach (['intro', 'introComparison'] as $section) {
    $nativeEmpty = json_decode(ProjectValidator::encode($emptyVariables), false, 64, JSON_THROW_ON_ERROR); $nativeEmpty->{$section}->variables = [];
    $nativeEmptyBody = json_encode(['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $nativeEmpty], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $emptyArrayError = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $emptyVariables], 'test-nonce', $nativeEmptyBody));
    check($emptyArrayError->data['status'] === 400 && str_contains($emptyArrayError->message, 'JSON 객체') && count($store->list(7)) === 1, 'REST distinguishes empty [] from a variables object in ' . $section);
}
$protoProject = [...$project, 'intro' => ['example' => 'flow', 'expression' => '7', 'variables' => ['__proto__' => 2], 'cursor' => 0]];
check(RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $protoProject]))->data['status'] === 400, 'REST rejects reserved binding keys even when unused');
$GLOBALS['actor'] = 12;
$emptyNative = json_decode(ProjectValidator::encode($emptyVariables), false, 64, JSON_THROW_ON_ERROR);
$emptyNativeBody = json_encode(['clientId' => '66666666-6666-4666-8666-666666666666', 'project' => $emptyNative], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$emptySaved = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '66666666-6666-4666-8666-666666666666', 'project' => $emptyVariables], 'test-nonce', $emptyNativeBody));
check($emptySaved->data['project']->intro->variables instanceof stdClass && $emptySaved->data['project']->introComparison->variables instanceof stdClass, 'REST accepts and stores explicit empty variable objects in both DTOs');
$store->delete(12, $emptySaved->data['id'], 1);
$GLOBALS['actor'] = 11;
$variablesSaved = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '55555555-5555-4555-8555-555555555555', 'project' => $variableProject]));
$variablesId = $variablesSaved->data['id'];
check($variablesSaved->data['project']->intro->variables instanceof stdClass && $variablesSaved->data['project']->intro->variables->unused === -0.5 && (array) $variablesSaved->data['project']->introComparison->variables === $variableBindings && $variablesSaved->data['project']->intro->cursor === 7 && $variablesSaved->data['project']->introComparison->cursor === 17, 'REST stores the complete shared bindings and a shorter selected variable expression');
$variablesRestored = Projects::response($store->read(11, $variablesId));
check($variablesRestored['project']->introComparison->variables->c === 6 && $variablesRestored['project']->introComparison->variables->unused === -0.5 && $variablesRestored['project']->introComparison->selected === 'right', 'variable values including unused entries restore with the selected panel');
$GLOBALS['teacher'] = true;
$variablesPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $variablesId], ['published' => true, 'revision' => 1]));
$variablesExample = RestController::dispatch('example', new WP_REST_Request(['id' => $variablesId]));
check($variablesPublished->data['revision'] === 2 && $variablesExample->data['project']['intro']['variables'] instanceof stdClass && (array) $variablesExample->data['project']['introComparison']['variables'] === $variableBindings && $variablesExample->data['project']['intro']['cursor'] === 0 && $variablesExample->data['project']['introComparison']['cursor'] === 0, 'public comparison preserves all shared bindings as objects and resets both cursors');
check(ProjectValidator::validate(json_decode(wp_json_encode($variablesExample->data['project']), true, 64, JSON_THROW_ON_ERROR))['introComparison']['selected'] === 'right', 'published variable comparison reloads with canonical map equality');
$variablesJson = $store->read(11, $variablesId)['project_json'];
$variablesStatement = $GLOBALS['wpdb']->pdo->prepare('UPDATE test_oj_os_lab_projects SET project_json=? WHERE id=?');
$variablesStatement->execute([ProjectValidator::encode($emptyVariables), $variablesId]);
$emptyPublic = RestController::dispatch('example', new WP_REST_Request(['id' => $variablesId]));
check($emptyPublic->data['project']['intro']['variables'] instanceof stdClass && $emptyPublic->data['project']['introComparison']['variables'] instanceof stdClass, 'public explicit empty variable objects remain present and do not become arrays');
$variablesStatement->execute([ProjectValidator::encode($apiFreeProject), $variablesId]);
$absentPublic = RestController::dispatch('example', new WP_REST_Request(['id' => $variablesId]));
check(!array_key_exists('variables', $absentPublic->data['project']['intro']) && !array_key_exists('variables', $absentPublic->data['project']['introComparison']), 'legacy variable-free expression DTOs keep variables omitted');
$singleVariable = [...$variableProject, 'intro' => ['example' => 'flow', 'expression' => 'a+a', 'variables' => $variableBindings, 'cursor' => 7]]; unset($singleVariable['introComparison']);
$variablesStatement->execute([ProjectValidator::encode(ProjectValidator::validate($singleVariable)), $variablesId]);
$singleVariablePublic = RestController::dispatch('example', new WP_REST_Request(['id' => $variablesId]));
check((array) $singleVariablePublic->data['project']['intro']['variables'] === $variableBindings && !isset($singleVariablePublic->data['project']['introComparison']), 'public single variable expression preserves the full map without creating a comparison');
foreach ([['labMode' => 'hardware', 'mode' => 'advanced'], ['labMode' => 'algorithms', 'mode' => 'basic']] as $presentation) {
    $variablesStatement->execute([ProjectValidator::encode([...$variableProject, 'presentation' => $presentation]), $variablesId]);
    $inactiveVariables = RestController::dispatch('example', new WP_REST_Request(['id' => $variablesId]));
    check(!isset($inactiveVariables->data['project']['intro']) && !isset($inactiveVariables->data['project']['introComparison']), 'public inactive view excludes variable expressions in ' . $presentation['labMode']);
}
$variablesStatement->execute([$variablesJson, $variablesId]);
$variableFaultProject = [...$variableProject, 'intro' => ['example' => 'flow', 'expression' => 'a/a', 'variables' => ['a' => 0, 'unused' => 2], 'cursor' => 4], 'introComparison' => ['expressions' => ['a/a', 'a+1+2'], 'variables' => ['a' => 0, 'unused' => 2], 'cursor' => 13, 'selected' => 'left']];
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00' WHERE id=" . $variablesId);
$variableFaultSaved = RestController::dispatch('save', new WP_REST_Request(['id' => $variablesId], ['revision' => 2, 'project' => $variableFaultProject]));
check($variableFaultSaved->data['revision'] === 3 && $variableFaultSaved->data['project']->intro->cursor === 4 && $variableFaultSaved->data['project']->introComparison->cursor === 13, 'REST clamps repeated-variable division fault to its unique-input compute stage');
$variableFaultPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $variablesId], ['published' => true, 'revision' => 3]));
$variableFaultPublic = RestController::dispatch('example', new WP_REST_Request(['id' => $variablesId]));
check($variableFaultPublished->data['revision'] === 4 && $variableFaultPublic->data['project']['intro']['cursor'] === 0 && $variableFaultPublic->data['project']['introComparison']['cursor'] === 0 && $variableFaultPublic->data['project']['intro']['variables']->a === 0 && $variableFaultPublic->data['project']['introComparison']['variables']->unused === 2, 'public variable-fault settings preserve shared zero and unused bindings while restarting');
$store->delete(11, $variablesId, 4); $GLOBALS['actor'] = 7; $GLOBALS['teacher'] = false;
check($store->list(11) === [] && $store->list(12) === [] && count($store->list(7)) === 1, 'variable fixture cleanup preserves all original permission and quota checks');
$missingTargetProject = [...$project, 'intro' => ['example' => 'flow', 'expression' => 'a=7', 'variables' => ['b' => 4], 'cursor' => 0]];
$missingTargetError = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '22222222-1111-4111-8111-111111111111', 'project' => $missingTargetProject]));
check($missingTargetError->data['status'] === 400 && str_contains($missingTargetError->message, '초기값') && count($store->list(7)) === 1, 'REST requires a predeclared assignment destination even when the RHS does not read it');
$GLOBALS['actor'] = 13;
$assignmentSaved = RestController::dispatch('save', new WP_REST_Request([], ['clientId' => '77777777-7777-4777-8777-777777777777', 'project' => $assignmentProject]));
$assignmentId = $assignmentSaved->data['id'];
check($assignmentSaved->data['project']->intro->expression === 'a=a+1' && $assignmentSaved->data['project']->intro->variables->a === 2 && $assignmentSaved->data['project']->introComparison->variables->a === 2 && count((array) $assignmentSaved->data['project']->intro) === 4, 'REST saves assignment source and unchanged initial bindings without runtime destination metadata');
check(Projects::response($store->read(13, $assignmentId))['project']->intro->cursor === 8, 'completed assignment restores its true cursor from source and initial state');
$GLOBALS['teacher'] = true;
$assignmentPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $assignmentId], ['published' => true, 'revision' => 1]));
$assignmentExample = RestController::dispatch('example', new WP_REST_Request(['id' => $assignmentId]));
check($assignmentPublished->data['revision'] === 2 && $assignmentExample->data['project']['intro']['expression'] === 'a=a+1' && $assignmentExample->data['project']['intro']['variables']->a === 2 && $assignmentExample->data['project']['intro']['cursor'] === 0 && $assignmentExample->data['project']['introComparison']['cursor'] === 0, 'public assignment restarts with a=2 rather than persisting the execution result a=3');
check(ProjectValidator::validate(json_decode(wp_json_encode($assignmentExample->data['project']), true, 64, JSON_THROW_ON_ERROR))['introComparison']['selected'] === 'left', 'published assignment comparison revalidates and preserves selection');
$copyProject = [...$assignmentProject, 'intro' => [...$assignmentProject['intro'], 'expression' => 'a=a', 'cursor' => 6], 'introComparison' => [...$assignmentSettings, 'expressions' => ['a=7', 'a=a'], 'cursor' => 7, 'selected' => 'right']];
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00' WHERE id=" . $assignmentId);
$copySaved = RestController::dispatch('save', new WP_REST_Request(['id' => $assignmentId], ['revision' => 2, 'project' => $copyProject]));
check($copySaved->data['revision'] === 3 && $copySaved->data['project']->intro->cursor === 6 && $copySaved->data['project']->introComparison->cursor === 7 && $copySaved->data['project']->intro->variables->a === 2, 'REST clamps a no-arithmetic self-copy to six stages while literal assignment reaches seven');
$copyPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $assignmentId], ['published' => true, 'revision' => 3]));
$copyExample = RestController::dispatch('example', new WP_REST_Request(['id' => $assignmentId]));
check($copyPublished->data['revision'] === 4 && $copyExample->data['project']['intro']['expression'] === 'a=a' && $copyExample->data['project']['introComparison']['expressions'] === ['a=7', 'a=a'] && $copyExample->data['project']['introComparison']['selected'] === 'right' && $copyExample->data['project']['introComparison']['cursor'] === 0, 'public copy assignments preserve independent sources and restart without fabricated arithmetic');
$assignmentFaultProject = [...$assignmentProject, 'intro' => [...$assignmentProject['intro'], 'expression' => 'a=a/0', 'cursor' => 5], 'introComparison' => [...$assignmentSettings, 'expressions' => ['a=a/0', 'a=a+1'], 'cursor' => 8]];
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00' WHERE id=" . $assignmentId);
$assignmentFaultSaved = RestController::dispatch('save', new WP_REST_Request(['id' => $assignmentId], ['revision' => 4, 'project' => $assignmentFaultProject]));
check($assignmentFaultSaved->data['revision'] === 5 && $assignmentFaultSaved->data['project']->intro->cursor === 5 && $assignmentFaultSaved->data['project']->introComparison->cursor === 8 && $assignmentFaultSaved->data['project']->intro->variables->a === 2, 'assignment fault cursor and initial target survive alongside a peer that finishes normally');
$assignmentFaultPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $assignmentId], ['published' => true, 'revision' => 5]));
$assignmentFaultExample = RestController::dispatch('example', new WP_REST_Request(['id' => $assignmentId]));
check($assignmentFaultPublished->data['revision'] === 6 && $assignmentFaultExample->data['project']['intro']['cursor'] === 0 && $assignmentFaultExample->data['project']['introComparison']['cursor'] === 0 && $assignmentFaultExample->data['project']['intro']['variables']->a === 2, 'public faulting assignment preserves the old target setting and starts before the failed compute');
$sequentialSettings = ['expressions' => ['a=a+1; b=a*2', 'b=a*2; a=a+1'], 'variables' => ['a' => 2, 'b' => 0], 'cursor' => 14, 'selected' => 'left'];
$sequentialProject = [...$assignmentProject, 'intro' => ['example' => 'flow', 'expression' => $sequentialSettings['expressions'][0], 'variables' => $sequentialSettings['variables'], 'cursor' => 14], 'introComparison' => $sequentialSettings];
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00' WHERE id=" . $assignmentId);
$sequentialSaved = RestController::dispatch('save', new WP_REST_Request(['id' => $assignmentId], ['revision' => 6, 'project' => $sequentialProject]));
check($sequentialSaved->data['revision'] === 7 && $sequentialSaved->data['project']->intro->expression === 'a=a+1; b=a*2' && $sequentialSaved->data['project']->intro->variables->a === 2 && $sequentialSaved->data['project']->intro->variables->b === 0, 'REST saves sequential source, final cursor and unchanged initial RAM bindings');
check(Projects::response($store->read(13, $assignmentId))['project']->introComparison->cursor === 14, 'sequential comparison restores the shared cursor without runtime RAM metadata');
$sequentialPublished = RestController::dispatch('publish', new WP_REST_Request(['id' => $assignmentId], ['published' => true, 'revision' => 7]));
$sequentialExample = RestController::dispatch('example', new WP_REST_Request(['id' => $assignmentId]));
check($sequentialPublished->data['revision'] === 8 && $sequentialExample->data['project']['intro']['expression'] === 'a=a+1; b=a*2' && $sequentialExample->data['project']['intro']['cursor'] === 0 && $sequentialExample->data['project']['introComparison']['cursor'] === 0 && $sequentialExample->data['project']['introComparison']['expressions'] === $sequentialSettings['expressions'], 'public sequential comparison preserves source order and restarts both programs at zero');
check(ProjectValidator::validate(json_decode(wp_json_encode($sequentialExample->data['project']), true, 64, JSON_THROW_ON_ERROR))['intro']['variables'] === ['a' => 2, 'b' => 0], 'public sequential source revalidates from the initial map rather than earlier writes');
$sequentialFaultProject = [...$sequentialProject, 'intro' => [...$sequentialProject['intro'], 'expression' => 'a=a+1; b=a/0', 'cursor' => 11], 'introComparison' => [...$sequentialSettings, 'expressions' => ['a=a+1; b=a/0', 'a=a+1; b=a*2']]];
check(ProjectValidator::validate($sequentialFaultProject) === $sequentialFaultProject, 'failed later statement clamps only its program while the independent peer finishes');
rejects(fn () => ProjectValidator::validate([...$sequentialFaultProject, 'intro' => [...$sequentialFaultProject['intro'], 'cursor' => 12]]), 'saved cursor cannot pass the later sequential fault', null, InvalidArgumentException::class);
$store->delete(13, $assignmentId, 8); $GLOBALS['actor'] = 7; $GLOBALS['teacher'] = false;
check($store->list(13) === [] && count($store->list(7)) === 1, 'assignment fixture cleanup preserves the original owner quota and permission regressions');

$listComparison = ['expressions' => ['a=a+1; if(a>2){values.insert(1,a); b=values[1]*2;}else{b=values[99];}; values.pop(0)', 'values.append(a)'], 'variables' => ['a'=>2, 'b'=>0, 'values'=>[2,4,6]], 'cursor'=>50, 'selected'=>'left'];
$listProject = [...$assignmentProject, 'intro'=>['example'=>'flow', 'expression'=>$listComparison['expressions'][0], 'variables'=>$listComparison['variables'], 'cursor'=>50], 'introComparison'=>$listComparison];
check(ProjectValidator::validate($listProject) === $listProject, 'condition, insertion, current-index read and deletion form a reloadable path-dependent comparison');
$emptyListProject = [...$listProject, 'intro'=>['example'=>'flow','expression'=>'if(values.length>0){values.pop();}','variables'=>['values'=>[]],'cursor'=>6]];
unset($emptyListProject['introComparison']);
$emptyListEncoded = json_decode(ProjectValidator::encode(ProjectValidator::validate($emptyListProject)), false, 64, JSON_THROW_ON_ERROR);
check($emptyListEncoded->intro->variables instanceof stdClass && is_array($emptyListEncoded->intro->variables->values) && $emptyListEncoded->intro->variables->values === [], 'empty list remains a JSON array inside the variables object');
foreach (['intro','introComparison'] as $section) {
    $nativeList = json_decode(ProjectValidator::encode($listProject), false, 64, JSON_THROW_ON_ERROR);
    $nativeList->{$section}->variables->values = (object) [2,4,6];
    $listBody = json_encode(['clientId'=>'88888888-8888-4888-8888-888888888888','project'=>$nativeList], JSON_THROW_ON_ERROR);
    check(RestController::dispatch('save', new WP_REST_Request([], ['clientId'=>'88888888-8888-4888-8888-888888888888','project'=>$listProject], 'test-nonce', $listBody))->data['status'] === 400, 'REST rejects numeric-key JSON objects masquerading as list arrays in '.$section);
    $nativeList->{$section}->variables->values = [[2]];
    $listBody = json_encode(['clientId'=>'88888888-8888-4888-8888-888888888888','project'=>$nativeList], JSON_THROW_ON_ERROR);
    check(RestController::dispatch('save', new WP_REST_Request([], ['clientId'=>'88888888-8888-4888-8888-888888888888','project'=>$listProject], 'test-nonce', $listBody))->data['status'] === 400, 'REST rejects nested list arrays in '.$section);
}
$GLOBALS['actor'] = 15;
$listSaved = RestController::dispatch('save', new WP_REST_Request([], ['clientId'=>'88888888-8888-4888-8888-888888888888','project'=>$listProject]));
$listId = $listSaved->data['id'];
check($listSaved->data['project']->intro->cursor === 50 && $listSaved->data['project']->intro->variables->values === [2,4,6] && $listSaved->data['project']->intro->variables->a === 2, 'REST saves condition and mutation source with initial arrays rather than live shifted RAM');
check(Projects::response($store->read(15,$listId))['project']->introComparison->cursor === 50, 'conditional mutation project restores its actual selected end and shared comparison cursor');
$GLOBALS['teacher'] = true;
$listPublished = RestController::dispatch('publish', new WP_REST_Request(['id'=>$listId], ['published'=>true,'revision'=>1]));
$listExample = RestController::dispatch('example', new WP_REST_Request(['id'=>$listId]));
check($listPublished->data['revision'] === 2 && $listExample->data['project']['intro']['cursor'] === 0 && $listExample->data['project']['introComparison']['cursor'] === 0 && $listExample->data['project']['intro']['variables']->values === [2,4,6] && $listExample->data['project']['introComparison']['expressions'] === $listComparison['expressions'], 'public conditional list programs preserve arrays and both sources while restarting both cursors');
check(ProjectValidator::validate(json_decode(wp_json_encode($listExample->data['project']),true,64,JSON_THROW_ON_ERROR))['intro']['cursor'] === 0, 'public list program revalidates all branches from the preserved initial map');
$shortListProject = [...$listProject, 'intro'=>[...$listProject['intro'],'expression'=>'values.append(a)','cursor'=>12], 'introComparison'=>[...$listComparison,'selected'=>'right']];
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00' WHERE id=".$listId);
$shortListSaved = RestController::dispatch('save',new WP_REST_Request(['id'=>$listId],['revision'=>2,'project'=>$shortListProject]));
check($shortListSaved->data['revision'] === 3 && $shortListSaved->data['project']->intro->cursor === 12 && $shortListSaved->data['project']->introComparison->cursor === 50, 'short mutation comparison clamps independently at its own end');
$store->delete(15,$listId,3); $GLOBALS['actor']=7; $GLOBALS['teacher']=false;
check($store->list(15) === [] && count($store->list(7)) === 1, 'conditional-list fixture cleanup preserves original permissions and quota fixtures');

$whileSource='while(i<values.length){sum=sum+values[i];i=i+1;}';
$shortWhileSource='while(i<2){sum=sum+values[i];i=i+1;}';
$whileVariables=['values'=>[2,4,6],'i'=>0,'sum'=>0];
$whileComparison=['expressions'=>[$whileSource,$shortWhileSource],'variables'=>$whileVariables,'cursor'=>32,'selected'=>'left'];
$whileProject=[...$listProject,'intro'=>['example'=>'flow','expression'=>$whileSource,'variables'=>$whileVariables,'cursor'=>32],'introComparison'=>$whileComparison];
check(ProjectValidator::validate($whileProject) === $whileProject,'while comparison accepts a shared midpoint cursor from source and initial list');
$completedWhileProject=[...$whileProject,'intro'=>[...$whileProject['intro'],'expression'=>$shortWhileSource,'cursor'=>44],'introComparison'=>[...$whileComparison,'cursor'=>58,'selected'=>'right']];
check(ProjectValidator::validate($completedWhileProject) === $completedWhileProject,'while comparison clamps its shorter selected program at 44 while its peer reaches 58');
$limitedWhileProject=[...$whileProject,'intro'=>[...$whileProject['intro'],'expression'=>'while(i<3){}','cursor'=>647],'introComparison'=>[...$whileComparison,'expressions'=>['while(i<3){}',$whileSource],'cursor'=>647]];
check(ProjectValidator::validate($limitedWhileProject) === $limitedWhileProject,'a LOOP_LIMIT endpoint remains a loadable program beside a completed peer');
rejects(fn()=>ProjectValidator::validate([...$whileProject,'intro'=>[...$whileProject['intro'],'loops'=>['entries'=>3]]]),'loop runtime metadata is regenerated and cannot enter the saved DTO',null,InvalidArgumentException::class);
$GLOBALS['actor']=17;
$whileSaved=RestController::dispatch('save',new WP_REST_Request([],['clientId'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa','project'=>$whileProject]));
$whileId=$whileSaved->data['id'];
check($whileSaved->data['project']->intro->cursor === 32 && $whileSaved->data['project']->intro->variables->sum === 0 && $whileSaved->data['project']->intro->variables->i === 0 && $whileSaved->data['project']->intro->variables->values === [2,4,6],'REST stores a mid-loop cursor while preserving all initial values');
check(Projects::response($store->read(17,$whileId))['project']->introComparison->cursor === 32,'saved while comparison restores its shared cursor without loop runtime state');
$GLOBALS['teacher']=true;
$whilePublished=RestController::dispatch('publish',new WP_REST_Request(['id'=>$whileId],['published'=>true,'revision'=>1]));
$whileExample=RestController::dispatch('example',new WP_REST_Request(['id'=>$whileId]));
check($whilePublished->data['revision'] === 2 && $whileExample->data['project']['intro']['cursor'] === 0 && $whileExample->data['project']['introComparison']['cursor'] === 0 && $whileExample->data['project']['introComparison']['expressions'] === [$whileSource,$shortWhileSource] && $whileExample->data['project']['intro']['variables']->sum === 0,'public while examples preserve both sources and initial map and restart at zero');
check(ProjectValidator::validate(json_decode(wp_json_encode($whileExample->data['project']),true,64,JSON_THROW_ON_ERROR))['intro']['expression'] === $whileSource,'public while comparison revalidates from the original list and scalar state');
$store->delete(17,$whileId,2);$GLOBALS['actor']=7;$GLOBALS['teacher']=false;
check($store->list(17) === [] && count($store->list(7)) === 1,'while fixture cleanup preserves the original permission and quota fixtures');

$functionSource='function total(items){let acc=0;let j=0;for(j=0;j<items.length;j=j+1){acc=acc+items[j];}return acc;}sum=total(values);';
$forSource='for(i=0;i<values.length;i=i+1){sum=sum+values[i];}';
$functionVariables=['values'=>[2,4,6],'i'=>0,'sum'=>0];
$functionComparison=['expressions'=>[$functionSource,$forSource],'variables'=>$functionVariables,'cursor'=>47,'selected'=>'left'];
$functionProject=[...$whileProject,'intro'=>['example'=>'flow','expression'=>$functionSource,'variables'=>$functionVariables,'cursor'=>47],'introComparison'=>$functionComparison];
check(ProjectValidator::validate($functionProject)===$functionProject,'function-frame checkpoint source and independent for comparison share cursor 47');
$finishedFunctionProject=[...$functionProject,'intro'=>[...$functionProject['intro'],'expression'=>$forSource,'cursor'=>62],'introComparison'=>[...$functionComparison,'cursor'=>80,'selected'=>'right']];
check(ProjectValidator::validate($finishedFunctionProject)===$finishedFunctionProject,'for comparison clamps at 62 while the function program reaches 80');
rejects(fn()=>ProjectValidator::validate([...$functionProject,'intro'=>[...$functionProject['intro'],'callStack'=>[]]]),'call frames and locals are rebuilt rather than trusted in the saved DTO',null,InvalidArgumentException::class);
$GLOBALS['actor']=19;
$functionSaved=RestController::dispatch('save',new WP_REST_Request([],['clientId'=>'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb','project'=>$functionProject]));
$functionId=$functionSaved->data['id'];
check($functionSaved->data['project']->intro->cursor===47&&$functionSaved->data['project']->intro->expression===$functionSource&&$functionSaved->data['project']->intro->variables->sum===0,'REST stores source, initial values and a cursor inside an active function frame');
check(Projects::response($store->read(19,$functionId))['project']->introComparison->cursor===47,'function comparison restores its midpoint without persisting stack pointers or locals');
$GLOBALS['teacher']=true;
$functionPublished=RestController::dispatch('publish',new WP_REST_Request(['id'=>$functionId],['published'=>true,'revision'=>1]));
$functionExample=RestController::dispatch('example',new WP_REST_Request(['id'=>$functionId]));
check($functionPublished->data['revision']===2&&$functionExample->data['project']['intro']['cursor']===0&&$functionExample->data['project']['introComparison']['cursor']===0&&$functionExample->data['project']['introComparison']['expressions']===[$functionSource,$forSource]&&$functionExample->data['project']['intro']['variables']->values===[2,4,6],'public function examples preserve both programs and initial list while restarting at zero');
check(ProjectValidator::validate(json_decode(wp_json_encode($functionExample->data['project']),true,64,JSON_THROW_ON_ERROR))['intro']['expression']===$functionSource,'public functions revalidate declarations, lexical names, types and dynamic execution');
$store->delete(19,$functionId,2);$GLOBALS['actor']=7;$GLOBALS['teacher']=false;
check($store->list(19)===[]&&count($store->list(7))===1,'function fixture cleanup preserves the original authorization and quota fixtures');
$badHardware = $project; $badHardware['hardware']['engine'] = 'unsupported'; rejects(fn () => ProjectValidator::validate($badHardware), 'unsupported hardware execution format rejected');
$badHardware = $project; $badHardware['hardware']['state']['ram'] = [0]; rejects(fn () => ProjectValidator::validate($badHardware), 'malformed hardware RAM checkpoint rejected');
rejects(fn () => ProjectValidator::validate([...$project, 'engine' => OJ_OS_LAB_VERSION]), 'plugin release number is not accepted as an execution format');
$bad = $project; $bad['checkpoint']['state']['version'] = '2.0.0'; rejects(fn () => ProjectValidator::validate($bad), 'unsupported checkpoint engine rejected even with a supported project engine');
$bad = $project; $bad['definition']['processes'][0]['code'] = [['op' => 'eval']]; rejects(fn () => ProjectValidator::validate($bad), 'unsupported program rejected');
$bad = $project; $bad['definition']['processes'] = array_fill(0, 33, ['code' => []]); rejects(fn () => ProjectValidator::validate($bad), 'process limit enforced');
$bad = $project; $bad['definition']['files'] = [['path' => '/tmp/big', 'content' => str_repeat('x', 65537)]]; rejects(fn () => ProjectValidator::validate($bad), 'virtual file size enforced');
check(RestController::dispatch('publish', new WP_REST_Request(['id' => $saved['id']], ['published' => true, 'revision' => 2]))->data['status'] === 403, 'learner cannot publish examples');
$GLOBALS['teacher'] = true;
$published = RestController::dispatch('publish', new WP_REST_Request(['id' => $saved['id']], ['published' => true, 'revision' => 2])); check($published->data['revision'] === 3, 'teacher publishes owned current version');
$examples = RestController::dispatch('examples', new WP_REST_Request()); check(count($examples->data['examples']) === 1, 'published example listed');
$example = RestController::dispatch('example', new WP_REST_Request(['id' => $saved['id']]));
check(!isset($example->data['project']['checkpoint']) && !isset($example->data['project']['inputs']), 'public examples exclude execution checkpoint and input history');
check($example->data['project']['intro'] === ['example' => 'flow', 'cursor' => 0, 'values' => $flowValues, 'operations' => $flowOperations] && $example->data['project']['presentation']['mode'] === 'intro' && !isset($example->data['project']['presentation']['theme']), 'published custom flow retains input values and operations, starts at stage zero and excludes personal presentation settings');
check($store->read(7, $saved['id'])['project_json'] === ProjectValidator::encode($changed), 'publishing does not reset the owner learning cursor or theme');
$publishedJson = $store->read(7, $saved['id'])['project_json'];
$legacyJson = ProjectValidator::encode([...$changed, 'intro' => ['example' => 'flow', 'cursor' => 13]]);
$legacyStatement = $GLOBALS['wpdb']->pdo->prepare('UPDATE test_oj_os_lab_projects SET project_json=? WHERE id=?');
$legacyStatement->execute([$legacyJson, $saved['id']]);
$legacyExample = RestController::dispatch('example', new WP_REST_Request(['id' => $saved['id']]));
check($legacyExample->data['project']['intro'] === ['example' => 'flow', 'cursor' => 0], 'published legacy flow omits values so the model can supply its defaults');
$faultSettings = ['example' => 'flow', 'cursor' => 6, 'values' => [8, 0, 0], 'operations' => ['divide', 'divide']];
$faultProject = ProjectValidator::validate([...$changed, 'intro' => $faultSettings]);
$legacyStatement->execute([ProjectValidator::encode($faultProject), $saved['id']]);
$faultExample = RestController::dispatch('example', new WP_REST_Request(['id' => $saved['id']]));
check($faultExample->data['project']['intro'] === [...$faultSettings, 'cursor' => 0] && ProjectValidator::validate(json_decode(wp_json_encode($faultExample->data['project']), true, 64, JSON_THROW_ON_ERROR))['intro']['cursor'] === 0, 'published zero-divisor settings retain both operations and inputs while restarting before the fault');
$legacyStatement->execute([$publishedJson, $saved['id']]);
check(($example->data['project']['hardware']['engine'] ?? '') === 'hardware-1' && isset($example->data['project']['hardware']['options']) && !isset($example->data['project']['hardware']['state']) && !isset($example->data['project']['hardware']['commands']), 'published hardware shares only the initial program and configuration');
check($example->data['project']['engine'] === '1.0.0-rc.1' && ProjectValidator::validate(json_decode(wp_json_encode($example->data['project']), true, 64, JSON_THROW_ON_ERROR))['engine'] === '1.0.0-rc.1', 'public examples retain a supported execution format across UI releases');
$GLOBALS['actor'] = 8; check(RestController::dispatch('publish', new WP_REST_Request(['id' => $saved['id']], ['published' => true, 'revision' => 3]))->data['status'] === 404, 'teacher cannot publish another owner project'); $GLOBALS['actor'] = 7;
$GLOBALS['wpdb']->pdo->exec("UPDATE test_oj_os_lab_projects SET updated_at='2020-01-01 00:00:00'"); $changed['title'] = '비공개 수정'; $saved = $store->save(7, $saved['id'], ['project' => $changed, 'revision' => 3]);
check((int) $store->read(7, $saved['id'])['published'] === 0, 'editing a published example makes new revision private');
for ($i = 2; $i <= 20; $i++) { $store->save(7, 0, ['clientId' => sprintf('%08d-1111-4111-8111-111111111111', $i), 'project' => $project]); }
rejects(fn () => $store->save(7, 0, ['clientId' => '99999999-1111-4111-8111-111111111111', 'project' => $project]), 'owner quota enforced', 429);
check(count($store->list(7)) === 20 && $store->list(8) === [], 'lists remain owner scoped');
$response = RestController::dispatch('read', new WP_REST_Request(['id' => $saved['id']])); check($response->headers['Cache-Control'] === 'private, no-store', 'private response not cacheable');
$store->erase(7); check($store->list(7) === [], 'privacy erase removes own records');
// D-013: site policy changes are recorded through the Addon API 1.14 school gateway; older platforms skip it.
$GLOBALS['actor'] = 7;
check(Plugin::schools() === null, 'older platform runtime has no school gateway');
Plugin::recordSiteChanges(['project_limit' => 20], ['project_limit' => 30], ['project_limit' => '프로젝트 수']);
require_once __DIR__ . '/fixtures/school-gateway.php';
$schools = new FakeSchoolGateway(); $previousRuntime = Plugin::$runtime;
Plugin::$runtime = new class($previousRuntime, $schools) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonRuntimeContextV1 $inner, private Api\AddonSchoolGatewayV1 $gateway) {}
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { return $this->inner->snapshot(); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException(); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
    public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
};
$policy = \OjOsLab\Support\Settings::policy();
check($policy === ['retention_days' => 0, 'project_limit' => 20, 'project_bytes' => 2097152, 'delete_on_uninstall' => false], 'site policy snapshot reads the stored options');
Plugin::recordSiteChanges($policy, ['project_limit' => 30] + $policy, ['retention_days' => '보관 일수', 'project_limit' => '프로젝트 수', 'project_bytes' => '최대 바이트', 'delete_on_uninstall' => '삭제 시 데이터 삭제']);
check(count($schools->siteChanges) === 1 && $schools->siteChanges[0]['key'] === 'project_limit' && $schools->siteChanges[0]['before'] === 20 && $schools->siteChanges[0]['after'] === 30, 'changed site policy is recorded once, unchanged values are not');
Plugin::$runtime = $previousRuntime;
// Regression: the installer records schema '2'; privacy erase and site health must use the same value.
$eraseRow = ['user_id' => 31, 'client_id' => '31313131-3131-4131-8131-313131313131', 'title' => 'erase', 'project_json' => '{}', 'project_hash' => str_repeat('0', 64), 'revision' => 1, 'updated_at' => '2026-12-07 00:00:00'];
$GLOBALS['wpdb']->insert($GLOBALS['wpdb']->prefix . 'oj_os_lab_projects', $eraseRow, []);
check(\OjOsLab\Storage\Installer::ready() && \OjOsLab\Support\Settings::health()['status'] === 'good', 'site health accepts the schema value the installer records');
$erased = \OjOsLab\Support\Privacy::erase('erase@example.test');
check($erased['items_removed'] === true && $store->list(31) === [], 'privacy eraser deletes server projects and reports the removal');
check(\OjOsLab\Support\Privacy::erase('erase@example.test')['items_removed'] === false && \OjOsLab\Support\Privacy::erase('nobody@example.test')['items_removed'] === false, 'privacy eraser reports nothing removed when no rows exist');
$GLOBALS['wpdb']->insert($GLOBALS['wpdb']->prefix . 'oj_os_lab_projects', $eraseRow, []); $GLOBALS['schemaOption'] = '';
check(\OjOsLab\Support\Settings::health()['status'] === 'critical' && \OjOsLab\Support\Privacy::deleteUser(31) === 0 && count($store->list(31)) === 1, 'uninstalled storage is reported and left untouched');
unset($GLOBALS['schemaOption']); check(\OjOsLab\Support\Privacy::deleteUser(31) === 1 && $store->list(31) === [], 'account deletion hook removes the user projects');
echo 'OS backend checks: ' . $checks . PHP_EOL;
