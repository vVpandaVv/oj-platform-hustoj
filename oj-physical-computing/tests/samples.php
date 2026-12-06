<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/SqliteWpdb.php';

use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeSnapshotV1;
use OjPhysicalComputing\Addon\RestController;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Samples\Catalog;
use OjPhysicalComputing\Storage\WpdbRepository;

verify(Catalog::mapping(null) === [] && Catalog::mapping('invalid') === [], 'Missing or corrupt sample option has no mappings');
$mapping = ['uno-sensor' => 29, 'microbit-sensor' => 17, 'microbit-timer' => 41, 'unregistered' => 7];
verify(Catalog::mapping($mapping) === ['microbit-sensor' => 17, 'uno-sensor' => 29, 'microbit-timer' => 41], 'Only the three registered keys survive, in stable catalogue order');
foreach ([0, -1, '17', 17.0, true, [], PHP_INT_MAX * 2.0] as $invalid) {
    verify(Catalog::mapping(['microbit-sensor' => $invalid]) === [], 'Corrupt stored sample IDs are never coerced into an exercise ID');
}
$published = ['id' => 17, 'status' => 'published', 'audience' => ['mode' => 'site'], 'board' => 'microbit'];
verify(Catalog::link(['key' => 'microbit-sensor', 'id' => 17], $published, ['uno-sensor' => 29]) === ['uno-sensor' => 29, 'microbit-sensor' => 17], 'Linking one sample preserves another registered sample');
verify(Catalog::link(['key' => 'microbit-timer', 'id' => 17], $published, null) === ['microbit-timer' => 17], 'A valid published microbit problem can be linked to the timer sample');
verify(Catalog::link(['key' => 'uno-sensor', 'id' => 29], array_replace($published, ['id' => 29, 'board' => 'arduino-uno']), []) === ['uno-sensor' => 29], 'Uno sample accepts only its genuine board type');
foreach ([['key' => 'other', 'id' => 17], ['key' => 'microbit-sensor', 'id' => '17'], ['key' => 'microbit-sensor', 'id' => 0], ['key' => 'microbit-sensor', 'id' => 18], ['key' => 'microbit-sensor', 'id' => 17, 'score' => 100]] as $input) {
    throws(fn () => Catalog::link($input, $published, []), InvalidArgumentException::class, 'Invalid sample request cannot change the mapping');
}
foreach ([['status' => 'draft'], ['audience' => ['mode' => 'groups']], ['audience' => ['mode' => 'classes']], ['audience' => []], ['board' => 'arduino-uno']] as $change) {
    throws(fn () => Catalog::link(['key' => 'microbit-sensor', 'id' => 17], array_replace($published, $change), []), InvalidArgumentException::class, 'Unpublished, restricted or wrong-board problem cannot become a microbit sample');
}
throws(fn () => Catalog::link(['key' => 'uno-sensor', 'id' => 17], $published, []), InvalidArgumentException::class, 'Microbit source cannot be linked as an Uno sample');

