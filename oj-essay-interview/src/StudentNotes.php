<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use WP_Error;

/**
 * Subject notes (특기사항). Teacher-only until a 결과 공개 with 특기사항도 공개 copies an approved note into the
 * published grade (D-017, Grading::publish); later edits stay private until published again.
 */
final class StudentNotes
{
    public const HOOK = 'oj_essay_prepare_student_notes';
    public const BACKFILL = 'oj_essay_schedule_existing_notes';
    private const DEFAULTS = ['onClose' => true, 'writeDraft' => true, 'first' => true, 'follow' => true, 'direction' => 'responses'];

    private static function conflict(): WP_Error
    {
        return new WP_Error('essay_note_changed', '기록이나 근거가 바뀌었습니다. 현재 입력을 보관한 뒤 다시 열어 주세요.', ['status' => 409]);
    }

    private static function invalid(): WP_Error
    {
        return new WP_Error('essay_note_invalid', '특기사항의 설정·내용과 처리 순서를 확인해 주세요.', ['status' => 400]);
    }

    public static function options(array $assignment): array
    {
        return (json_decode($assignment['note_options'] ?? '', true) ?: []) + self::DEFAULTS;
    }

    public static function settings(int $assignment, int $teacher, ?array $body): array|WP_Error
    {
        global $wpdb;
        $row = Authoring::own($assignment, $teacher);
        if (is_wp_error($row)) {
            return $row;
        }
        $revision = (int) $row['note_options_revision'];
        if ($body === null) {
            return ['revision' => $revision, 'options' => self::options($row)];
        }
        $options = $body['options'] ?? null;
        foreach (['onClose', 'writeDraft', 'first', 'follow'] as $key) {
            if (!is_bool($options[$key] ?? null)) {
                return self::invalid();
            }
        }
        if ((!$options['first'] && !$options['follow']) || !in_array($options['direction'] ?? null, ['responses', 'sequence'], true)) {
            return self::invalid();
        }
        if ($revision !== ($body['revision'] ?? null)) {
            return self::conflict();
        }
        $options = array_intersect_key($options, self::DEFAULTS);
        $n = $wpdb->update($wpdb->prefix . 'oj_essay_assignments', ['note_options' => wp_json_encode($options),
            'note_options_revision' => $revision + 1], ['id' => $assignment, 'teacher_id' => $teacher, 'note_options_revision' => $revision]);
        return $n === false ? Store::dbError() : ($n ? ['revision' => $revision + 1, 'options' => $options] : self::conflict());
    }

    private static function closed(array $target): bool
    {
        return !empty($target['closes_at']) && $target['closes_at'] <= gmdate('Y-m-d H:i:s');
    }

