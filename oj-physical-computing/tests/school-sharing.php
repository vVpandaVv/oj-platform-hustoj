<?php
declare(strict_types=1);
// D-013 phase 6b (Addon API 1.14): exercises as shared materials, sample links as a school default,
// runner settings in the change log, and the previous rules on older platforms.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fixtures/school-gateway.php';

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjPhysicalComputing\Application\Access;
use OjPhysicalComputing\Application\PracticeService;
use OjPhysicalComputing\Application\Repository;
use OjPhysicalComputing\Application\Runner;
use OjPhysicalComputing\Core\Plugin;
use OjPhysicalComputing\Samples\Catalog;
use OjPhysicalComputing\Support\ExerciseSharing;
use OjPhysicalComputing\Support\OperationError;
use OjPhysicalComputing\Support\Settings;

$GLOBALS['testOptions'] = []; $GLOBALS['testUserId'] = 0; $GLOBALS['testCapabilities'] = [];

final class SchoolActor implements Access
{
    public function __construct(public int $id, public bool $teacher = false, public bool $admin = false, public ?array $classes = []) {}
    public function actorId(): int { return $this->id; }
    public function requireTeacher(): void { if (!$this->teacher && !$this->admin) { throw new DomainException('권한 없음'); } }
    public function requireLearner(): void {}
    public function isAdmin(): bool { return $this->admin; }
    public function teachingGroups(string $cursor, int $limit): array { return ['available' => true, 'items' => [], 'nextCursor' => null]; }
    public function learnerGroupIds(): ?array { return []; }
    public function requireGroupManagement(array $groupIds): void {}
    public function requireGroupParticipation(array $groupIds): void { throw new OperationError('access_denied', 403, '그룹 참여 권한 없음'); }
    public function teachingClasses(string $cursor, int $limit): array { return ['available' => true, 'items' => [], 'nextCursor' => null]; }
    public function learnerClassIds(): ?array { return $this->classes; }
    public function requireClassManagement(array $classIds): void {}
    public function requireClassParticipation(array $classIds): void { if (array_intersect($classIds, $this->classes ?? []) === []) { throw new OperationError('access_denied', 403, '학급 참여 권한 없음'); } }
}
final class SchoolRecords implements Repository
{
    public array $records = [];
    private function summary(array $row): array { return array_intersect_key($row, array_flip(['id', 'ownerId', 'title', 'status', 'revision', 'updatedAt', 'audience'])); }
    public function exercises(?int $ownerId, bool $published, int $beforeId = 0, int $limit = 21): array
    {
        $rows = array_filter($this->records, static fn ($r) => ($ownerId === null || $r['ownerId'] === $ownerId) && (!$beforeId || $r['id'] < $beforeId));
        krsort($rows); return array_map([$this, 'summary'], array_slice(array_values($rows), 0, $limit));
    }
    public array $byIdCalls = [];
    public function exercisesByIds(array $ids): array
    {
        if (count($ids) > 51) { throw new LogicException('page bound'); }
        $this->byIdCalls[] = $ids;
        $rows = array_filter($this->records, static fn ($r) => in_array($r['id'], $ids, true));
        krsort($rows); return array_map([$this, 'summary'], array_values($rows));
    }
    public function learnerExercises(array $classIds, int $beforeId = 0, int $limit = 21, array $groupIds = []): array
    {
        $rows = array_filter($this->records, static fn ($r) => $r['status'] === 'published' && (!$beforeId || $r['id'] < $beforeId)
            && ($r['audience']['mode'] === 'site' || $r['audience']['mode'] === 'classes' && array_intersect($r['audience']['classIds'], $classIds) !== []));
        krsort($rows); return array_map([$this, 'summary'], array_slice(array_values($rows), 0, $limit));
    }
    public function exercise(int $id): ?array { return $this->records[$id] ?? null; }
    public function exerciseSummary(int $id): ?array { return isset($this->records[$id]) ? $this->summary($this->records[$id]) : null; }
    public function saveExercise(array $data, int $ownerId, ?int $id, int $revision): array
    {
        $id ??= max([0, ...array_keys($this->records)]) + 1;
        return $this->records[$id] = $data + ['id' => $id, 'ownerId' => $ownerId, 'revision' => $revision + 1, 'updatedAt' => '2026-11-25'];
    }
    public function archiveExercise(int $id, int $revision): void { unset($this->records[$id]); }
    public function project(int $exerciseId, int $userId): ?array { return null; }
    public function saveProject(int $exerciseId, int $userId, array $project, int $revision): array { throw new LogicException(); }
    public function saveAttempt(int $exerciseId, int $revision, int $userId, array $project, array $result): int { throw new LogicException(); }
    public function attempts(int $exerciseId, ?int $userId, int $beforeId = 0, int $limit = 21): array { return []; }
    public function attempt(int $exerciseId, int $attemptId, ?int $userId): ?array { return null; }
    public function withRunLease(int $userId, callable $operation): mixed { return $operation(); }
}
final class NoRunner implements Runner
{
    public function run(array $project, array $exercise): array { throw new LogicException(); }
    public function status(): array { return []; }
}

