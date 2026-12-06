<?php
declare(strict_types=1);

// Real native SQL/domain/REST/Roster and actual public SDK DTOs. No live WordPress or external AI.
$essayFixtureRoot = dirname(__DIR__, 3);
spl_autoload_register(static function (string $class) use ($essayFixtureRoot): void {
    $prefix = 'CodingPanda\\OjPlatform\\';
    if (!str_starts_with($class, $prefix)) { return; }
    $tail = str_replace('\\', '/', substr($class, strlen($prefix)));
    $path = $essayFixtureRoot . '/oj-integration-rebuild/oj-platform/' . (str_starts_with($tail, 'Modules/') ? lcfirst(substr($tail, 0, 7)) . substr($tail, 7) : 'src/' . $tail) . '.php';
    if (is_file($path)) { require_once $path; }
});
$essayStoreSource = $essayFixtureRoot . '/oj-essay-interview/tests/store.php';
$fixtureCode = file_get_contents($essayStoreSource);
if (!is_string($fixtureCode)) { throw new RuntimeException('Missing official SQLite fixture'); }
$fixtureCode = preg_replace('~    /\*\* Platform rosters:.*?\r?\n    }\r?\n}\r?\n\r?\nnamespace \{~s', "}\n\nnamespace {", $fixtureCode, 1, $removedRosterCount);
if ($removedRosterCount !== 1) { throw new RuntimeException('Official Roster fixture boundary changed'); }
$fixtureCode = str_replace('__DIR__', var_export(dirname($essayStoreSource), true), $fixtureCode);
$essayGeneratedDirectory = $essayFixtureRoot . '/_notes/tmp/essay-actual-roster-' . getmypid();
if (!is_dir($essayGeneratedDirectory) && !mkdir($essayGeneratedDirectory, 0777, true)) { throw new RuntimeException('Cannot create isolated fixture directory'); }
$essayGeneratedStore = $essayGeneratedDirectory . '/store-fixture.php';
file_put_contents($essayGeneratedStore, $fixtureCode);
if (!defined('OJEI_STORE_FIXTURE_ONLY')) { define('OJEI_STORE_FIXTURE_ONLY', true); }
require $essayGeneratedStore;
require_once $essayFixtureRoot . '/oj-essay-interview/src/Roster.php';
require_once $essayFixtureRoot . '/oj-essay-interview/src/Rest.php';
$wpdb->db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
$GLOBALS['essayFixtureGroups'] = ['group:31' => [6,7,8]];
$GLOBALS['essayFixtureRosterDown'] = false;
$GLOBALS['actor'] = 1;
$GLOBALS['admin'] = true;

final class EssayActualRosterGatewayFixture implements \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterGatewayV1
{
    public array $calls = [];
    public function listTeachingContexts(\CodingPanda\OjPlatform\AddonApi\V1\AddonTeachingContextQueryV1 $query): \CodingPanda\OjPlatform\AddonApi\V1\AddonContextPageV1
    {
        $this->calls[] = ['listTeachingContexts', $query->actorUserId()];
        $items = [];
        if ($query->actorUserId() === 1) {
            foreach ($GLOBALS['essayFixtureGroups'] as $id => $members) {
                $items[] = new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextSummaryV1('group', $id, '합성 검증 그룹', 'active', 'ctx-r1');
            }
        }
        return new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextPageV1(true, $items, '', null);
    }
    public function authorize(\CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1 $request): \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessDecisionV1
    {
        $this->calls[] = ['authorize', $request->actorUserId(), $request->contextId(), $request->learnerUserId()];
        $members = $GLOBALS['essayFixtureGroups'][$request->contextId()] ?? null;
        $assign = $request->actorUserId() === 1 && in_array($request->operation(), ['assign','report'], true);
        $participate = $request->operation() === 'participate' && $request->actorUserId() > 0
            && $request->learnerUserId() === $request->actorUserId();
        $allowed = ($assign || $participate) && $request->contextType() === 'group'
            && is_array($members) && ($request->learnerUserId() === null || in_array($request->learnerUserId(), $members, true))
            && ($request->expectedRevision() === null || $request->expectedRevision() === 'ctx-r1');
        $snapshot = $allowed ? new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotV1('group', $request->contextId(), '합成 검증 그룹', 'active', 'ctx-r1', $assign ? 'owner' : 'member') : null;
        return new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessDecisionV1($allowed, $allowed ? '' : 'addon_context_denied', $snapshot, 'essay-roster-test');
    }
    public function listAssignmentLearners(\CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterQueryV1 $query): \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentLearnerPageV1
    {
        $this->calls[] = ['listAssignmentLearners', $query->actorUserId(), $query->contextId()];
        if (!empty($GLOBALS['essayFixtureRosterDown'])) {
            return new \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentLearnerPageV1(false, [], '', null,
                new \CodingPanda\OjPlatform\AddonApi\V1\AddonApiProblemV1('addon_context_unavailable', '명단 조회 장애', 'essay-roster-test', true));
        }
        if ($query->actorUserId() !== 1 || !isset($GLOBALS['essayFixtureGroups'][$query->contextId()]) || $query->expectedContextRevision() !== 'ctx-r1') {
            return new \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentLearnerPageV1(false, [], '', null,
                new \CodingPanda\OjPlatform\AddonApi\V1\AddonApiProblemV1('addon_context_denied', '담당 범위가 아닙니다.', 'essay-roster-test', false));
        }
        $members = array_values($GLOBALS['essayFixtureGroups'][$query->contextId()]);
        $offset = $query->cursor() === '' ? 0 : (int) $query->cursor();
        $items = array_map(static fn (int $id) => new \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentLearnerV1($id, 'member-' . $id), array_slice($members, $offset, $query->limit()));
        $next = $offset + count($items);
        return new \CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentLearnerPageV1(true, $items, $next < count($members) ? (string) $next : '', 'roster-r1', null);
    }
    public function snapshot(\CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotRequestV1 $request): \CodingPanda\OjPlatform\AddonApi\V1\AddonContextSnapshotResultV1
    {
        throw new LogicException('Unexpected snapshot request in native assignment fixture');
    }
}
$GLOBALS['essayContextGateway'] = new EssayActualRosterGatewayFixture();
$GLOBALS['essayActualRosterFixture'] = [
    'realRoster' => (new ReflectionClass(\OJ\EssayInterview\Roster::class))->getFileName(),
    'sourceFixtureSha256' => hash_file('sha256', $essayStoreSource),
    'generatedFixtureSha256' => hash_file('sha256', $essayGeneratedStore),
    'stringifyFetches' => $wpdb->db->getAttribute(PDO::ATTR_STRINGIFY_FETCHES),
    'generatedPath' => $essayGeneratedStore,
    'limits' => ['Actual native SQL/domain/Rest/Roster and actual SDK DTOs; context gateway and session capabilities are explicit local fixtures.',
        'Existing SQLite fixture declares a minimal AddonRuntimeContextV1 shim and deterministic AI. No live WordPress, real school membership, kernel route dispatch or external AI.'],
];
