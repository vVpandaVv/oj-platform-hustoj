<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;

/**
 * Read-only bridge from already authorized native rows to common ledger keys.
 * Call inside the same snapshot AFTER installation/binding/source guards.
 * The reader signature is (trusted SQL with ? placeholders, scalar params): list<array>.
 */
final class ScopedBackupWorkflowRoots
{
    private array $roots;
    private array $tables = [];
    private array $contexts = [];
    private array $participation = [];
    private array $exactParticipation = [];
    private array $rosters = [];
    private \Closure $reader;

    public static function resolve(array $rootSets, array $selectedAddonPlans, callable $dbReader): array
    {
        if (($rootSets['mode'] ?? '') === 'global' || ($rootSets['global'] ?? false) === true) { return $rootSets; }
        $self = new self(); $self->roots = $rootSets; $self->reader = \Closure::fromCallable($dbReader);
        $self->collect($selectedAddonPlans);
        $self->essay(); $self->typing(); $self->ml(); $self->codeLab(); $self->primm(); $self->physical(); $self->teaching(); $self->worksheet();
        $self->nativeParticipation();
        if (isset($self->roots['quizAttemptIds'])) { $rootSets['quizAttemptIds'] = $self->roots['quizAttemptIds']; }
        $keys = $rootSets['workflowContextKeys'] ?? [];
        foreach (array_chunk(array_values($self->contexts), 100) as $page) {
            $clauses = $params = [];
            foreach ($page as $context) {
                $students = array_values($context['students']);
                if (!$students) { continue; }
                $clauses[] = '(source_id=? AND evaluation_id=? AND assignment_id=? AND student_id IN ('
                    . implode(',', array_fill(0, count($students), '?')) . '))';
                array_push($params, $context['source'], $context['evaluation'], $context['assignment'], ...$students);
            }
            if (!$clauses) { continue; }
            foreach ($self->read('SELECT context_key,source_id,evaluation_id,assignment_id,student_id FROM assessment_workflow_records WHERE '
                . implode(' OR ', $clauses), $params) as $row) {
                $context = ['source' => (string) $row['source_id'], 'evaluation' => (string) $row['evaluation_id'],
                    'assignment' => (string) $row['assignment_id'], 'student' => self::student($row['student_id'], true)];
                $identity = self::tuple($context['source'], $context['evaluation'], $context['assignment']);
                if (!isset($self->contexts[$identity]['students'][$context['student']])) {
                    throw new DomainException('공통 평가 조회가 승인한 원본·배포·학생 범위를 벗어났습니다.');
                }
                $expected = hash('sha256', json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
                if (!is_string($row['context_key']) || !hash_equals($expected, $row['context_key'])) {
                    throw new DomainException('공통 평가의 문맥 식별자와 원본 열이 일치하지 않습니다.');
                }
                $keys[] = $row['context_key'];
            }
        }
        $rootSets['workflowContextKeys'] = array_values(array_unique($keys));
        $scopeKeys = $rootSets['participationScopeKeys'] ?? [];
        $restricted = $rootSets['participationRestrictedScopes'] ?? [];
        $actorPairs = $rootSets['participationActorPairs'] ?? [];
        $contextRestricted = $rootSets['participationContextRestrictedScopes'] ?? [];
        $contextKeys = $rootSets['participationContextKeys'] ?? [];
        foreach ($self->participation as $key => $scope) {
            $scopeKeys[] = $key; $restricted[] = $key;
            foreach ($scope['students'] as $student) { $actorPairs[] = ['scopeKey' => $key, 'actorId' => $student]; }
            if (isset($self->exactParticipation[$key])) {
                $contextRestricted[] = $key;
                array_push($contextKeys, ...array_keys($self->exactParticipation[$key]));
            }
        }
        $rootSets['participationScopeKeys'] = array_values(array_unique($scopeKeys));
        $rootSets['participationRestrictedScopes'] = array_values(array_unique($restricted));
        $rootSets['participationActorPairs'] = array_values(array_column(array_map(static fn (array $pair): array => [
            'key' => $pair['scopeKey'] . ':' . $pair['actorId'], 'pair' => $pair], $actorPairs), 'pair', 'key'));
        $rootSets['participationContextRestrictedScopes'] = array_values(array_unique($contextRestricted));
        $rootSets['participationContextKeys'] = array_values(array_unique($contextKeys));
        foreach (['workflowContextKeys', 'participationScopeKeys', 'participationActorPairs', 'participationContextKeys'] as $key) {
            if (count($rootSets[$key]) > 10000) { throw new DomainException('공통 평가 백업 범위가 한도를 넘습니다. 학교·자료 범위를 나누어 백업하세요.'); }
        }
        return $rootSets;
    }

    private function essay(): void
    {
        $assignments = $this->scope('oj-essay-interview', 'oj_essay_assignments');
        if ($assignments === null) { return; }
        $targets = $this->scope('oj-essay-interview', 'oj_essay_targets', true);
        $sessions = $this->scope('oj-essay-interview', 'oj_essay_sessions', true);
        $students = [];
        foreach ($this->rows($sessions, ['assignment_id', 'target_id', 'student_id']) as $session) {
            $students[self::id($session['assignment_id']) . ':' . self::id($session['target_id'])][] = self::student($session['student_id']);
        }
        foreach ($this->rows($targets, ['id', 'assignment_id']) as $target) {
            $id = self::id($target['id']); $assignment = self::id($target['assignment_id']);
            $learners = $students[$assignment . ':' . $id] ?? [];
            foreach (['essay.design:' . $assignment, $assignment] as $assignmentRef) {
                $this->workflow('oj-essay-interview', 'essay.target:' . $id, $assignmentRef, array_merge([0], $learners));
            }
            $this->participate('oj-essay-interview', $assignment, $id, $learners);
        }
        foreach ($this->rows($assignments, ['id']) as $row) {
            $id = self::id($row['id']);
            if (!$this->complete($targets, 'assignment_id', $id)) { continue; }
            foreach (['essay.design:' . $id, $id] as $evaluation) {
                foreach (['essay.design:' . $id, $id] as $assignment) { $this->workflow('oj-essay-interview', $evaluation, $assignment, [0]); }
            }
            $this->participate('oj-essay-interview', $id, 'draft', []);
        }
    }

    private function typing(): void
    {
        $evaluations = $this->scope('edu-games', 'edu_games_typing_evaluations');
        if ($evaluations === null) { return; }
        $targets = $this->scope('edu-games', 'edu_games_typing_targets', true);
        $pairs = $this->groupStudents($this->rows($targets, ['evaluation_id', 'user_id']), 'evaluation_id', 'user_id');
        foreach ($this->rows($evaluations, ['id']) as $row) {
            $id = self::id($row['id']); $students = $pairs[$id] ?? [];
            $allowed = $this->complete($targets, 'evaluation_id', $id) ? array_merge([0], $students) : $students;
            foreach (['typing:' . $id, $id] as $evaluation) {
                foreach (['typing:' . $id, $id] as $assignment) { $this->workflow('edu-games', $evaluation, $assignment, $allowed); }
            }
            $this->participate('edu-games', 'typing:' . $id, 'typing:' . $id, $students);
        }
    }

    private function ml(): void
    {
        $assignments = $this->scope('oj-ml-playgrounds', 'oj_ml_assignments');
        if ($assignments === null) { return; }
        $learners = $this->scope('oj-ml-playgrounds', 'oj_ml_assignment_learners', true);
        $students = $this->groupStudents($this->rows($learners, ['assignment_id', 'user_id']), 'assignment_id', 'user_id');
        foreach ($this->rows($assignments, ['id', 'status']) as $row) {
            $id = self::id($row['id']); $roster = $students[$id] ?? [];
            $this->workflow('oj-ml-playgrounds', $id, $id, array_merge([0], $roster));
            if ($row['status'] === 'draft') { $this->participate('oj-ml-playgrounds', $id, 'draft', []); continue; }
            // The native helper reads only the first immutable publication event.
            $source = $this->read("SELECT JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.sourceId')) AS source_id FROM oj_ml_events WHERE assignment_id=? AND event_type='assignment.published' ORDER BY id ASC LIMIT 1", [$id]);
            $sourceId = isset($source[0]['source_id']) && $source[0]['source_id'] !== null ? self::id($source[0]['source_id']) : $id;
            $this->participate('oj-ml-playgrounds', $sourceId, $id, $roster);
        }
    }

    private function codeLab(): void
    {
        $projects = $this->scope('oj-code-lab', 'oj_code_lab_projects');
        if ($projects === null) { return; }
        $submissions = $this->scope('oj-code-lab', 'oj_code_lab_project_submissions', true);
        $byProject = $this->groupStudents($this->rows($submissions, ['project_id', 'user_id']), 'project_id', 'user_id');
        foreach ($this->rows($projects, ['id', 'uuid', 'kind', 'source_id', 'owner_user_id', 'context_type', 'context_id']) as $project) {
            $id = self::id($project['id']); $uuid = self::uuid($project['uuid']);
            $teacher = $project['kind'] === 'template' ? $this->actor() : self::student($project['owner_user_id']);
            $sourceUuid = $uuid;
            if (!empty($project['source_id'])) {
                $source = $this->read('SELECT uuid FROM `' . $projects['table'] . '` WHERE id=? LIMIT 1', [self::id($project['source_id'])]);
                if (!$source) { throw new DomainException('프로젝트 참여 정책의 원래 설계 UUID를 확인할 수 없습니다.'); }
                $sourceUuid = self::uuid($source[0]['uuid']);
            }
            if ($project['kind'] === 'template') {
                if (($this->roots['mode'] ?? 'own') === 'own') { $this->participate('oj-code-lab', $sourceUuid . ':' . $teacher, 'draft', []); }
                continue;
            }
            $students = array_merge($byProject[$id] ?? [], $this->roster($project['context_type'], $project['context_id']));
            $this->workflow('oj-code-lab', $uuid, $uuid, array_merge([0], $students));
            $this->participate('oj-code-lab', $sourceUuid . ':' . $teacher, $uuid, $students);
            if (($this->roots['mode'] ?? 'own') === 'own' && $teacher === $this->actor()) {
                $this->participate('oj-code-lab', $sourceUuid . ':' . $teacher, 'draft', []);
            }
        }
    }

    private function primm(): void
    {
        $activities = $this->scope('oj-primm', 'oj_primm_activities'); if ($activities === null) { return; }
        $attempts = $this->scope('oj-primm', 'oj_primm_attempts', true);
        $byActivity = $this->groupStudents($this->rows($attempts, ['activity_id', 'user_id']), 'activity_id', 'user_id');
        foreach ($this->rows($activities, ['id', 'context_type', 'context_id', 'status']) as $row) {
            $id = self::id($row['id']); $students = array_merge($byActivity[$id] ?? [], $this->roster($row['context_type'], $row['context_id']));
            foreach (['primm.activity:' . $id, $id] as $evaluation) {
                foreach (['primm.activity:' . $id, $id] as $assignment) { $this->workflow('oj-primm', $evaluation, $assignment, array_merge([0], $students)); }
            }
            $deployment = in_array($row['status'], ['active', 'withdrawn'], true) ? $id : 'draft';
            $this->participate('oj-primm', $id, $deployment, $students);
            if (($this->roots['mode'] ?? 'own') === 'own') { $this->participate('oj-primm', $id, 'draft', []); }
        }
    }

    private function physical(): void
    {
        $records = $this->scope('oj-physical-computing', 'oj_physical_computing_pc_records'); if ($records === null) { return; }
        $rows = $this->rows($records, ['id', 'kind', 'parent_id', 'owner_id', 'class_id', 'group_id']); $students = [];
        foreach ($rows as $row) { if ($row['kind'] === 'submission') { $students[self::id($row['parent_id'])][] = self::student($row['owner_id']); } }
        foreach ($rows as $row) {
            $id = self::id($row['id']);
            if ($row['kind'] === 'sheet') { $this->participate('oj-physical-computing', $id, 'draft', []); continue; }
            if ($row['kind'] !== 'deployment') { continue; }
            $type = (int) $row['group_id'] > 0 ? 'group' : 'class'; $target = self::id($row[$type . '_id']);
            $roster = array_merge($students[$id] ?? [], $this->roster($type, $type . ':' . $target));
            $this->workflow('oj-physical-computing', $id, $id, array_merge([0], $roster));
            $this->participate('oj-physical-computing', self::id($row['parent_id']), $id, $roster);
        }
    }

    private function teaching(): void
    {
        $sessions = $this->scope('teaching-tools', 'teaching_tools_sessions'); if ($sessions === null) { return; }
        $participants = $this->scope('teaching-tools', 'teaching_tools_session_participants', true);
        $bySession = $this->groupStudents($this->rows($participants, ['session_id', 'user_id']), 'session_id', 'user_id');
        foreach ($this->rows($sessions, ['id', 'tool_type', 'context_type', 'context_id']) as $row) {
            if (!in_array($row['tool_type'], ['quiz', 'quickboard', 'timeattack', 'classroom'], true) || $row['context_type'] !== 'group') { continue; }
            $id = self::id($row['id']);
            if (!preg_match('/^group:([1-9][0-9]*)$/D', (string) $row['context_id'], $match)) { throw new DomainException('교실 평가의 그룹 문맥이 다릅니다.'); }
            $students = array_merge($bySession[$id] ?? [], $this->roster('group', $row['context_id']));
            foreach (['session:' . $id . ':g:' . $match[1], 'session:' . $id, $id] as $evaluation) {
                foreach (array_unique([$evaluation, $id]) as $assignment) { $this->workflow('teaching-tools', $evaluation, $assignment, array_merge([0], $students)); }
            }
            $this->participate('teaching-tools', 'session:' . $id, 'session:' . $id, $students);
        }
        // Saved teaching designs have a bounded, owner-specific option-name
        // contract. Only names are read, never mixed site option values.
        if (($this->roots['mode'] ?? 'own') === 'own') {
            $prefix = substr($sessions['table'], 0, -strlen('teaching_tools_sessions'));
            foreach (['quiz', 'timeattack'] as $tool) {
                $stem = 'teaching_tools_design_' . $this->actor() . '_' . $tool . '_';
                $pattern = strtr($stem, ['=' => '==', '_' => '=_', '%' => '=%']) . '%';
                foreach ($this->read('SELECT option_name FROM `' . $prefix . "options` WHERE option_name LIKE ? ESCAPE '='", [$pattern]) as $row) {
                    if (!is_string($row['option_name']) || !preg_match('/^' . preg_quote($stem, '/') . '([a-f0-9]{32})$/D', $row['option_name'], $match)) { continue; }
                    $ref = 'design:' . $tool . ':' . $match[1];
                    $this->workflow('teaching-tools', $ref, $ref, [0]);
                    $this->participate('teaching-tools', $ref, 'draft', []);
                }
            }
        }
    }

    private function worksheet(): void
    {
        $assignments = $this->scope('oj-ai-dashboard', 'oj_ai_assignments'); if ($assignments === null) { return; }
        $targets = $this->scope('oj-ai-dashboard', 'oj_ai_assignment_targets', true);
        $students = $this->groupStudents($this->rows($targets, ['assignment_id', 'learner_user_id']), 'assignment_id', 'learner_user_id');
        foreach ($this->rows($assignments, ['id', 'public_id', 'worksheet_publication_public_id']) as $row) {
            $id = self::id($row['id']); $public = self::ulid($row['public_id']); $roster = $students[$id] ?? [];
            $this->workflow('oj-ai-dashboard', 'worksheet:' . $public, 'worksheet:' . $public, array_merge([0], $roster));
            $source = $this->read('SELECT w.public_id FROM oj_ai_worksheet_publications p JOIN oj_ai_worksheets w ON w.id=p.worksheet_id WHERE p.public_id=? LIMIT 1',
                [self::ulid($row['worksheet_publication_public_id'])]);
            if (!$source) { throw new DomainException('활동지 참여 정책의 원래 활동지를 확인할 수 없습니다.'); }
            $this->participate('oj-ai-dashboard', self::ulid($source[0]['public_id']), $public, $roster);
        }
        $worksheets = $this->scope('oj-ai-dashboard', 'oj_ai_worksheets');
        if ($worksheets !== null) {
            foreach ($this->rows($worksheets, ['public_id']) as $row) { $this->participate('oj-ai-dashboard', self::ulid($row['public_id']), 'draft', []); }
        }
    }

    private function nativeParticipation(): void
    {
        $classes = $this->idsFromRoots('classIds', 'classes'); $contests = $this->idsFromRoots('contestIds', 'contests');
        // Regulated native quizzes preserve the exact original navigation in
        // their immutable run metadata. Current school membership is not proof
        // of which class a public quiz attempt belonged to.
        $navigation = $navigationParams = [];
        foreach (['classId' => $classes, 'contestId' => $contests] as $field => $ids) {
            if ($ids) {
                $navigation[] = "JSON_UNQUOTE(JSON_EXTRACT(state_json,'$.metadata.navigation.$field')) IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
                array_push($navigationParams, ...$ids);
            }
        }
        if ($navigation) {
            $nativeRows = $this->read("SELECT context_key,JSON_EXTRACT(state_json,'$.context') AS context_json,JSON_EXTRACT(state_json,'$.metadata.navigation') AS navigation_json FROM assessment_participation_native_runs WHERE JSON_UNQUOTE(JSON_EXTRACT(state_json,'$.context.source'))='core-quiz' AND ("
                . implode(' OR ', $navigation) . ')', $navigationParams);
            $attemptIds = $this->idsFromRoots('quizAttemptIds', 'quizAttempts');
            foreach ($nativeRows as $nativeRow) {
                $context = json_decode((string) $nativeRow['context_json'], true, 32, JSON_THROW_ON_ERROR);
                $nav = json_decode((string) $nativeRow['navigation_json'], true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($context) || !is_array($nav) || ($context['source'] ?? null) !== 'core-quiz'
                    || !is_int($context['assignment'] ?? null) || !is_int($context['deployment'] ?? null)
                    || !is_int($context['student'] ?? null) || !is_int($context['attempt'] ?? null)
                    || (!in_array((string) ($nav['classId'] ?? ''), $classes, true)
                        && !in_array((string) ($nav['contestId'] ?? ''), $contests, true))) {
                    throw new DomainException('기본 퀴즈 응시의 원래 학급·대회 문맥이 다릅니다.');
                }
                $ordered = ['source' => 'core-quiz', 'assignment' => self::student($context['assignment']),
                    'deployment' => self::student($context['deployment']), 'student' => self::student($context['student']),
                    'attempt' => self::student($context['attempt'])];
                $key = hash('sha256', json_encode($ordered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if (!is_string($nativeRow['context_key']) || !hash_equals($key, $nativeRow['context_key'])
                    || !$this->read('SELECT id FROM quiz_attempt_summaries WHERE id=? AND problem_id=? AND quiz_revision_id=? AND user_id=?',
                        [$ordered['attempt'], $ordered['assignment'], $ordered['deployment'], $ordered['student']])) {
                    throw new DomainException('기본 퀴즈 응시와 원래 참여 기록의 식별자가 다릅니다.');
                }
                $attemptIds[] = (string) $ordered['attempt'];
            }
            $this->roots['quizAttemptIds'] = array_values(array_unique($attemptIds));
        }
        foreach (['core-classes' => $classes, 'core-contests' => $contests] as $source => $ids) {
            if (!$ids) { continue; }
            foreach ($this->read("SELECT scope_key,JSON_EXTRACT(state_json,'$.scope') AS scope_json FROM assessment_participation_policies WHERE source_id=? AND JSON_UNQUOTE(JSON_EXTRACT(state_json,'$.scope.assignment')) IN ("
                . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge([$source], $ids)) as $row) {
                $scope = json_decode((string) $row['scope_json'], true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($scope) || ($scope['source'] ?? null) !== $source || !is_int($scope['assignment'] ?? null)
                    || !in_array((string) $scope['assignment'], $ids, true) || !isset($scope['deployment'])
                    || (!is_int($scope['deployment']) && !is_string($scope['deployment']))) {
                    throw new DomainException('기본 평가 참여 원장의 원본 문맥이 다릅니다.');
                }
                $students = $source === 'core-classes' ? $this->roster('class', 'class:' . $scope['assignment'])
                    : array_map(static fn (array $r): int => self::student($r['user_id']), $this->read('SELECT user_id FROM contest_participants WHERE contest_id=?', [$scope['assignment']]));
                $key = $this->participate($source, $scope['assignment'], $scope['deployment'], $students);
                if (!is_string($row['scope_key']) || !hash_equals($key, $row['scope_key'])) { throw new DomainException('기본 평가 참여 scope 해시가 다릅니다.'); }
            }
        }
        $ids = $this->idsFromRoots('quizAttemptIds', 'quizAttempts');
        $clauses = $params = [];
        if ($ids) { $clauses[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; array_push($params, ...$ids); }
        if (($this->roots['mode'] ?? 'own') === 'own') { $clauses[] = 'user_id=?'; $params[] = $this->actor(); }
        if (!$clauses) { return; }
        foreach ($this->read('SELECT id,problem_id,quiz_revision_id,user_id FROM quiz_attempt_summaries WHERE ' . implode(' OR ', $clauses), $params) as $attempt) {
            $scope = ['source' => 'core-quiz', 'assignment' => self::student($attempt['problem_id']), 'deployment' => self::student($attempt['quiz_revision_id'])];
            $student = self::student($attempt['user_id']);
            $key = $this->participate($scope['source'], $scope['assignment'], $scope['deployment'], [$student]);
            $context = $scope + ['student' => $student, 'attempt' => self::student($attempt['id'])];
            $this->exactParticipation[$key][hash('sha256', json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))] = true;
        }
    }

    private function workflow(string $source, string $evaluation, string $assignment, array $students): void
    {
        $key = self::tuple($source, $evaluation, $assignment);
        $this->contexts[$key] ??= ['source' => $source, 'evaluation' => $evaluation, 'assignment' => $assignment, 'students' => []];
        foreach ($students as $student) { $student = self::student($student, true); $this->contexts[$key]['students'][$student] = $student; }
        if (count($this->contexts) > 10000) { throw new DomainException('평가 원본 범위를 나누어 백업하세요.'); }
    }
    private function participate(string $source, int|string $assignment, int|string $deployment, array $students): string
    {
        $scope = ['source' => $source, 'assignment' => $assignment, 'deployment' => $deployment];
        $key = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->participation[$key] ??= ['scope' => $scope, 'students' => []];
        foreach ($students as $student) { $student = self::student($student); $this->participation[$key]['students'][$student] = $student; }
        return $key;
    }
    private function roster(mixed $type, mixed $id): array
    {
        if (!in_array($type, ['group', 'class'], true)) { return []; }
        if (!is_string($id) || !preg_match('/^' . $type . ':([1-9][0-9]*)$/D', $id, $match)) { throw new DomainException('평가 대상 학급 문맥을 확인하세요.'); }
        if (isset($this->rosters[$id])) { return $this->rosters[$id]; }
        $rows = $type === 'group' ? $this->read('SELECT user_id FROM group_memberships WHERE group_id=?', [$match[1]])
            : $this->read('SELECT user_id FROM class_enrollments WHERE class_id=? UNION SELECT m.user_id FROM group_memberships m JOIN class_group_links l ON l.group_id=m.group_id WHERE l.class_id=? UNION SELECT user_id FROM class_assessment_results WHERE class_id=?',
                [$match[1], $match[1], $match[1]]);
        return $this->rosters[$id] = array_values(array_unique(array_map(static fn (array $row): int => self::student($row['user_id']), $rows)));
    }
    private function rows(array $scope, array $columns): array
    {
        if (array_diff($columns, $scope['columns'] ?? $scope['projection'] ?? [])) { throw new DomainException('평가 원본의 연결 열을 확인할 수 없습니다.'); }
        return $this->read('SELECT ' . implode(',', array_map(static fn (string $c): string => '`' . $c . '`', $columns))
            . ' FROM `' . $scope['table'] . '` WHERE ' . $scope['where'], $scope['params'] ?? []);
    }
    private function complete(array $scope, string $column, string $id): bool
    {
        $rows = $this->read('SELECT COUNT(*) AS excluded FROM `' . $scope['table'] . '` WHERE `' . $column . '`=? AND NOT (' . $scope['where'] . ')',
            array_merge([$id], $scope['params'] ?? []));
        return isset($rows[0]['excluded']) && (string) $rows[0]['excluded'] === '0';
    }
    private function groupStudents(array $rows, string $root, string $student): array
    {
        $out = []; foreach ($rows as $row) { $out[self::id($row[$root])][] = self::student($row[$student]); } return $out;
    }
    private function read(string $sql, array $params = []): array
    {
        if (count($params) > 60000) { throw new DomainException('평가 백업 조회 범위를 나누세요.'); }
        $rows = ($this->reader)($sql, $params);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 50000) { throw new DomainException('평가 백업 원본을 완전히 조회하지 못했습니다.'); }
        foreach ($rows as $row) { if (!is_array($row)) { throw new DomainException('평가 백업 조회 형식이 다릅니다.'); } }
        return $rows;
    }
    private function collect(array $plans, int $depth = 0): void
    {
        if ($depth > 5) { throw new DomainException('평가 백업 선택 계획의 구조를 확인하세요.'); }
        if (isset($plans['tables'])) {
            foreach ($plans['tables'] as $key => $scope) {
                if (!is_array($scope) || !is_string($scope['table'] ?? null) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $scope['table'])
                    || !is_string($scope['where'] ?? null) || !is_array($scope['params'] ?? null)) { throw new DomainException('서버의 평가 백업 계획을 확인하세요.'); }
                $this->tables[] = ['key' => (string) $key] + $scope;
            }
            return;
        }
        foreach ($plans as $plan) { if (is_array($plan)) { $this->collect($plan, $depth + 1); } }
    }
    private function scope(string $addon, string $part, bool $required = false): ?array
    {
        $matches = [];
        foreach ($this->tables as $scope) {
            $owner = $scope['addon'] ?? (str_contains($scope['key'], ':') ? explode(':', $scope['key'], 2)[0] : null);
            if ($owner !== null && $owner !== $addon) { continue; }
            if (($addon === 'oj-ai-dashboard' && $scope['table'] === $part)
                || ($owner === $addon && (($scope['part'] ?? null) === $part || str_ends_with($scope['key'], ':' . $part)))) { $matches[] = $scope; }
        }
        if (count($matches) > 1 || (!$matches && $required)) { throw new DomainException('평가 원본의 고정 선택 계획을 확인할 수 없습니다: ' . $addon . '/' . $part); }
        return $matches[0] ?? null;
    }
    private function idsFromRoots(string $preferred, string $legacy): array
    { return array_map(self::id(...), $this->roots[$preferred] ?? $this->roots[$legacy] ?? []); }
    private function actor(): int { return self::student($this->roots['actorId'] ?? $this->roots['actor'] ?? 0); }
    private static function id(mixed $value): string
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string) $value)) { throw new DomainException('평가 원본 숫자 식별자를 확인하세요.'); }
        return (string) $value;
    }
    private static function student(mixed $value, bool $zero = false): int
    {
        if ($zero && ($value === 0 || $value === '0')) { return 0; }
        $id = self::id($value); if (filter_var($id, FILTER_VALIDATE_INT) === false) { throw new DomainException('학생 식별자 범위를 확인하세요.'); } return (int) $id;
    }
    private static function uuid(mixed $value): string
    { if (!is_string($value) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value)) { throw new DomainException('프로젝트 UUID를 확인하세요.'); } return $value; }
    private static function ulid(mixed $value): string
    { if (!is_string($value) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $value)) { throw new DomainException('활동지 공개 식별자를 확인하세요.'); } return $value; }
    private static function tuple(string $source, string $evaluation, string $assignment): string
    { return json_encode([$source, $evaluation, $assignment], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE); }
}