$records = new SchoolRecords();
$add = static function (int $id, int $owner, string $mode = 'site', array $classIds = []) use ($records): void {
    $records->records[$id] = fixtureExercise() + ['id' => $id, 'ownerId' => $owner, 'revision' => 1, 'updatedAt' => '2026-11-01'];
    $records->records[$id]['audience'] = ['mode' => $mode, 'classIds' => $classIds];
};
// Legacy exercises (before the upgrade): 1 site by teacher 11, 2 class-only by teacher 11, 3 site by teacher 12.
$add(1, 11); $add(2, 11, 'classes', [7]); $add(3, 12);
$ids = static fn (array $page): array => array_map(static fn ($r) => $r['id'], $page['items']);
$runner = new NoRunner();

// Older platform: the configure capability still manages everyone's exercises.
$admin = new PracticeService($records, new SchoolActor(99, true, true), $runner);
verify($ids($admin->teacherExercises()) === [3, 2, 1] && $admin->teacherExercise(3)['id'] === 3, 'old platform: configure capability lists and edits every exercise');
verify(Plugin::schools() === null && ExerciseSharing::current() === null, 'old platform: no school gateway');

// The school gateway (Addon API 1.14).
$schools = new FakeSchoolGateway();
$schools->members = [11 => [5], 12 => [5], 13 => [5], 20 => [6], 30 => [5], 31 => [6], 99 => [5]];
$schools->admins = [13 => [5]];
Plugin::connect(new class($schools) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException(); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException(); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
    public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
});
verify(Plugin::schools() === $schools, 'school gateway reached through the runtime');
$as = static function (int $user, bool $teacher = true, bool $admin = false, ?array $classes = []) use ($records, $runner): PracticeService {
    $GLOBALS['testUserId'] = $user;
    return new PracticeService($records, new SchoolActor($user, $teacher, $admin, $classes), $runner, ExerciseSharing::current());
};

// Configure capability no longer edits other teachers' exercises; its list is its own.
verify($ids($as(99, true, true)->teacherExercises()) === [], 'configure capability lists only its own exercises');
throws(fn () => $as(99, true, true)->teacherExercise(3), OperationError::class, 'configure capability cannot edit another teacher exercise');
verify($as(12)->teacherExercise(3)['id'] === 3 && $ids($as(11)->teacherExercises()) === [2, 1], 'legacy exercises: the owner edits and lists them');