    public static function state(array $row, array $target, array $defaults): array
    {
        $stored = json_decode($row['note_record'] ?? '', true) ?: [];
        // An existing note retains its source choices and writing direction after settings change.
        $options = $stored['options'] ?? $defaults;
        $answers = $proof = $marks = [];
        foreach (json_decode($row['transcript'] ?? '', true) ?: [] as $m) {
            if (($m['role'] ?? '') !== 'student' || trim($m['text'] ?? '') === '') {
                continue;
            }
            $answers[] = $m['text'];
            $n = count($answers);
            if ($options[$n === 1 ? 'first' : 'follow']) {
                $proof[] = ['number' => $n, 'text' => $m['text']];
            }
        }
        $grade = (int) $row['reviewed_by'] > 0 ? json_decode($row['teacher_grade'] ?? '', true) : null;
        if (($grade['mode'] ?? '') === 'socratic' && !Grading::gradeComplete($grade)) { $grade = null; }
        foreach ($grade['items'] ?? [] as $item) {
            if (is_numeric($item['score'] ?? null)) {
                $marks[] = array_intersect_key($item, array_flip(['label', 'score', 'max', 'reason', 'evidence', 'strength', 'rethink', 'next',
                    'assessmentState', 'evidenceStatus', 'baseScoreApplied', 'baseScoreReason']));
            }
        }
        $blocked = !self::closed($target) ? '배포 마감 전' : (!$answers || $row['status'] !== 'graded' ? '미제출'
            : (!$marks ? '교사 평가 미확정' : (!$proof ? '선택한 학생 답변 없음' : '')));
        $key = hash('sha256', wp_json_encode([(int) $row['id'], $answers, $marks, $row['note_grade_key'], $options]));
        $stale = $stored && ($blocked !== '' || $stored['key'] !== $key);
        $approved = !$stale && !empty($stored['approved']);
        $included = $approved && !empty($stored['included']);
        $lines = [];
        if ($blocked === '') {
            foreach ($proof as $p) {
                $quote = mb_strimwidth($p['text'], 0, 420, '…', 'UTF-8');
                $lines[] = $options['direction'] === 'sequence'
                    ? ($p['number'] === 1 ? '첫 답변' : $p['number'] . '번째 답변') . '에서 “' . $quote . '”라고 씀.'
                    : '“' . $quote . '”라고 답함(' . $p['number'] . '번 답변).';
            }
            $lines[] = '교사 확정 평가: ' . implode(', ', array_map(static fn ($m) => $m['label'] . ' ' . $m['score'] . '/' . $m['max'] . '점'
                . (!empty($m['baseScoreApplied']) ? '(시간 종료 기본점수 · 성취 확인 아님)' : ''), $marks)) . '.';
        }
        $out = ['revision' => (int) $row['note_revision'], 'key' => $key, 'eligible' => $blocked === '', 'blocked' => $blocked,
            'status' => $stale ? '재검토 필요' : ($blocked ?: ($included ? '보고서 포함' : ($approved ? '승인됨' : ($stored ? '작성 중' : '준비 가능')))),
            'stale' => (bool) $stale, 'approved' => $approved, 'included' => $included, 'saved' => !empty($stored['saved']), 'options' => $options,
            'text' => $stored['text'] ?? '', 'memo' => $stored['memo'] ?? '', 'draft' => implode(' ', $lines),
            'proof' => $proof, 'marks' => $marks, 'session' => (int) $row['id']];
        return $out + ['bulkSkip' => self::approvalSkip($out)];
    }

    public static function record(int $assignment, int $teacher, int $target, int $student, ?array $body): array|WP_Error
    {
        $scope = DeploymentReport::scope($assignment, $teacher, $target);
        return is_wp_error($scope) ? $scope : self::access($scope, $student, $body);
    }

    /** Why 특기사항 일괄 승인 leaves this note alone; '' when it can be approved. */
    public static function approvalSkip(array $state): string
    {
        return !$state['eligible'] ? $state['blocked'] : (!$state['revision'] ? '특기사항 없음' : ($state['stale'] ? '재검토 필요(근거 바뀜)'
            : ($state['approved'] ? '이미 승인됨' : (trim($state['text']) === '' ? '문장 비어 있음' : (!$state['saved'] ? '교사 저장 전 초안' : '')))));
    }

