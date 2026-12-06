<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use RuntimeException;
use WP_Error;

/**
 * One approved assessment can be deployed to several groups. Overlapping groups share a student session.
 */
final class Deployment
{
    public const MAX_STUDENTS = 1000;
    private const SYNC_SECONDS = 60;

    private static function invalid(string $message, int $status = 400, string $code = 'essay_invalid'): WP_Error
    {
        return new WP_Error($code, $message, ['status' => $status]);
    }

    private static function rosterError(RuntimeException $e): WP_Error
    {
        $status = in_array($e->getCode(), [403, 409, 413], true) ? $e->getCode() : 503;
        return new WP_Error('essay_roster', $e->getMessage(), ['status' => $status]);
    }

    public static function contexts(int $teacherId): array|WP_Error
    {
        try {
            return Roster::contexts($teacherId);
        } catch (RuntimeException $e) {
            return self::rosterError($e);
        }
    }

    /** UTC database time from an ISO 8601 input, or null for "no limit". */
    private static function time(mixed $value): string|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})\z/', $value)) {
            return false;
        }
        $time = strtotime($value);
        return is_int($time) ? gmdate('Y-m-d H:i:s', $time) : false;
    }

    /** @return array{0:?string,1:?string}|WP_Error */
    private static function schedule(array $body, bool $allowPast = false): array|WP_Error
    {
        $opens = self::time($body['opensAt'] ?? null);
        $closes = self::time($body['closesAt'] ?? null);
        if ($opens === false || $closes === false) {
            return self::invalid('시작·마감 시각을 다시 선택해 주세요.');
        }
        if ($closes !== null && (($opens !== null && $closes <= $opens) || (!$allowPast && $closes <= gmdate('Y-m-d H:i:s')))) {
            return self::invalid('마감 시각은 시작 시각과 현재 시각보다 뒤여야 합니다.');
        }
        return [$opens, $closes];
    }

    /**
     * Expands the selected groups. Nothing is written here.
     *
     * @return array{targets:list<array>,students:list<int>}|WP_Error
     */
    private static function resolve(int $teacherId, array $body): array|WP_Error
    {
        $targets = $body['targets'] ?? [];
        if (($body['students'] ?? []) !== []) {
            return self::invalid('개별 학생에게 직접 배포할 수 없습니다. 배포할 그룹을 선택해 주세요.');
        }
        if (!is_array($targets) || !array_is_list($targets) || count($targets) !== 1) {
            return self::invalid('새 배포에는 담당 그룹 하나를 선택해 주세요.');
        }
        $resolved = [];
        $students = [];
        $seen = [];
        try {
            foreach ($targets as $target) {
                $type = is_array($target) ? ($target['type'] ?? null) : null;
                $id = is_array($target) ? ($target['id'] ?? null) : null;
                if ($type !== 'group' || !is_string($id) || !preg_match('/\A[A-Za-z0-9_.:-]{1,160}\z/', $id)
                    || isset($seen[$type . ':' . $id])) {
                    return self::invalid('담당 그룹만 배포 대상으로 선택할 수 있습니다. 그룹 선택을 확인해 주세요.');
                }
                $seen[$type . ':' . $id] = true;
                $roster = Roster::expand($teacherId, $type, $id);
                $resolved[] = ['type' => $type, 'id' => $id] + $roster;
                foreach ($roster['learners'] as $learner) {
                    $students[$learner] = $learner;
                }
            }
        } catch (RuntimeException $e) {
            return self::rosterError($e);
        }
        if (count($students) > self::MAX_STUDENTS) {
            return self::invalid('평가 하나에 배포할 수 있는 학생은 1,000명까지입니다.', 413);
        }
        return ['targets' => $resolved, 'students' => array_values($students)];
    }

    /** @return array<int,true> students who already have a session in this assessment */
    private static function existing(int $assignmentId): array|WP_Error
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT student_id FROM {$wpdb->prefix}oj_essay_sessions WHERE assignment_id = %d", $assignmentId));
        return $wpdb->last_error ? Store::dbError() : array_fill_keys(array_map('intval', $ids), true);
    }

    private static function accepting(int $assignmentId, int $teacherId, bool $lock = false): array|WP_Error
    {
        $row = Authoring::own($assignmentId, $teacherId, $lock);
        return !is_wp_error($row) && $row['archived']
            ? self::invalid('평가의 보관을 해제한 뒤 새 응시를 배정할 수 있습니다.', 409, 'essay_archived') : $row;
    }

    public static function preview(int $assignmentId, int $teacherId, array $body): array|WP_Error
    {
        $row = self::accepting($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $resolved = self::resolve($teacherId, $body);
        $existing = self::existing($assignmentId);
        if (is_wp_error($resolved) || is_wp_error($existing)) {
            return is_wp_error($resolved) ? $resolved : $existing;
        }
        $new = array_filter($resolved['students'], static fn (int $id): bool => !isset($existing[$id]));
        return ['total' => count($resolved['students']), 'new' => count($new), 'already' => count($resolved['students']) - count($new),
            'targets' => array_map(static fn (array $target): array => ['label' => $target['label'], 'students' => count($target['learners']),
                'contextRevision'=>$target['contextRevision'],'rosterRevision'=>$target['rosterRevision']],
                $resolved['targets']), 'individuals' => 0];
    }

    /** First deployment and later additions share this path. Already assigned students keep their session and group. */
    public static function deploy(int $assignmentId, int $teacherId, array $body): array|WP_Error
    {
        global $wpdb;
        $row = self::accepting($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        if (!in_array($row['status'], ['design_approved', 'deployed'], true)) {
            return self::invalid('문답 설계를 승인한 뒤 배포할 수 있습니다.', 409, 'essay_step');
        }
        $revision=(int)$row['revision'];
        if (array_key_exists('revision',$body) && $body['revision'] !== $revision) {
            return self::invalid('검토한 평가 버전이 바뀌었습니다. 다시 확인해 주세요.',409);
        }
        $policy = Store::policy($row);
        $mode = $row['mode'] ?? 'fixed';
        $designed = in_array($mode, ['adaptive', 'socratic'], true) ? Authoring::blueprintOf($row) !== null
            : Store::hasCoreQuestions($policy['criteria']) && ($mode === 'fixed' || Authoring::blueprintOf($row) !== null);
        if ($row['status'] === 'design_approved' && (!Store::hasLevels($policy['criteria']) || !$designed)) {
            return self::invalid('루브릭과 문답 설계를 다시 확인해 주세요.', 409, 'essay_step');
        }
        if ($mode === 'socratic') {
            $plan = AssignmentInput::socraticPlan(Authoring::blueprintOf($row), $policy['criteria'], $policy['standards'] ?? [], $policy['material']);
            if (is_wp_error($plan) || !AssignmentInput::isSocraticPolicy($policy['dialoguePolicy'] ?? null)
                || Authoring::settings($row)['engine'] !== 3 || (int) $row['question_limit'] !== 0) {
                return self::invalid('소크라테스 문답의 성취기준·수행 확인 계획과 정책을 다시 승인해 주세요.', 409, 'essay_step');
            }
        }
        if ($mode !== 'fixed' && !InterviewAI::available()) {
            return self::invalid('AI 작업이 배정되지 않아 적응형·혼합 문답을 배포할 수 없습니다. AI 작업 배정을 확인해 주세요.', 409, 'essay_ai_unavailable');
        }
        $schedule = self::schedule($body);
        if (is_wp_error($schedule)) {
            return $schedule;
        }
        [$opens, $closes] = $schedule;
        try { $participation = class_exists(Participation::class) ? Participation::draft($assignmentId, $teacherId) : null; }
        catch (\Throwable $error) { return Participation::error($error); }
        $resolved = self::resolve($teacherId, $body);
        if (is_wp_error($resolved)) {
            return $resolved;
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $now = gmdate('Y-m-d H:i:s');
        foreach (['contextRevision','rosterRevision'] as $key) {
            if (array_key_exists($key,$body) && $body[$key] !== $resolved['targets'][0][$key]) {
                return self::invalid('배포할 그룹의 명단이 바뀌었습니다. 다시 확인해 주세요.',409);
            }
        }
        if ($wpdb->query('START TRANSACTION') === false) {
            return Store::dbError();
        }
        try {
            // Serialize first deployment and additions against edits to the reviewed assignment.
            $locked=$wpdb->update($base.'assignments',['revision'=>$revision+1],['id'=>$assignmentId,'teacher_id'=>$teacherId,'revision'=>$revision,'status'=>$row['status'],'archived'=>0]);
            if ($locked === false) { throw new RuntimeException(); }
            if ($locked !== 1) { $wpdb->query('ROLLBACK'); return self::invalid('배포 전에 평가가 변경되었습니다.',409); }
            $existing = self::existing($assignmentId);
            if (is_wp_error($existing)) {
                throw new RuntimeException();
            }
            $total = count($existing);
            if (!array_diff($resolved['students'],array_keys($existing))) {
                $wpdb->query('ROLLBACK');
                return self::invalid('이 그룹에 새로 배정할 학생이 없습니다.',409);
            }
            $targets = [];
            foreach ($resolved['targets'] as $group) {
                $targetData = ['assignment_id' => $assignmentId, 'context_type' => $group['type'],
                    'context_id' => $group['id'], 'label' => mb_substr($group['label'], 0, 200, 'UTF-8'),
                    'context_revision' => $group['contextRevision'], 'roster_revision' => $group['rosterRevision'],
                    'opens_at' => $opens, 'closes_at' => $closes, 'created_by' => $teacherId, 'created_at' => $now,
                    'synced_at' => $now];
                if ($participation !== null) { $targetData['participation_policy_revision'] = 'pending'; }
                if (!$wpdb->insert($base . 'targets', $targetData)) {
                    throw new RuntimeException();
                }
                $target = (int) $wpdb->insert_id;
                $targets[] = $target;
                foreach ($group['learners'] as $learner) {
                    if (isset($existing[$learner])) {
                        continue;
                    }
                    if (++$total > self::MAX_STUDENTS) {
                        $wpdb->query('ROLLBACK');
                        return self::invalid('평가 하나에 배포할 수 있는 학생은 1,000명까지입니다.', 413);
                    }
                    if (!$wpdb->insert($base . 'sessions', ['assignment_id' => $assignmentId, 'student_id' => $learner, 'attempt' => 1,
                        'target_id' => $target, 'status' => 'assigned', 'transcript' => '[]'])) {
                        throw new RuntimeException();
                    }
                    $existing[$learner] = true;
                }
            }
            if ($wpdb->update($base . 'assignments', ['status' => 'deployed', 'student_count' => $total, 'updated_at' => $now],
                ['id' => $assignmentId, 'teacher_id' => $teacherId]) === false) {
                throw new RuntimeException();
            }
            foreach ($targets as $target) {
                $pin = class_exists(Participation::class) ? Participation::freeze($assignmentId, $target, $teacherId, $participation) : null;
                if ($pin !== null && $wpdb->update($base . 'targets', ['participation_policy_revision' => $pin], ['id' => $target]) !== 1) {
                    throw new RuntimeException('응시 설정 고정값을 저장하지 못했습니다.');
                }
            }
            if ($wpdb->query('COMMIT') === false) { throw new RuntimeException(); }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            return $e instanceof \DomainException && class_exists(Participation::class) ? Participation::error($e) : Store::dbError();
        }
        foreach ($targets as $target) {
            StudentNotes::schedule($assignmentId, $teacherId, $target, $closes);
        }
        return Authoring::detail($assignmentId, $teacherId);
    }

    /** Changes the period of one recipient group. Closing sets the deadline to now. */
    public static function updateTarget(int $assignmentId, int $teacherId, int $targetId, array $body): array|WP_Error
    {
        global $wpdb;
        $row = Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $close = ($body['close'] ?? false) === true;
        $schedule = $close ? [null, gmdate('Y-m-d H:i:s')] : self::schedule($body);
        if (is_wp_error($schedule)) {
            return $schedule;
        }
        $changes = $close ? ['closes_at' => $schedule[1]] : ['opens_at' => $schedule[0], 'closes_at' => $schedule[1]];
        $sessions = $wpdb->prefix . 'oj_essay_sessions';
        if ($wpdb->query('START TRANSACTION') === false) {
            return Store::dbError();
        }
        try {
            $updated = $wpdb->update($wpdb->prefix . 'oj_essay_targets', $changes, ['id' => $targetId, 'assignment_id' => $assignmentId]);
            if ($updated === false) {
                return Store::dbError();
            }
            $shortened = [];
            if ($schedule[1] !== null && (Store::policy($row)['durationMinutes'] ?? 0) > 0) {
                // A group can close early. Reopening the group must not reset a started student's time or final-answer period.
                $where = $wpdb->prepare("assignment_id = %d AND target_id = %d AND status IN ('active','pending','processing') AND deadline_at > %s",
                    $assignmentId, $targetId, $schedule[1]);
                $shortened = $wpdb->get_col("SELECT id FROM {$sessions} WHERE {$where}");
                if ($wpdb->last_error || $wpdb->query($wpdb->prepare("UPDATE {$sessions} SET deadline_at = %s WHERE {$where}", $schedule[1])) === false) {
                    return Store::dbError();
                }
            }
            $committed = $wpdb->query('COMMIT') !== false;
            if (!$committed) {
                return Store::dbError();
            }
        } finally {
            if (empty($committed)) {
                $wpdb->query('ROLLBACK');
            }
        }
        StudentNotes::schedule($assignmentId, $teacherId, $targetId, $schedule[1]);
        foreach ($shortened as $id) {
            Core\Plugin::scheduleTimedEnd((int) $id, strtotime($schedule[1] . ' UTC') + Store::FINAL_ANSWER_GRACE);
        }
        return Authoring::detail($assignmentId, $teacherId);
    }

    /**
     * Adds learners who joined a group after deployment. A roster that cannot be read changes
     * nothing, and nobody is removed: a learner who left keeps their record.
     */
    public static function sync(int $assignmentId, int $teacherId): string
    {
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $now = gmdate('Y-m-d H:i:s');
        $targets = $wpdb->get_results($wpdb->prepare("SELECT t.id, t.context_type, t.context_id FROM {$base}targets t JOIN {$base}assignments a ON a.id = t.assignment_id
            WHERE a.id = %d AND a.teacher_id = %d AND a.archived = 0 AND t.context_type = 'group'
            AND (t.closes_at IS NULL OR t.closes_at > %s) AND (t.synced_at IS NULL OR t.synced_at < %s)", $assignmentId, $teacherId, $now,
            gmdate('Y-m-d H:i:s', time() - self::SYNC_SECONDS)), ARRAY_A);
        if ($wpdb->last_error) {
            return 'unavailable';
        }
        $result = 'current';
        foreach ($targets as $target) {
            try {
                $roster = Roster::expand($teacherId, $target['context_type'], $target['context_id']);
            } catch (RuntimeException $e) {
                $result = 'unavailable';
                continue;
            }
            if ($wpdb->query('START TRANSACTION') === false) {
                return 'unavailable';
            }
            try {
                // Membership lookup can outlast an archive or another sync. Check under the assignment lock.
                $row = Authoring::own($assignmentId, $teacherId, true);
                if (is_wp_error($row)) {
                    throw new RuntimeException();
                }
                if ($row['archived']) {
                    $wpdb->query('ROLLBACK');
                    return 'current';
                }
                $existing = self::existing($assignmentId);
                if (is_wp_error($existing)) {
                    throw new RuntimeException();
                }
                $added = 0;
                foreach ($roster['learners'] as $learner) {
                    if (isset($existing[$learner]) || count($existing) >= self::MAX_STUDENTS) {
                        continue;
                    }
                    if (!$wpdb->insert($base . 'sessions', ['assignment_id' => $assignmentId, 'student_id' => $learner, 'attempt' => 1,
                        'target_id' => $target['id'], 'status' => 'assigned', 'transcript' => '[]'])) {
                        throw new RuntimeException();
                    }
                    $existing[$learner] = true;
                    $added++;
                }
                if ($wpdb->update($base . 'targets', ['synced_at' => $now, 'roster_revision' => $roster['rosterRevision']], ['id' => $target['id']]) === false
                    || ($added && $wpdb->query($wpdb->prepare("UPDATE {$base}assignments SET student_count = student_count + %d WHERE id = %d", $added, $assignmentId)) === false)
                    || $wpdb->query('COMMIT') === false) {
                    throw new RuntimeException();
                }
            } catch (\Throwable $e) {
                $wpdb->query('ROLLBACK');
                return 'unavailable';
            }
        }
        return $result;
    }

    /**
     * Opens a new attempt for one student after a technical problem or absence. The earlier attempt stays
     * readable. The new attempt gets its own individual period so a closed group deadline does not block it.
     */
    public static function retake(int $assignmentId, int $teacherId, int $studentId, array $body): array|WP_Error
    {
        global $wpdb;
        $row = self::accepting($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $session = Store::row($assignmentId, $studentId);
        if (is_wp_error($session)) {
            return $session;
        }
        if (in_array($session['status'], ['active', 'pending', 'processing'], true) && Store::window($session) !== 'closed') {
            return self::invalid('응시 중인 학생은 재응시를 열 수 없습니다. 응시가 끝나거나 마감된 뒤 다시 시도해 주세요.', 409);
        }
        if ($session['status'] === 'assigned' && Store::window($session) !== 'closed') {
            return self::invalid('아직 응시하지 않은 학생입니다. 지금 배정된 응시를 그대로 이용할 수 있습니다.', 409);
        }
        $schedule = self::schedule(['closesAt' => $body['closesAt'] ?? null]);
        if (is_wp_error($schedule)) {
            return $schedule;
        }
        if (!empty($session['deadline_at']) && $session['status'] !== 'graded') {
            $final = Store::finalize($assignmentId, $studentId, (int) $session['id']);
            if ($final !== 'graded') {
                return is_wp_error($final) ? $final : self::invalid('이전 회차의 채점이 끝나면 재응시를 열 수 있습니다.', 409);
            }
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $now = gmdate('Y-m-d H:i:s');
        try { $participation = class_exists(Participation::class) ? Participation::draft($assignmentId, $teacherId) : null; }
        catch (\Throwable $error) { return Participation::error($error); }
        if ($wpdb->query('START TRANSACTION') === false) {
            return Store::dbError();
        }
        try {
            $locked = self::accepting($assignmentId, $teacherId, true);
            if (is_wp_error($locked)) {
                $wpdb->query('ROLLBACK');
                return $locked;
            }
            $targetData = ['assignment_id' => $assignmentId, 'context_type' => 'individual', 'context_id' => '',
                'label' => '재응시', 'opens_at' => null, 'closes_at' => $schedule[1], 'created_by' => $teacherId, 'created_at' => $now];
            if ($participation !== null) { $targetData['participation_policy_revision'] = 'pending'; }
            if (!$wpdb->insert($base . 'targets', $targetData)) {
                throw new RuntimeException();
            }
            $targetId = (int) $wpdb->insert_id;
            if (!$wpdb->insert($base . 'sessions', ['assignment_id' => $assignmentId, 'student_id' => $studentId,
                'attempt' => (int) $session['attempt'] + 1, 'target_id' => $targetId, 'status' => 'assigned', 'transcript' => '[]'])) {
                throw new RuntimeException();
            }
            $pin = class_exists(Participation::class) ? Participation::freeze($assignmentId, $targetId, $teacherId, $participation) : null;
            if ($pin !== null && $wpdb->update($base . 'targets', ['participation_policy_revision' => $pin], ['id' => $targetId]) !== 1) { throw new RuntimeException(); }
            if ($wpdb->query('COMMIT') === false) { throw new RuntimeException(); }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            return $e instanceof \DomainException && class_exists(Participation::class) ? Participation::error($e) : Store::dbError();
        }
        StudentNotes::schedule($assignmentId, $teacherId, $targetId, $schedule[1]);
        return ['attempt' => (int) $session['attempt'] + 1];
    }
}