// New exercise: registered with its creator as 학교 내부; ids from it on are registered.
$saved = $as(11)->saveExercise(reviewedExercise(fixtureExercise()));
$new = (int) $saved['id'];
verify($schools->sharedItem(ExerciseSharing::ITEM_TYPE, $new)?->scope() === 'school' && (int) get_option(ExerciseSharing::SINCE) === $new, 'new exercise registered as 학교 내부 and marks the registration boundary');
verify($as(12)->exercise($new)['id'] === $new, '학교 내부: a student or teacher of the same school opens it');
throws(fn () => $as(31, false)->exercise($new), OperationError::class, '학교 내부: another school cannot open it');
verify(!in_array($new, $ids($as(31, false)->exercises()), true) && in_array($new, $ids($as(30, false)->exercises()), true), 'learner list follows the scope');
verify(in_array(1, $ids($as(31, false)->exercises()), true) && in_array(3, $ids($as(31, false)->exercises()), true), 'legacy site exercises stay 사이트 공개');
verify(!in_array(2, $ids($as(31, false)->exercises()), true) && in_array(2, $ids($as(30, false, false, [7])->exercises()), true), 'legacy class audience still applies');
throws(fn () => $as(12)->teacherExercise($new), OperationError::class, 'a colleague cannot edit');
$schools->shared[ExerciseSharing::ITEM_TYPE][$new]['editors'][] = 12;
verify($as(12)->teacherExercise($new)['id'] === $new, 'a co-editor edits');

// Teacher list: own + co-edited (badge), shared read-only list, school admin overview.
$mine = $as(12)->teacherExercises();
verify($ids($mine) === [$new, 3] && $mine['items'][0]['access'] === 'coEdit' && $mine['items'][1]['access'] === 'own' && $mine['views'] === ['mine', 'shared'], 'co-edited exercise listed with the own ones');
verify($ids($as(11)->teacherExercises()) === [$new, 2, 1], 'creator list unchanged');
$shared = $as(30)->teacherExercises(0, 20, 'shared');
verify($ids($shared) === [$new] && $shared['items'][0]['access'] === 'readOnly' && $ids($as(31)->teacherExercises(0, 20, 'shared')) === [], '학교 공유 문제: visible exercises of the school only, read-only');
verify($as(30)->sharedExercise($new)['id'] === $new, 'a school teacher opens a shared exercise read-only');
throws(fn () => $as(31)->sharedExercise($new), OperationError::class, 'another school cannot open it read-only');
throws(fn () => $as(30)->teacherExercise($new), OperationError::class, 'the read-only view grants no edit');
throws(fn () => $as(12)->teacherExercises(0, 20, 'school'), OperationError::class, 'a teacher has no school overview');
throws(fn () => $as(99, true, true)->teacherExercises(0, 20, 'school'), OperationError::class, 'configure without school admin has no school overview');
$overview = $as(13, true, true)->teacherExercises(0, 20, 'school');
verify($overview['views'] === ['mine', 'shared', 'school'] && $ids($overview) === [$new, 3, 2, 1] && array_unique(array_column($overview['items'], 'access')) === ['readOnly'], 'school admin with configure: read-only 학교 전체 문제');
verify($as(13, true, true)->sharedExercise(2)['id'] === 2, 'school admin opens a legacy class exercise read-only');
throws(fn () => $as(13, true, true)->teacherExercise($new), OperationError::class, 'school admin still cannot edit');
$schools->shared[ExerciseSharing::ITEM_TYPE][$new]['scope'] = 'private';
verify(!in_array($new, $ids($as(13, true, true)->teacherExercises(0, 20, 'school')), true) && $ids($as(12)->teacherExercises()) === [$new, 3], '나만: hidden from the overview, still listed for the co-editor');
$schools->shared[ExerciseSharing::ITEM_TYPE][$new]['scope'] = 'school';