    /**
     * 특기사항 일괄 승인: each item carries the revision and evidence key the teacher saw, and every student goes
     * through the same locked approval as the individual dialog. Scores, feedback and publication are untouched.
     */
    public static function approveMany(int $assignment, int $teacher, int $target, mixed $items): array|WP_Error
    {
        if (!is_array($items) || !array_is_list($items) || !$items || count($items) > Grading::BULK_LIMIT) {
            return new WP_Error('essay_note_invalid', '한 번에 1~' . Grading::BULK_LIMIT . '명까지 승인할 수 있습니다.', ['status' => 400]);
        }
        $seen = [];
        foreach ($items as $item) {
            $student = $item['student'] ?? null;
            if (!is_array($item) || !is_int($student) || $student < 1 || isset($seen[$student]) || !is_int($item['revision'] ?? null)
                || !is_string($item['key'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $item['key'])) {
                return self::invalid();
            }
            $seen[$student] = true;
        }
        $scope = DeploymentReport::scope($assignment, $teacher, $target);
        if (is_wp_error($scope)) {
            return $scope;
        }
        $approved = 0;
        $results = [];
        foreach ($items as $item) {
            $student = $item['student'];
            $state = self::access($scope, $student, null);
            if (is_wp_error($state)) {
                if (($state->get_error_data()['status'] ?? 0) !== 404) {
                    return $state;
                }
                $results[] = ['studentId' => $student, 'result' => 'skipped', 'reason' => '대상 아님'];
                continue;
            }
            $reason = self::approvalSkip($state);
            if ($reason !== '') {
                $results[] = ['studentId' => $student, 'result' => 'skipped', 'reason' => $reason];
                continue;
            }
            $saved = $state['revision'] === $item['revision'] && $state['key'] === $item['key']
                ? self::access($scope, $student, ['action' => 'approve', 'revision' => $item['revision'], 'key' => $item['key']]) : self::conflict();
            $done = !is_wp_error($saved) && $saved['approved'];
            $approved += $done ? 1 : 0;
            $results[] = ['studentId' => $student, 'result' => $done ? 'done' : 'failed',
                'reason' => $done ? '' : (is_wp_error($saved) && $saved->get_error_code() !== 'essay_note_changed' ? $saved->get_error_message() : '다른 곳에서 바뀜 · 열어서 확인해 주세요')];
        }
        return ['approved' => $approved, 'results' => $results];
    }

    private static function access(array $scope, int $student, ?array $body): array|WP_Error
    {
        global $wpdb;
        [$design, $group] = $scope;
        $base = $wpdb->prefix . 'oj_essay_';
        $write = $body !== null;
        if ($write && $wpdb->query('START TRANSACTION') === false) {
            return Store::dbError();
        }
        try {
            $row = $wpdb->get_row($wpdb->prepare("SELECT s.id, s.status, s.transcript, s.teacher_grade, s.reviewed_by, s.note_revision,
                s.note_record, s.note_grade_key, t.closes_at, a.note_options FROM {$base}sessions s JOIN {$base}targets t ON t.id = s.target_id AND t.assignment_id = s.assignment_id
                JOIN {$base}assignments a ON a.id = s.assignment_id
                WHERE s.assignment_id = %d AND s.target_id = %d AND s.student_id = %d AND a.teacher_id = %d ORDER BY s.attempt DESC LIMIT 1"
                . ($write ? ' FOR UPDATE' : ''), $design['id'], $group['id'], $student, $design['teacher_id']), ARRAY_A);
            if (!$row || $wpdb->last_error) {
                return $wpdb->last_error ? Store::dbError() : Store::missing();
            }
            $state = self::state($row, $row, self::options($row));
            if (!$write) {
                return $state;
            }
            $action = $body['action'] ?? '';
            if ($action === 'auto') {
                if ($state['revision'] || !$state['eligible'] || !$state['options']['onClose']) {
                    return $state;
                }
            } elseif ($state['revision'] !== ($body['revision'] ?? null) || $state['key'] !== ($body['key'] ?? null) || !$state['eligible']) {
                return self::conflict();
            }
            $next = array_intersect_key($state, array_flip(['key', 'options', 'text', 'memo', 'approved', 'included', 'saved']));
            switch ($action) {
                case 'auto':
                    $next['text'] = $state['options']['writeDraft'] ? $state['draft'] : '';
                    $next['saved'] = false;
                    break;
                case 'save':
                    foreach (['text' => 20000, 'memo' => 4000] as $field => $limit) {
                        $value = $body[$field] ?? null;
                        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit || str_contains($value, "\0")) {
                            return self::invalid();
                        }
                        $next[$field] = $value;
                    }
                    $next['approved'] = $next['included'] = false;
                    // Marks a draft the teacher wrote or reviewed; 특기사항 일괄 승인 approves only these.
                    $next['saved'] = true;
                    break;
                case 'approve':
                    if (!$state['revision'] || $state['stale'] || trim($state['text']) === '') {
                        return self::conflict();
                    }
                    $next['approved'] = true;
                    break;
                case 'include':
                case 'exclude':
                    if (!$state['approved']) {
                        return self::conflict();
                    }
                    $next['included'] = $action === 'include';
                    break;
                default:
                    return self::invalid();
            }
            $changes = ['note_record' => wp_json_encode($next, JSON_UNESCAPED_UNICODE), 'note_revision' => $state['revision'] + 1];
            $saved = $wpdb->update($base . 'sessions', $changes, ['id' => $row['id'], 'note_revision' => $state['revision']]);
            if (!$saved || $wpdb->query('COMMIT') === false) {
                return $saved === 0 ? self::conflict() : Store::dbError();
            }
            $write = false;
            return self::state(array_replace($row, $changes), $row, self::options($row));
        } finally {
            if ($write) {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    /** Revalidate each saved appendix entry against today's source, even when downloading an older report. */
    public static function included(array $scope): array|WP_Error
    {
        global $wpdb;
        [$design, $target] = $scope;
        $result = [];
        if (!self::closed($target)) {
            return $result;
        }
        $table = $wpdb->prefix . 'oj_essay_sessions';
        $after = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT s.id, s.status, s.student_id, s.reviewed_by, s.teacher_grade, s.transcript,
                s.note_revision, s.note_grade_key, s.note_record, u.display_name FROM {$table} s LEFT JOIN {$wpdb->users} u ON u.ID = s.student_id
                WHERE s.assignment_id = %d AND s.target_id = %d AND s.id > %d AND s.note_record IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM {$table} n WHERE n.assignment_id = s.assignment_id AND n.target_id = s.target_id AND n.student_id = s.student_id
                AND n.attempt > s.attempt) ORDER BY s.id LIMIT 12", $design['id'], $target['id'], $after), ARRAY_A);
            if ($wpdb->last_error) {
                return Store::dbError();
            }
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $state = self::state($row, $target, self::options($design));
                if ($state['included']) {
                    $result[] = ['ref' => $after . ':' . $state['revision'], 'name' => $row['display_name'] ?: '학생 ' . $row['student_id'], 'text' => $state['text']];
                }
            }
        } while (count($rows) === 12);
        return $result;
    }

