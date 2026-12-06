<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Application;

use DomainException;
use InvalidArgumentException;
use OjPhysicalComputing\Domain\ExerciseSchema;
use OjPhysicalComputing\Domain\ProjectSchema;
use OjPhysicalComputing\Domain\BoardProfile;
use OjPhysicalComputing\Domain\PublicationReview;
use OjPhysicalComputing\Domain\ResultVisibility;
use OjPhysicalComputing\Support\ExerciseSharing;
use OjPhysicalComputing\Support\OperationError;

final class PracticeService
{
    /** $sharing (D-013, Addon API 1.14): null on older platforms, where the previous owner/configure rules apply. */
    public function __construct(private readonly Repository $records, private readonly Access $access, private readonly Runner $runner, private readonly ?ExerciseSharing $sharing = null) {}
    /** Creator and co-editors with the school features; otherwise the owner or the configure capability. */
    private function privileged(array $exercise): bool
    {
        return $this->sharing !== null
            ? $this->sharing->canEdit((int) $exercise['id'], (int) $exercise['ownerId'])
            : ($this->access->isAdmin() || $exercise['ownerId'] === $this->access->actorId());
    }
    private function scopeVisible(array $exercise): bool
    {
        return $this->sharing === null || $this->sharing->canView((int) $exercise['id'], (int) $exercise['ownerId']);
    }