// Actual bounded SQL, with enough unrelated rows and invalid large JSON to expose accidental hydration.
$db = new SqliteWpdb(); $repository = new WpdbRepository($db);
$db->pdo->beginTransaction();
$insert = $db->pdo->prepare('INSERT INTO wp_oj_physical_computing_exercises (id,owner_id,title,status,revision,archived,data_json,created_at,updated_at,audience_mode,board) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
for ($id = 1; $id <= 12000; $id++) { $insert->execute([$id, 10, '관계없는 문제 ' . $id, 'published', 1, 0, '{invalid', '2026-11-20', '2026-11-20', 'site', 'microbit']); }
$db->pdo->commit();
$db->pdo->exec("UPDATE wp_oj_physical_computing_exercises SET title='Uno 샘플',board='arduino-uno' WHERE id=29");
$large = $db->pdo->prepare('UPDATE wp_oj_physical_computing_exercises SET data_json=? WHERE id=17'); $large->execute([str_repeat('X', 1024 * 1024)]);
$db->queries = []; $rows = $repository->publicSamples([17, 29, 41]);
verify(count($rows) === 3 && array_column($rows, 'id') === [17, 29, 41] && $rows[1]['board'] === 'arduino-uno', 'Sample query returns only the requested published metadata despite invalid large source JSON');
verify(count($db->queries) === 1 && preg_match('/SELECT id,title,board .*id IN \(17,29,41\).*LIMIT 3$/', $db->queries[0]) === 1, 'All catalogue samples use one query bounded to three primary-key candidates');
verify(!preg_match('/data_json|project_json|result_json|COUNT\(|OFFSET|JOIN/i', $db->queries[0]), 'Sample metadata query never loads source/tests, counts the catalogue or joins history');
$plan = implode('\n', array_column($db->pdo->query('EXPLAIN QUERY PLAN ' . $db->queries[0])->fetchAll(PDO::FETCH_ASSOC), 'detail'));
verify(str_contains($plan, 'SEARCH') && (str_contains($plan, 'INTEGER PRIMARY KEY') || str_contains($plan, 'id=?')) && !str_contains($plan, 'SCAN') && !str_contains($plan, 'TEMP B-TREE'), 'SQLite confirms indexed exact-ID lookup, not a table scan or sorting pass: ' . $plan);
$db->queries = []; verify($repository->publicSamples([]) === [] && $db->queries === [], 'Empty sample mapping performs no database query');
foreach ([[0], [-1], ['17'], [17.0], [true], [17, 17], [1, 2, 3, 4], ['id' => 17], [1 => 17]] as $invalid) {
    throws(fn () => $repository->publicSamples($invalid), InvalidArgumentException::class, 'Malformed or oversized sample ID list is rejected');
}
verify($db->queries === [], 'Invalid sample arguments never reach SQL');
$db->pdo->exec("UPDATE wp_oj_physical_computing_exercises SET archived=1 WHERE id=17");
$db->pdo->exec("UPDATE wp_oj_physical_computing_exercises SET status='draft' WHERE id=29");
$db->pdo->exec("UPDATE wp_oj_physical_computing_exercises SET audience_mode='groups' WHERE id=41");
verify($repository->publicSamples([17, 29, 41]) === [], 'Archived, draft and group-restricted samples disappear even if their registry mappings remain');
$db->pdo->exec("UPDATE wp_oj_physical_computing_exercises SET audience_mode='classes' WHERE id=41");
verify($repository->publicSamples([41]) === [], 'Legacy class-only publication cannot appear in the public sample catalogue');
$db->pdo->exec("UPDATE wp_oj_physical_computing_exercises SET archived=0 WHERE id=17");
$db->pdo->exec("UPDATE wp_oj_physical_computing_exercises SET status='published' WHERE id=29");
$db->queries = []; $listing = Catalog::listing($repository, ['microbit-timer' => 17, 'uno-sensor' => 29, 'microbit-sensor' => 17]);
verify(array_column($listing, 'key') === Catalog::KEYS && array_column($listing, 'id') === [17, 29, 17], 'Catalogue reconstructs stable key order independently of database row order');
verify(count($db->queries) === 1 && str_contains($db->queries[0], 'IN (17,29)'), 'Duplicate configured source IDs are deduplicated before the one bounded query');
$db->queries = []; verify(Catalog::listing($repository, false) === [] && $db->queries === [], 'Corrupt option causes an empty catalogue without database work');
$db->fail = 'SELECT id,title,board';
throws(fn () => $repository->publicSamples([17]), RuntimeException::class, 'Database failure cannot be misreported as a successful empty sample catalogue');
$db->fail = null;

// WordPress boundary uses production routes, capability checks and source loading, with SQLite records.
final class SampleRuntimeFixture implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1
{
    use \PcCompatiblePublicationRuntime;
    public function __construct(private readonly string $status = 'accepted') {}
    public function snapshot(): AddonRuntimeSnapshotV1 { return new AddonRuntimeSnapshotV1('oj-physical-computing', OJ_PHYSICAL_COMPUTING_VERSION, '>=2.17 <3.0.0', '2.17.1', '^1.16', '1.16.0', $this->status, $this->status === 'accepted' ? '' : 'addon_runtime_unavailable', 'samples-fixture', [], 'samples-correlation'); }
    public function contexts(): AddonContextGatewayV1 { throw new LogicException('Not used by sample catalogue.'); }
    public function aiTasks(): AddonAiTaskGatewayV1 { throw new LogicException('Not used by objective samples.'); }
}
Plugin::connect(new SampleRuntimeFixture());
$wpdb = new SqliteWpdb(); $records = new WpdbRepository($wpdb); $source = $records->saveExercise(fixtureExercise(), 10, null, 0);
$testOptions = []; $testRoutes = []; $testUserId = 20;
RestController::registerRoutes(); $routes = [];
foreach ($testRoutes as [$namespace, $route, $definition]) { if (in_array($route, ['/samples', '/admin/samples'], true)) { $routes[$route] = $definition; } }
verify(count($routes) === 2 && $routes['/samples']['methods'] === 'GET' && $routes['/admin/samples']['methods'] === 'POST', 'Public catalogue read and explicit admin-link mutation have distinct registered routes');
$request = new WP_REST_Request([], ['X-WP-Nonce' => 'valid-rest'], json_encode(['key' => 'microbit-sensor', 'id' => $source['id']], JSON_THROW_ON_ERROR));
$testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn') => true];
verify(($routes['/samples']['permission_callback'])($request) === true && ($routes['/admin/samples']['permission_callback'])($request) instanceof WP_Error, 'Learner can read samples but cannot invoke the teacher mutation route');
$read = RestController::samples($request);
verify($read instanceof WP_REST_Response && $read->data === ['items' => [], 'canManage' => false] && $read->headers['Cache-Control'] === 'private, no-store', 'Learner catalogue response never offers management and is not publicly cached');
$testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach') => true];
verify(($routes['/admin/samples']['permission_callback'])($request) === true, 'Teacher has general management-route access before the stricter sample-specific guard');
$wpdb->queries = []; $denied = RestController::saveSample($request);
verify($denied instanceof WP_Error && $denied->get_error_data()['status'] === 403 && !isset($testOptions[Catalog::OPTION]) && $wpdb->queries === [], 'Teacher without the operator capability cannot alter the sample registry or load its source');
$testCapabilities = [AddonCapabilityKeyV1::wordpress('oj_physical_computing_configure') => true];
verify(($routes['/admin/samples']['permission_callback'])(new WP_REST_Request([], ['X-WP-Nonce' => 'expired'])) instanceof WP_Error, 'Administrator mutation still requires a valid REST nonce');
$testUserId = 0;
verify(($routes['/samples']['permission_callback'])($request)->get_error_data()['status'] === 401, 'Anonymous catalogue access follows the logged-in practice permission boundary');
$testUserId = 20; Plugin::connect(new SampleRuntimeFixture('disabled'));
verify(($routes['/admin/samples']['permission_callback'])($request) instanceof WP_Error, 'Administrator cannot bypass a disabled addon runtime');
Plugin::connect(new SampleRuntimeFixture());
$saved = RestController::saveSample($request);
verify($saved instanceof WP_REST_Response && $saved->data === ['key' => 'microbit-sensor', 'id' => $source['id']] && $testOptions[Catalog::OPTION] === ['microbit-sensor' => $source['id']], 'Authorized administrator links a validated published source using the production callback');
verify(RestController::saveSample($request) instanceof WP_REST_Response, 'Relinking the same valid source is idempotent');
$read = RestController::samples($request);
verify($read->data['canManage'] === true && count($read->data['items']) === 1 && array_keys($read->data['items'][0]) === ['key', 'id', 'title', 'board'], 'Admin catalogue exposes management plus metadata only, without private tests or code');
$old = $testOptions[Catalog::OPTION];
foreach ([['key' => 'uno-sensor', 'id' => $source['id']], ['key' => 'microbit-sensor', 'id' => '1'], ['key' => 'microbit-sensor', 'id' => $source['id'], 'board' => 'microbit']] as $input) {
    $invalid = RestController::saveSample(new WP_REST_Request([], ['X-WP-Nonce' => 'valid-rest'], json_encode($input, JSON_THROW_ON_ERROR)));
    verify($invalid instanceof WP_Error && $invalid->get_error_data()['status'] === 400 && $testOptions[Catalog::OPTION] === $old, 'Wrong board and malformed admin requests leave prior sample links unchanged');
}
$records->archiveExercise($source['id'], $source['revision']);
verify(RestController::samples($request)->data['items'] === [], 'Previously linked sample disappears after its original problem is archived');
$archived = RestController::saveSample($request);
verify($archived instanceof WP_Error && $archived->get_error_data()['status'] === 403 && $testOptions[Catalog::OPTION] === $old, 'Archived source cannot be relinked through the actual teacher-source authorization boundary');
echo "Sample catalogue and authorization checks: {$testChecks}\n";