    public static function schedule(int $assignment, int $teacher, int $target, ?string $close): void
    {
        if ($close !== null && $target > 0) {
            $at = strtotime($close . ' UTC');
            wp_schedule_single_event(max(time(), $at), self::HOOK, [$assignment, $teacher, $target, $at, 0, 0]);
        }
    }

    /** Register deadlines that existed before the notes feature without blocking schema upgrade. */
    public static function scheduleExisting(int $after, int $retry): void
    {
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $rows = Core\Plugin::databaseReady() ? $wpdb->get_results($wpdb->prepare("SELECT t.id, t.assignment_id, t.closes_at, a.teacher_id
            FROM {$base}targets t JOIN {$base}assignments a ON a.id = t.assignment_id
            WHERE t.id > %d AND t.closes_at IS NOT NULL AND a.status = 'deployed' ORDER BY t.id LIMIT 50", $after), ARRAY_A) : null;
        if ($rows === null || $wpdb->last_error) {
            if ($retry < 4) {
                wp_schedule_single_event(time() + 60 * (2 ** $retry), self::BACKFILL, [$after, $retry + 1]);
            }
            return;
        }
        foreach ($rows as $row) {
            self::schedule((int) $row['assignment_id'], (int) $row['teacher_id'], (int) $row['id'], $row['closes_at']);
        }
        if (count($rows) === 50) {
            wp_schedule_single_event(time() + 1, self::BACKFILL, [(int) end($rows)['id'], 0]);
        }
    }

    /** Idempotent, bounded background preparation; a lookup outage never grants access. */
    public static function worker(int $assignment, int $teacher, int $target, int $at, int $after, int $retry): void
    {
        global $wpdb;
        if (!Core\Plugin::databaseReady() || !class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class)) {
            $failed = true;
        } elseif (!user_can($teacher, \CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(Core\Plugin::TEACH))) {
            return;
        } else {
            $scope = DeploymentReport::scope($assignment, $teacher, $target);
            $failed = is_wp_error($scope);
            if (!$failed) {
                if (!self::closed($scope[1]) || !self::options($scope[0])['onClose']) {
                    return;
                }
                $table = $wpdb->prefix . 'oj_essay_sessions';
                $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT student_id FROM {$table} WHERE assignment_id = %d AND target_id = %d
                    AND student_id > %d AND status = 'graded' AND reviewed_by > 0 AND note_record IS NULL ORDER BY student_id LIMIT 20", $assignment, $target, $after));
                $failed = (bool) $wpdb->last_error;
                foreach ($ids as $student) {
                    if (is_wp_error(self::access($scope, (int) $student, ['action' => 'auto']))) {
                        $failed = true;
                        break;
                    }
                }
                if (!$failed && count($ids) === 20) {
                    wp_schedule_single_event(time() + 1, self::HOOK, [$assignment, $teacher, $target, $at, (int) end($ids), 0]);
                }
            }
        }
        if ($failed && $retry < 4) {
            wp_schedule_single_event(time() + 60 * (2 ** $retry), self::HOOK, [$assignment, $teacher, $target, $at, $after, $retry + 1]);
        }
    }
}