// Sharing panel: creator; a legacy exercise is registered by its owner with its legacy scope.
verify(str_contains($as(11)->sharingPanel($new, '/oj-console/addons/oj-physical-computing')['html'], 'exercise:' . $new), 'creator opens the sharing panel');
throws(fn () => $as(12)->sharingPanel(1, '/x'), OperationError::class, 'only the owner registers a legacy exercise');
$as(11)->sharingPanel(1, '/x'); $as(11)->sharingPanel(2, '/x');
verify($schools->sharedItem(ExerciseSharing::ITEM_TYPE, 1)?->scope() === 'site' && $schools->sharedItem(ExerciseSharing::ITEM_TYPE, 2)?->scope() === 'school'
    && get_option(ExerciseSharing::LEGACY) === [1, 2], 'legacy site → 사이트 공개, class audience → 학교 내부, remembered locally');
$schools->shared[ExerciseSharing::ITEM_TYPE][1]['scope'] = 'private';
verify(!in_array(1, $ids($as(31, false)->exercises()), true), 'a registered legacy exercise follows its new scope');

// Deleting forgets the registration.
$as(11)->deleteExercise($new, ['revision' => 1]);
verify($schools->sharedItem(ExerciseSharing::ITEM_TYPE, $new) === null, 'deleted exercise forgotten');

// Co-edit paging: the canEditShared budget ends a page early and the next page continues below it.
foreach (range(100, 140) as $id) {
    $add($id, 12); $schools->shared[ExerciseSharing::ITEM_TYPE][$id] = ['school' => 5, 'creator' => 12, 'scope' => 'school', 'editors' => $id % 3 === 0 ? [30] : []];
}
$add(141, 30); $schools->registerShared(30, ExerciseSharing::ITEM_TYPE, 141);
$seen = []; $before = 0; $pages = 0;
do {
    $page = $as(30)->teacherExercises($before, 4);
    verify(count($page['items']) <= 4, 'page bound');
    $seen = [...$seen, ...$ids($page)]; $before = (int) ($page['nextBeforeId'] ?? 0); ++$pages;
} while ($before > 0 && $pages < 40);
$expected = [141, ...array_values(array_filter(range(140, 100), static fn (int $id): bool => $id % 3 === 0))];
verify($seen === $expected, 'co-edit paging lists every own and co-edited exercise once, newest first');

// Sample links: school default with teacher versions; the site option is the built-in value.
$GLOBALS['testOptions'][Catalog::OPTION] = ['microbit-sensor' => 3];
verify(Catalog::effective($schools, 30, get_option(Catalog::OPTION)) === ['microbit-sensor' => 3], 'site links apply until a school saves');
verify(Catalog::saveFor($schools, 13, ['microbit-sensor' => 1]) === 'school' && Catalog::effective($schools, 30, get_option(Catalog::OPTION)) === ['microbit-sensor' => 1], 'school admin saves the school default for its students');
verify(Catalog::saveFor($schools, 12, ['microbit-sensor' => 3, 'uno-sensor' => 4]) === 'own' && Catalog::effective($schools, 12, get_option(Catalog::OPTION)) === ['microbit-sensor' => 3, 'uno-sensor' => 4]
    && Catalog::effective($schools, 11, get_option(Catalog::OPTION)) === ['microbit-sensor' => 1], 'a teacher saves their own version; the school default stays');
verify(Catalog::effective($schools, 31, get_option(Catalog::OPTION)) === ['microbit-sensor' => 3], 'another school keeps the site links');
verify(Catalog::effective(null, 30, get_option(Catalog::OPTION)) === ['microbit-sensor' => 3], 'old platform: site links');

// Runner settings: site policy recorded, the token without its value.
Settings::recordChanges(13, ['runnerUrl' => 'https://a', 'runnerToken' => str_repeat('a', 32), 'retentionDays' => 365, 'deleteOnUninstall' => false],
    ['runnerUrl' => 'https://a', 'runnerToken' => str_repeat('b', 32), 'retentionDays' => 30, 'deleteOnUninstall' => false]);
verify(array_column($schools->siteChanges, 'key') === ['runner_token', 'retention_days'] && $schools->siteChanges[0]['sensitive'] && $schools->siteChanges[0]['after'] === null, 'changed site settings recorded, token as sensitive');

echo "[school-sharing] {$testChecks} checks passed\n";
