<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use RuntimeException;
use WP_Error;

final class DeploymentReport
{
    private const FIELDS = ['evidence' => '활동 결과와 근거', 'observation' => '관찰한 점', 'nextLesson' => '다음 수업에서 보완할 점'];
    private const LIMIT = 160000;

    /** Free text may identify any assignee. Never partially disclose a saved report after a scope change. */
    public static function scope(int $assignment, int $teacher, int $target): array|WP_Error
    {
        global $wpdb;
        $row = Authoring::own($assignment, $teacher);
        if (is_wp_error($row) || $row['status'] !== 'deployed') {
            return is_wp_error($row) ? $row : Store::missing();
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $group = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$base}targets WHERE assignment_id = %d AND id = %d",
            $assignment, $target), ARRAY_A);
        if ($wpdb->last_error || !$group) {
            return $wpdb->last_error ? Store::dbError() : Store::missing();
        }
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT student_id FROM {$base}sessions WHERE assignment_id = %d AND target_id = %d",
            $assignment, $target));
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        try {
            $allowed = $group['context_type'] === 'individual'
                ? Roster::allowsAll($teacher, $ids)
                : !array_diff($ids, Roster::expand($teacher, $group['context_type'], $group['context_id'])['learners']);
        } catch (RuntimeException $e) {
            return new WP_Error('essay_roster', $e->getMessage(), ['status' => in_array($e->getCode(), [403, 409, 413], true) ? $e->getCode() : 503]);
        }
        return $allowed ? [$row, $group] : new WP_Error('essay_scope', '이 배포에 대한 현재 담당 범위를 확인할 수 없습니다.', ['status' => 403]);
    }

    private static function saved(array $target): array
    {
        $body = json_decode($target['report_body'] ?? '', true) ?: [];
        return ['revision' => (int) $target['report_revision'], 'savedAt' => Store::stamp($target['report_saved_at']),
            'fields' => array_intersect_key($body, self::FIELDS) + array_fill_keys(array_keys(self::FIELDS), ''),
            'noteRefs' => $body['noteRefs'] ?? []];
    }

    public static function read(int $assignment, int $teacher, int $target): array|WP_Error
    {
        $scope = self::scope($assignment, $teacher, $target);
        $notes = is_wp_error($scope) ? $scope : StudentNotes::included($scope);
        return is_wp_error($notes) ? $notes : self::saved($scope[1]) + ['includedNotes' => $notes];
    }

    public static function save(int $assignment, int $teacher, int $target, array $body): array|WP_Error
    {
        global $wpdb;
        $scope = self::scope($assignment, $teacher, $target);
        if (is_wp_error($scope)) {
            return $scope;
        }
        $revision = $body['revision'] ?? null;
        if (!is_int($revision) || $revision < 0) {
            return new WP_Error('essay_revision', '저장본 버전을 확인해 주세요.', ['status' => 400]);
        }
        $fields = [];
        foreach (self::FIELDS as $key => $label) {
            $value = $body['fields'][$key] ?? null;
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > self::LIMIT
                || str_contains($value, "\0")) {
                return new WP_Error('essay_fields', $label . ' 내용을 확인해 주세요 (최대 160,000자).', ['status' => 400]);
            }
            $fields[$key] = $value;
        }
        $now = gmdate('Y-m-d H:i:s');
        $notes = StudentNotes::included($scope);
        if (is_wp_error($notes)) {
            return $notes;
        }
        $refs = array_column($notes, 'ref');
        if (($body['noteRefs'] ?? []) !== $refs) {
            return new WP_Error('essay_report_notes_changed', '포함할 학생 기록이 바뀌었습니다. 최신 포함 목록을 확인해 주세요.', ['status' => 409]);
        }
        $updated = $wpdb->update($wpdb->prefix . 'oj_essay_targets', ['report_revision' => $revision + 1,
            'report_body' => wp_json_encode($fields + ['noteRefs' => $refs], JSON_UNESCAPED_UNICODE), 'report_saved_at' => $now],
            ['id' => $target, 'assignment_id' => $assignment, 'report_revision' => $revision]);
        if ($updated === false) {
            return Store::dbError();
        }
        return $updated ? ['revision' => $revision + 1, 'savedAt' => Store::stamp($now), 'fields' => $fields, 'noteRefs' => $refs, 'includedNotes' => $notes]
            : new WP_Error('essay_report_conflict', '다른 창에서 먼저 저장했습니다. 입력을 보관한 뒤 최신 저장본을 다시 열어 주세요.', ['status' => 409]);
    }

    public static function download(int $assignment, int $teacher, int $target): array|WP_Error
    {
        $scope = self::scope($assignment, $teacher, $target);
        if (is_wp_error($scope)) {
            return $scope;
        }
        $saved = self::saved($scope[1]);
        if (!$saved['revision']) {
            return new WP_Error('essay_no_report', '아직 저장한 보고서가 없습니다.', ['status' => 404]);
        }
        $lines = [$scope[0]['title'] . ' · ' . $scope[1]['label'] . ' · 배포 #' . $target, '교사 전용 · 저장본 ' . $saved['revision'] . ' · ' . $saved['savedAt']];
        foreach (self::FIELDS as $key => $label) {
            $lines[] = $label . "\n" . $saved['fields'][$key];
        }
        if ($saved['noteRefs']) {
            $notes = StudentNotes::included($scope);
            if (is_wp_error($notes)) {
                return $notes;
            }
            foreach ($notes as $note) {
                if (in_array($note['ref'], $saved['noteRefs'], true)) {
                    $lines[] = '학생별 특기사항 · ' . $note['name'] . "\n" . $note['text'];
                }
            }
        }
        return ['filename' => "논술문답_{$assignment}_배포{$target}_v{$saved['revision']}.txt", 'content' => implode("\n\n", $lines) . "\n"];
    }

    private static function latestInTarget(string $table): string
    {
        return "NOT EXISTS (SELECT 1 FROM {$table} n WHERE n.assignment_id = s.assignment_id AND n.target_id = s.target_id
            AND n.student_id = s.student_id AND n.attempt > s.attempt)";
    }

    /** Current SDK scope for each native deployment; labels never authorize a roster. */
    public static function authorizedTargets(int $assignment, int $teacher): array|WP_Error
    {
        global $wpdb;
        $own = Authoring::own($assignment, $teacher);
        if (is_wp_error($own)) { return $own; }
        $base = $wpdb->prefix . 'oj_essay_';
        $targets = $wpdb->get_results($wpdb->prepare("SELECT id,context_type,context_id FROM {$base}targets WHERE assignment_id=%d", $assignment), ARRAY_A);
        if ($wpdb->last_error) { return Store::dbError(); }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT DISTINCT target_id,student_id FROM {$base}sessions WHERE assignment_id=%d", $assignment), ARRAY_A);
        if ($wpdb->last_error) { return Store::dbError(); }
        $members = [];
        foreach ($rows as $row) { $members[(int) $row['target_id']][] = (int) $row['student_id']; }
        try { return Roster::readableTargets($teacher, $targets, $members, true); }
        catch (RuntimeException $error) {
            return new WP_Error('essay_roster', $error->getMessage(), ['status' => in_array($error->getCode(), [403,409,413], true) ? $error->getCode() : 503]);
        }
    }

    /** Assessment default: one latest row per student, no transcript, grades or private notes in the response. */
    public static function submissions(int $assignment, int $teacher, int $target = 0): array|WP_Error
    {
        global $wpdb;
        $checkedAt=time();
        $allowed = self::authorizedTargets($assignment, $teacher);
        if (is_wp_error($allowed)) { return $allowed; }
        if ($target && !isset($allowed[$target])) {
            return new WP_Error('essay_scope', '이 배포에 대한 현재 담당 범위를 확인할 수 없습니다.', ['status' => 403]);
        }
        if (!$allowed) { return ['students' => [],'serverCheckedAt'=>gmdate('Y-m-d\TH:i:s\Z',$checkedAt)]; }
        $ids = $target ? (string) $target : implode(',', array_map('intval', array_keys($allowed)));
        $table = $wpdb->prefix . 'oj_essay_sessions';
        $latest = Store::latestAttemptSql();
        $after = 0;
        $students = [];
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT s.id,s.student_id,s.target_id,s.attempt,s.status,s.finished_at,s.transcript,s.question_bases,
                s.started_at,s.deadline_at,s.last_question_at,t.opens_at,t.closes_at,a.rubric,u.display_name
                FROM {$table} s LEFT JOIN {$wpdb->users} u ON u.ID=s.student_id
                JOIN {$wpdb->prefix}oj_essay_assignments a ON a.id=s.assignment_id
                LEFT JOIN {$wpdb->prefix}oj_essay_targets t ON t.id=s.target_id
                WHERE s.assignment_id=%d AND s.target_id IN ({$ids}) AND s.student_id>%d AND {$latest}
                ORDER BY s.student_id LIMIT 100", $assignment, $after), ARRAY_A);
            if ($wpdb->last_error) { return Store::dbError(); }
            $signals=FocusSignals::forSessions($rows,$checkedAt);
            if (is_wp_error($signals)) { return $signals; }
            foreach ($rows as $row) {
                $after = (int) $row['student_id'];
                $record = self::record($row);
                unset($record['messages']);
                $focus=$signals[(int)$row['id']]['focus'];
                $students[] = $record + ['targetId' => (int) $row['target_id'], 'status' => (string) $row['status'],
                    'departures'=>$focus['departures'],'focus'=>$focus];
            }
        } while (count($rows) === 100);
        return ['students' => $students,'serverCheckedAt'=>gmdate('Y-m-d\TH:i:s\Z',$checkedAt)];
    }

    /** Counts for owner-filtered assignment rows; no per-assignment, target or student lookup. */
    public static function submittedByTarget(int $teacher, array $targets): array|WP_Error
    {
        global $wpdb;
        if (!$targets) { return []; }
        $ids = implode(',', array_map('intval', array_column($targets, 'id')));
        $table = $wpdb->prefix . 'oj_essay_sessions';
        $latest = self::latestInTarget($table);
        $after = 0;
        $counts = array_fill_keys(array_column($targets, 'id'), 0);
        $members = [];
        // An expired or manually closed interview can be graded with zero actual answers.
        // Page across all selected deployments; don't load prompts/grades into the list response.
        do {
            $rows = $wpdb->get_results("SELECT s.id,s.target_id,s.student_id,CASE WHEN s.status='graded' THEN s.transcript ELSE NULL END AS transcript FROM {$table} s
                WHERE s.target_id IN ({$ids})
                AND s.id > {$after} AND {$latest} ORDER BY s.id LIMIT 64", ARRAY_A);
            if ($wpdb->last_error) { return Store::dbError(); }
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $members[$row['target_id']][] = (int)$row['student_id'];
                if ($row['transcript'] === null) { continue; }
                foreach (json_decode($row['transcript'], true) ?: [] as $message) {
                    if (($message['role'] ?? '') === 'student' && trim($message['text'] ?? '') !== '') {
                        $target = (int) $row['target_id'];
                        $counts[$target] = ($counts[$target] ?? 0) + 1;
                        break;
                    }
                }
            }
        } while (count($rows) === 64);
        return array_intersect_key($counts, Roster::readableTargets($teacher, $targets, $members));
    }

    /** Only delivered wording is evidence. Never substitute a canonical prompt, unused follow-up, or AI proposal. */
    private static function record(array $row): array
    {
        $messages = [];
        $answers = $turn = 0;
        $seenTargets = [];
        $bases = json_decode($row['question_bases'] ?? '', true) ?: [];
        foreach (json_decode($row['transcript'], true) ?: [] as $m) {
            if (!in_array($m['role'], ['assistant', 'student'], true) || trim($m['text']) === '') {
                continue;
            }
            if ($m['role'] === 'assistant') {
                $basis = $bases[++$turn] ?? [];
                $target = $basis['target'] ?? '';
                $follow = ($basis['kind'] ?? '') === 'followUp' || ($target !== '' && isset($seenTargets[$target]));
                $seenTargets[$target] = true;
                $label = $turn === 1 ? '첫 발문' : ($follow ? '후속 질문' : '교사 발문');
            } else {
                $label = ++$answers === 1 ? '학생 첫 답변' : '학생 후속 답변';
            }
            $messages[] = ['label' => $label, 'text' => $m['text'], 'turn' => $turn, 'at' => $m['at'] ?? null];
        }
        $submitted = $answers > 0 && $row['status'] === 'graded';
        return ['student' => (int) $row['student_id'], 'name' => $row['display_name'] ?: '학생 ' . $row['student_id'],
            'attempt' => (int) $row['attempt'], 'answers' => $answers, 'submitted' => $submitted, 'at' => $submitted ? Store::stamp($row['finished_at']) : null,
            'messages' => $messages];
    }

    public static function activity(int $assignment, int $teacher, int $target, bool $report, int $student = 0, ?int $attempt = null): array|WP_Error
    {
        global $wpdb;
        $scope = self::scope($assignment, $teacher, $target);
        if (is_wp_error($scope)) {
            return $scope;
        }
        [$design, $group] = $scope;
        $policy = Store::policy($design);
        $criteria = [];
        foreach ($policy['criteria'] as $c) {
            $criteria[$c['label']] = ['max' => $c['max'], 'n' => 0, 'sum' => 0];
        }
        $table = $wpdb->prefix . 'oj_essay_sessions';
        $only = $student ? $wpdb->prepare(' AND s.student_id = %d', $student) : '';
        $latest = $attempt === null ? self::latestInTarget($table) : $wpdb->prepare('s.attempt=%d', $attempt);
        $grades = $report ? ', s.teacher_grade, s.reviewed_by, s.note_record, s.note_revision, s.note_grade_key' : '';
        $prepare = false;
        $after = $submitted = $confirmed = $excerptLength = 0;
        $students = $excerpts = [];
        $omitted = false;
        do {
            // Bound memory even for lengthy interviews. Retakes under another deployment do not erase this one's history.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT s.id, s.student_id, s.attempt, s.status, s.finished_at, s.transcript, s.question_bases,
                u.display_name {$grades} FROM {$table} s LEFT JOIN {$wpdb->users} u ON u.ID = s.student_id
                WHERE s.assignment_id = %d AND s.target_id = %d AND s.id > %d {$only}
                AND {$latest} ORDER BY s.id LIMIT 12", $assignment, $target, $after), ARRAY_A);
            if ($wpdb->last_error) {
                return Store::dbError();
            }
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $record = self::record($row);
                $grade = $report && $record['submitted'] && (int) $row['reviewed_by'] > 0 ? json_decode($row['teacher_grade'] ?? '', true) : null;
                if (($grade['mode'] ?? '') === 'socratic' && !Grading::gradeComplete($grade)) { $grade = null; }
                if ($student) {
                    if ($report) {
                        $record['confirmedItems'] = array_map(static fn (array $item): array => array_intersect_key($item,
                            array_flip(['label', 'score', 'max', 'reason', 'evidence', 'strength', 'rethink', 'next', 'assessmentState', 'evidenceStatus', 'baseScoreApplied', 'baseScoreReason'])), $grade['items'] ?? []);
                    }
                    return $record;
                }
                $messages = $record['messages'];
                unset($record['messages']);
                $submitted += (int) $record['submitted'];
                $state = !$record['submitted'] ? ($record['answers'] ? '미제출 · 응답 기록 있음' : '미제출') : ($grade ? '평가 확정' : '제출 · 미확정');
                if ($grade && !empty($grade['baseScoreCount'])) { $state .= ' · 시간 종료 기본점수 포함'; }
                if ($report) {
                    $record['state'] = $state;
                    $record['total'] = $grade['total'] ?? null;
                    $note = StudentNotes::state($row, $group, StudentNotes::options($design));
                    $record['noteStatus'] = $note['status'];
                    // 특기사항 일괄 승인 sends back the revision and evidence key the teacher saw.
                    $record['noteRevision'] = $note['revision'];
                    $record['noteKey'] = $note['key'];
                    $record['noteSkip'] = $note['bulkSkip'];
                    $prepare = $prepare || ($note['eligible'] && !$note['revision'] && $note['options']['onClose']);
                }
                $students[] = $record;
                if (!$report) {
                    continue;
                }
                $lines = [$record['name'] . ' (#' . $record['student'] . ', ' . $record['attempt'] . '회차) · ' . $state];
                if ($grade) {
                    ++$confirmed;
                }
                foreach ($record['answers'] ? $messages : [] as $m) {
                    $lines[] = $m['turn'] . '번 ' . $m['label'] . ': ' . mb_strimwidth($m['text'], 0, 500, '…', 'UTF-8');
                }
                foreach ($grade['items'] ?? [] as $item) {
                    if (isset($criteria[$item['label']]) && is_numeric($item['score'] ?? null)) {
                        ++$criteria[$item['label']]['n'];
                        $criteria[$item['label']]['sum'] += $item['score'];
                    }
                    $lines[] = '확정 평가 · ' . $item['label'] . ' ' . $item['score'] . '/' . $item['max'] . '점'
                        . (!empty($item['baseScoreApplied']) ? ' · 시간 종료 기본점수(성취 확인 아님)' : '');
                    if (!empty($item['baseScoreReason'])) { $lines[] = '기본점수 사유: ' . $item['baseScoreReason']; }
                    foreach (['reason' => '판단 근거', 'evidence' => '답변 근거', 'strength' => '잘한 점', 'rethink' => '다시 생각할 점', 'next' => '다음 단계'] as $key => $label) {
                        if (!empty($item[$key])) {
                            $lines[] = $label . ': ' . $item[$key];
                        }
                    }
                }
                $block = implode("\n", $lines);
                $excerptLength += mb_strlen($block, 'UTF-8') + 2;
                if ($excerptLength <= 130000) {
                    $excerpts[] = $block;
                } else {
                    $omitted = true;
                }
            }
        } while (count($rows) === 12);
        if ($student) {
            return Store::missing();
        }
        if (!$report) {
            return ['students' => $students];
        }
        if ($prepare) {
            // Catch up deployments whose deadline predates the upgrade or whose cron run was missed.
            StudentNotes::schedule($assignment, $teacher, $target, $group['closes_at']);
        }
        $counts = '대상 ' . count($students) . '명 · 제출 ' . $submitted . '명 · 미제출 ' . (count($students) - $submitted)
            . '명 · 평가 확정 ' . $confirmed . '명 · 제출 후 미확정 ' . ($submitted - $confirmed) . '명';
        $header = [$design['title'] . ' · ' . $group['label'] . ' · 배포 #' . $target, $counts];
        if (isset($policy['subject'], $policy['tone'])) {
            $tones = ['formal' => '격식 있는 존댓말', 'friendly' => '친근한 반말', 'calm' => '차분한 해요체'];
            $header[] = '교사 페르소나: ' . $policy['subject'] . ' · ' . ($tones[$policy['tone']] ?? $policy['tone']);
        }
        foreach ($policy['learningGoals'] ?? [] as $goal) {
            $header[] = '학습 목표: ' . $goal;
        }
        foreach ($policy['standards'] ?? [] as $standard) {
            $header[] = '성취기준: ' . trim($standard['code'] . ' ' . $standard['text']);
        }
        foreach ($criteria as $label => $c) {
            $header[] = $label . ' · 확정 ' . $c['n'] . '명 · 평균 ' . ($c['n'] ? round($c['sum'] / $c['n'], 1) . '/' . $c['max'] . '점' : '집계 없음');
        }
        if ($omitted) {
            $header[] = '분량 제한으로 일부 학생 기록을 생략했습니다. 학생별 원문에서 확인하세요.';
        }
        return ['counts' => $counts, 'students' => $students, 'draft' => implode("\n", $header) . "\n\n" . implode("\n\n", $excerpts)];
    }
}