    public const VIEWS = ['mine', 'shared', 'school'];
    /**
     * Teacher list. Older platforms: own exercises, or everyone's with the configure capability.
     * D-013: `mine` = own + co-edited ("공동 편집"), `shared` = other teachers' published exercises
     * visible to the teacher (학교 내부 · 사이트 공개, read-only), `school` = a school admin with the
     * configure capability sees the school's exercises read-only (ownership moves on the platform).
     */
    public function teacherExercises(int $beforeId = 0, int $limit = 20, string $view = 'mine'): array
    {
        $this->access->requireTeacher();
        $this->validatePage($beforeId, $limit);
        $views = $this->teacherViews();
        if (!in_array($view, $views, true)) { throw new OperationError('access_denied', 403, '이 문제 목록을 볼 권한이 없습니다.'); }
        $meta = ['view' => $view, 'views' => $views];
        if ($this->sharing === null) {
            $owner = $this->access->isAdmin() ? null : $this->access->actorId();
            return $this->page($this->records->exercises($owner, false, $beforeId, $limit + 1), $limit) + $meta;
        }
        $load = fn (array $ids): array => $this->records->exercisesByIds($ids);
        $actor = $this->access->actorId();
        if ($view === 'shared') {
            $rows = $this->sharing->visibleOthers($load, $beforeId, $limit + 1, static fn (array $row): bool => $row['status'] === 'published');
            return $this->marked($this->page($rows, $limit), 'readOnly') + $meta;
        }
        if ($view === 'school') { return $this->schoolPage($beforeId, $limit) + $meta; }
        $own = array_map(static fn (array $row): array => $row + ['access' => 'own'], $this->records->exercises($actor, false, $beforeId, $limit + 1));
        // Own rows decide the window down to the limit-th row; co-edits below it cannot enter this page.
        $floor = count($own) > $limit ? (int) $own[$limit - 1]['id'] : 0;
        $co = $this->sharing->coEdited($load, $beforeId, $floor, $limit + 1);
        $cut = max(count($own) > $limit ? (int) $own[$limit]['id'] : 0, $co['cut']);
        $merged = array_merge($own, array_map(static fn (array $row): array => $row + ['access' => 'coEdit'], $co['rows']));
        $merged = array_values(array_filter($merged, static fn (array $row): bool => (int) $row['id'] >= $cut));
        usort($merged, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        if (count($merged) > $limit) { return $this->page($merged, $limit) + $meta; }
        return ['items' => $merged, 'nextBeforeId' => $co['cut'] > 0 ? $co['cut'] : null] + $meta;
    }
    /** @return list<string> list views this teacher may open */
    private function teacherViews(): array
    {
        if ($this->sharing === null) { return ['mine']; }
        return $this->access->isAdmin() && $this->sharing->administeredSchools() !== [] ? self::VIEWS : ['mine', 'shared'];
    }
    /**
     * "학교 전체 문제": scans at most 4 pages of stored rows (≤ 204) per request and checks school
     * membership once per distinct owner; a page that ends at the scan bound continues below it.
     */
    private function schoolPage(int $beforeId, int $limit): array
    {
        $found = []; $cursor = $beforeId; $last = 0;
        for ($round = 0; $round < 4; ++$round) {
            $rows = $this->records->exercises(null, false, $cursor, 51);
            foreach ($rows as $row) {
                $last = (int) $row['id'];
                if ($this->sharing->inAdministeredSchool($last, (int) $row['ownerId'])) { $found[] = $row; }
                if (count($found) > $limit) { return $this->marked($this->page($found, $limit), 'readOnly'); }
            }
            if (count($rows) < 51) { return $this->marked(['items' => $found, 'nextBeforeId' => null], 'readOnly'); }
            $cursor = $last;
        }
        return $this->marked(['items' => $found, 'nextBeforeId' => $last], 'readOnly');
    }
    private function marked(array $page, string $access): array
    {
        $page['items'] = array_map(function (array $row) use ($access): array {
            $row['access'] = $row['ownerId'] === $this->access->actorId() ? 'own' : $access;
            $row['ownerName'] = $this->ownerName((int) $row['ownerId']);
            return $row;
        }, $page['items']);
        return $page;
    }
    private function ownerName(int $ownerId): string
    {
        if (!function_exists('get_userdata')) { return ''; }
        $user = get_userdata($ownerId);
        return is_object($user) && isset($user->display_name) ? (string) $user->display_name : '';
    }
    public function teacherExercise(int $id): array { return $this->owned($id); }
    /**
     * Read-only view of an exercise in the shared lists (D-013): other teachers' published,
     * scope-visible exercises, or the school admin's school overview. Hidden scenarios stay hidden.
     */
    public function sharedExercise(int $id): array
    {
        $this->access->requireTeacher();
        if ($this->sharing === null) { throw new OperationError('version_mismatch', 409, '이 플랫폼 버전에서는 공유 문제를 볼 수 없습니다.'); }
        $exercise = $this->records->exercise($id);
        if ($exercise === null) { throw new OperationError('not_found', 404, '문제를 찾을 수 없습니다.'); }
        $owner = (int) $exercise['ownerId'];
        $allowed = $this->privileged($exercise)
            || ($this->sharing->registered($id) && $exercise['status'] === 'published' && $this->scopeVisible($exercise))
            || (in_array('school', $this->teacherViews(), true) && $this->sharing->inAdministeredSchool($id, $owner));
        if (!$allowed) { throw new OperationError('access_denied', 403, '이 문제를 볼 권한이 없습니다.'); }
        return $this->publicExercise($this->normalizedExercise($exercise)) + ['registered' => $this->sharing->registered($id), 'ownerName' => $this->ownerName($owner)];
    }
    /** A published, site-audience exercise the teacher may open (sample links). */
    public function sampleSource(int $id): array
    {
        if ($this->sharing === null) { return $this->owned($id); }
        $this->access->requireTeacher();
        $exercise = $this->records->exercise($id);
        if ($exercise === null || !$this->scopeVisible($exercise)) { throw new OperationError('access_denied', 403, '이 문제를 볼 권한이 없습니다.'); }
        return $this->normalizedExercise($exercise);
    }
    /** The platform sharing panel for one exercise (D-013). */
    public function sharingPanel(int $id, string $returnPath): array
    {
        $this->access->requireTeacher();
        if ($this->sharing === null) { throw new OperationError('version_mismatch', 409, '이 플랫폼 버전에서는 공유 설정을 쓸 수 없습니다.'); }
        $exercise = $this->records->exerciseSummary($id);
        if ($exercise === null) { throw new OperationError('not_found', 404, '문제를 찾을 수 없습니다.'); }
        return ['html' => $this->sharing->panel($id, (int) $exercise['ownerId'], (string) ($exercise['audience']['mode'] ?? 'site'), $returnPath)];
    }
    public function teacherGroups(string $cursor = '', int $limit = 20): array
    {
        $this->access->requireTeacher();
        return $this->access->teachingGroups($cursor, $limit);
    }
    public function teacherClasses(string $cursor = '', int $limit = 20): array
    {
        $this->access->requireTeacher();
        return $this->access->teachingClasses($cursor, $limit);
    }
    public function reviewExercise(array $input): array
    {
        $this->access->requireTeacher();
        $existing = null;
        if (isset($input['id'])) {
            if (!is_int($input['id']) || $input['id'] < 1) { throw new InvalidArgumentException('과제 번호를 확인해 주세요.'); }
            $existing = $this->owned($input['id']);
        }
        if ($existing !== null && !array_key_exists('audience', $input)) { $input['audience'] = $existing['audience']; }
        $normalized = ExerciseSchema::normalize(PublicationReview::prepareInput($input));
        if($existing!==null&&($existing['board']??'microbit')!==($normalized['board']??'microbit'))throw new InvalidArgumentException('exercise.board: 보드를 바꾸려면 새 문제로 만들어 주세요. 기존 학생 코드와 제출 기록은 원래 보드에 보관됩니다.');
        $this->validateAudience($normalized, $existing);
        return PublicationReview::describe($normalized, $input['publicationReview']['starterMode'] ?? null);
    }
    public function saveExercise(array $input): array
    {
        $this->access->requireTeacher();
        $id = $input['id'] ?? null;
        $revision = $input['revision'] ?? 0;
        if (($id !== null && (!is_int($id) || $id < 1)) || !is_int($revision) || $revision < 0) {
            throw new InvalidArgumentException('과제 번호와 저장 버전을 확인해 주세요.');
        }
        $owner = $this->access->actorId(); $existing = null;
        if ($id !== null) { $existing = $this->owned($id); $owner = (int) $existing['ownerId']; }
        if ($existing !== null && !array_key_exists('audience', $input)) { $input['audience'] = $existing['audience']; }
        $normalized = ExerciseSchema::normalize(PublicationReview::prepareInput($input));
        $this->validateAudience($normalized, $existing);
        PublicationReview::requireConfirmed($normalized, $input['publicationReview'] ?? null);
        if($existing!==null&&($existing['board']??'microbit')!==($normalized['board']??'microbit'))throw new InvalidArgumentException('exercise.board: 보드를 바꾸려면 새 문제로 만들어 주세요.');
        $saved = $this->records->saveExercise($normalized, $owner, $id, $revision);
        if ($id === null) { $this->sharing?->registerNew((int) $saved['id']); }
        $this->audit('exercise_saved', ['exerciseId' => $saved['id'], 'revision' => $saved['revision'], 'status' => $saved['status']]);
        return $saved;
    }
    public function deleteExercise(int $id, array $input): array
    {
        $exercise = $this->owned($id);
        $revision = $input['revision'] ?? null;
        if (!is_int($revision) || $revision !== $exercise['revision']) { throw new OperationError('conflict', 409, '과제가 변경되었습니다. 최신 내용을 다시 불러와 주세요.'); }
        $this->records->archiveExercise($id, $revision);
        $this->sharing?->forget($id);
        $this->audit('exercise_archived', ['exerciseId' => $id]);
        return ['deleted' => true];
    }
    public function exercises(int $beforeId = 0, int $limit = 20): array
    {
        $this->access->requireLearner();
        $this->validatePage($beforeId, $limit);
        $groups = $this->access->learnerGroupIds();
        $classes = $this->access->learnerClassIds();
        return $this->visiblePage($this->records->learnerExercises($classes ?? [], $beforeId, $limit + 1, $groups ?? []), $limit) + [
            'groupAccessAvailable' => $groups !== null, 'classAccessAvailable' => $classes !== null,
            'audienceWarning' => $groups === null || $classes === null ? '일부 그룹(학급) 또는 수업 소속을 확인하지 못해 확인된 배포 대상과 사이트 공개 문제만 표시합니다.' : null];
    }
    public function exercise(int $id): array { return $this->publicExercise($this->readable($id)); }
    public function project(int $id): array
    {
        $exercise = $this->summaryAccess($id, false);
        $saved = $this->records->project($id, $this->access->actorId());
        if ($saved === null) { $exercise = $this->readable($id); }
        return ['project' => ProjectSchema::normalize($saved['project'] ?? $exercise['starterProject']), 'revision' => $saved['revision'] ?? 0, 'exerciseRevision' => $exercise['revision']];
    }
    public function saveProject(int $id, array $input): array
    {
        foreach (['assignmentId', 'classId', 'exerciseId'] as $key) { if (array_key_exists($key, $input)) { throw new InvalidArgumentException('수업 제출은 수업 문제 링크에서 진행해 주세요.'); } }
        $exercise = $this->summaryAccess($id, false);
        $revision = $input['revision'] ?? null;
        if (!is_int($revision) || $revision < 0 || !is_array($input['project'] ?? null)) { throw new InvalidArgumentException('프로젝트와 저장 버전을 확인해 주세요.'); }
        $saved = $this->records->saveProject($id, $this->access->actorId(), self::boardProject($input['project'], $exercise), $revision);
        return $saved + ['exerciseRevision' => $exercise['revision']];
    }
    private static function boardProject(array $raw, array $exercise): array
    { $project = ProjectSchema::normalize($raw); BoardProfile::assertProject($project, $exercise['board'] ?? 'microbit'); return $project; }
    public function run(int $id, array $input): array
    {
        foreach (['assignmentId', 'classId', 'exerciseId'] as $key) { if (array_key_exists($key, $input)) { throw new InvalidArgumentException('수업 제출은 수업 문제 링크에서 진행해 주세요.'); } }
        $exercise = $this->readable($id);
        if (!is_array($input['project'] ?? null)) { throw new InvalidArgumentException('채점할 프로젝트를 확인해 주세요.'); }
        $project = ProjectSchema::normalize($input['project']);
        BoardProfile::assertProject($project, $exercise['board'] ?? 'microbit');
        return $this->records->withRunLease($this->access->actorId(), function () use ($id, $exercise, $project): array {
            // Only the server's saved scenario is sent. Client scores, traces and assertions are never accepted.
            $result = $this->runner->run($project, $exercise);
            $result['_visibility'] = array_column($exercise['scenarios'], 'visible', 'id');
            $this->summaryAccess($id, false); // Recheck publication and access without loading project/scenario JSON again.
            $attemptId = $this->records->saveAttempt($id, $exercise['revision'], $this->access->actorId(), $project, $result);
            $this->audit('graded', ['exerciseId' => $id, 'attemptId' => $attemptId, 'revision' => $exercise['revision']]);
            return $this->publicResult($result, $exercise) + ['id' => $attemptId, 'exerciseRevision' => $exercise['revision']];
        });
    }
    public function compile(int $id, array $input): array
    {
        foreach (['assignmentId', 'classId', 'exerciseId'] as $key) { if (array_key_exists($key, $input)) { throw new InvalidArgumentException('수업 코드는 수업 링크에서 실행해 주세요.'); } }
        $exercise = $this->summaryAccess($id, false);
        if (!is_array($input['project'] ?? null)) { throw new InvalidArgumentException('실행할 프로젝트를 확인해 주세요.'); }
        $project = ProjectSchema::normalize($input['project']);
        BoardProfile::assertProject($project, $exercise['board'] ?? 'microbit');
        if (!$this->runner instanceof LiveCompiler) { throw new OperationError('version_mismatch', 502, '상태 유지 실행을 사용하려면 마이크로비트 실행기를 최신 버전으로 업데이트해 주세요.'); }
        return $this->records->withRunLease($this->access->actorId(), function () use ($id, $project): array {
            $result = $this->runner->compile($project); $this->summaryAccess($id, false); return $result;
        });
    }
    public function preview(int $id, array $input): array
    {
        foreach (['assignmentId', 'classId', 'exerciseId'] as $key) { if (array_key_exists($key, $input)) { throw new InvalidArgumentException('수업 제출은 수업 문제 링크에서 진행해 주세요.'); } }
        $exercise = $this->readable($id);
        if (!is_array($input['project'] ?? null) || !is_array($input['inputs'] ?? null)) { throw new InvalidArgumentException('시뮬레이션할 프로젝트와 입력을 확인해 주세요.'); }
        $project = ProjectSchema::normalize($input['project']);
        BoardProfile::assertProject($project, $exercise['board'] ?? 'microbit');
        // Validate arbitrary student inputs against the published connection contract.
        $preview = ExerciseSchema::normalize([
            'board' => $exercise['board'] ?? 'microbit', 'title' => '직접 실험', 'description' => '', 'status' => 'draft',
            'connections' => $exercise['connections'], 'i2cDevices' => $exercise['i2cDevices'] ?? [], 'starterProject' => $project,
            'scenarios' => [['id' => 'preview', 'name' => '직접 실험', 'visible' => true,
                'durationMs' => $input['durationMs'] ?? 2000, 'inputs' => $input['inputs'], 'assertions' => [],
                'i2cInputs' => array_key_exists('i2cInputs', $input) ? $input['i2cInputs'] : [], 'i2cAssertions' => [], 'outputSequences' => []]],
        ]);
        return $this->records->withRunLease($this->access->actorId(), function () use ($id, $project, $preview): array {
            $result = $this->runner->run($project, $preview);
            $this->summaryAccess($id, false);
            return $result + ['preview' => true];
        });
    }
    public function attempts(int $id, bool $teacher = false, int $beforeId = 0, int $limit = 20): array
    {
        $this->summaryAccess($id, $teacher); $this->validatePage($beforeId, $limit);
        return $this->page($this->records->attempts($id, $teacher ? null : $this->access->actorId(), $beforeId, $limit + 1), $limit);
    }
    public function attempt(int $id, int $attemptId, bool $teacher = false): array
    {
        $this->summaryAccess($id, $teacher);
        $row = $this->records->attempt($id, $attemptId, $teacher ? null : $this->access->actorId());
        if ($row === null) { throw new OperationError('not_found', 404, '채점 기록을 볼 권한이 없거나 기록이 없습니다.'); }
        if (!$teacher) { $row['result'] = ResultVisibility::learner($row['result']); }
        return $row;
    }
    private function summaryAccess(int $id, bool $teacher): array
    {
        $teacher ? $this->access->requireTeacher() : $this->access->requireLearner();
        $exercise = $this->records->exerciseSummary($id);
        if ($exercise === null || ($teacher && !$this->privileged($exercise))
            || (!$teacher && (!$this->scopeVisible($exercise) || $exercise['status'] !== 'published' && !$this->privileged($exercise)))) {
            throw new OperationError('access_denied', 403, '이 과제에 접근할 권한이 없습니다.');
        }
        if (!$teacher) { $this->requireAudienceAccess($exercise); }
        return $exercise;
    }
    private function validatePage(int $beforeId, int $limit): void
    {
        if ($beforeId < 0 || $limit < 1 || $limit > 50) { throw new InvalidArgumentException('목록 기준 번호와 페이지 크기(1~50)를 확인해 주세요.'); }
    }
    private function page(array $rows, int $limit): array
    {
        $hasMore = count($rows) > $limit; $items = array_slice($rows, 0, $limit);
        return ['items' => $items, 'nextBeforeId' => $hasMore ? (int) $items[array_key_last($items)]['id'] : null];
    }
    /** Like page(), hiding exercises outside the viewer's sharing scope; the cursor still follows the stored rows. */
    private function visiblePage(array $rows, int $limit): array
    {
        $page = $this->page($rows, $limit);
        if ($this->sharing !== null) { $page['items'] = $this->sharing->filterVisible($page['items']); }
        return $page;
    }
    public function status(): array
    {
        $this->access->requireLearner();
        return $this->runner->status();
    }
    private function owned(int $id): array
    {
        $this->access->requireTeacher();
        $exercise = $this->records->exercise($id);
        if ($exercise === null || !$this->privileged($exercise)) {
            throw new OperationError('access_denied', 403, '이 과제를 관리할 권한이 없습니다.');
        }
        return $this->normalizedExercise($exercise);
    }
    private function readable(int $id): array
    {
        $this->access->requireLearner();
        $exercise = $this->records->exercise($id);
        if ($exercise === null || !$this->scopeVisible($exercise) || ($exercise['status'] !== 'published' && !$this->privileged($exercise))) {
            throw new OperationError('access_denied', 403, '공개되지 않았거나 접근할 수 없는 과제입니다.');
        }
        $this->requireAudienceAccess($exercise);
        return $this->normalizedExercise($exercise);
    }
    private function validateAudience(array $exercise, ?array $existing): void
    {
        if ($exercise['audience']['mode'] !== 'site' && ($existing === null || $existing['audience'] !== $exercise['audience'])) {
            throw new InvalidArgumentException('exercise.audience: 새 문제는 전체 공개 범위로 작성합니다. 수업 적용은 공개 후 수업 문제에서 별도로 설정해 주세요.');
        }
        if ($exercise['audience']['mode'] === 'groups') { $this->access->requireGroupManagement($exercise['audience']['groupIds']); }
        if ($exercise['audience']['mode'] === 'classes') { $this->access->requireClassManagement($exercise['audience']['classIds']); }
    }
    private function requireAudienceAccess(array $exercise): void
    {
        if ($this->privileged($exercise)) { return; }
        $audience = ExerciseSchema::audience($exercise['audience'] ?? ['mode' => 'site', 'classIds' => []]);
        if ($audience['mode'] === 'groups') { $this->access->requireGroupParticipation($audience['groupIds']); }
        if ($audience['mode'] === 'classes') { $this->access->requireClassParticipation($audience['classIds']); }
    }
    private function normalizedExercise(array $exercise): array
    {
        // Hydrate optional protocol fields for records created before this version.
        return ExerciseSchema::normalize($exercise) + array_intersect_key($exercise, array_flip(['id', 'ownerId', 'revision', 'updatedAt']));
    }
    private function publicExercise(array $exercise): array
    {
        $exercise['scenarios'] = array_values(array_filter($exercise['scenarios'], static fn (array $scenario): bool => $scenario['visible'] === true));
        return $exercise;
    }
    private function publicResult(array $result, array $exercise): array
    {
        return ResultVisibility::learner($result);
    }
    private function audit(string $event, array $metadata): void
    {
        if (function_exists('do_action')) { do_action('oj_physical_computing_audit', $event, $this->access->actorId(), $metadata); }
        if (function_exists('oj_log_audit_event')) { oj_log_audit_event('microbit.' . $event, '마이크로비트 활동', $metadata); }
    }
}
