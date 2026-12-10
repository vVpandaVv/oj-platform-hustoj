<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use WP_Error;

/**
 * Steps 5-7: progress, grading and publication. An AI grade is a private proposal. A teacher saves a grade
 * (privately) and publishes it separately; students only ever read the published copy.
 */
final class Grading
{
    private const FINALIZE_BATCH = 5;
    /** D-016: one bulk request handles at most this many students. */
    public const BULK_LIMIT = 100;
    /** D-016: the per-student feedback set, in the order every report sheet and result screen shows it. */
    public const FEEDBACK = ['feedback' => '피드백', 'strengths' => '잘한 점', 'nextSteps' => '다음에 해볼 것', 'overall' => '종합 의견'];
    private const FEEDBACK_SOURCES = ['feedback' => 'rethink', 'strengths' => 'strength', 'nextSteps' => 'next'];
    private const FEEDBACK_MAX = 1000;

    /**
     * D-016: whether the feedback of a saved grade is approved. Records saved before 2.11.0 have no flag:
     * a confirmed record then meant score and feedback together, so a missing flag reads as approved.
     */
    public static function feedbackApproved(?array $grade): bool
    {
        return is_array($grade) && ($grade['feedbackApproved'] ?? true) !== false
            && (($grade['mode'] ?? '') !== 'socratic' || self::gradeComplete($grade));
    }

    /** The four feedback fields. Saved fields win; otherwise they are drawn from the per-criterion feedback. */
    public static function feedbackSummary(?array $grade): array
    {
        $summary = [];
        foreach (array_keys(self::FEEDBACK) as $key) {
            if (is_array($grade) && array_key_exists($key, $grade) && is_string($grade[$key])) {
                $summary[$key] = $grade[$key];
                continue;
            }
            $source = self::FEEDBACK_SOURCES[$key] ?? null;
            $lines = [];
            foreach ($source ? ($grade['items'] ?? []) : [] as $item) {
                $text = trim((string) ($item[$source] ?? ''));
                if ($text !== '') {
                    $lines[] = $item['label'] . ': ' . $text;
                }
            }
            $summary[$key] = implode("\n", $lines);
        }
        return $summary;
    }

    /** What a feedback approval covers; any change here withdraws the approval. */
    private static function feedbackSignature(array $grade): string
    {
        $items = array_map(static fn (array $item): array => [$item['label'] ?? '', $item['strength'] ?? '', $item['rethink'] ?? '', $item['next'] ?? ''],
            $grade['items'] ?? []);
        return (string) wp_json_encode([$items, self::feedbackSummary($grade)], JSON_UNESCAPED_UNICODE);
    }

    /**
     * D-017: what a publication shared. Copies published before 2.12.0 have no record: scores with criteria,
     * feedback when approved, and no 특기사항.
     */
    public static function publication(?array $grade): array
    {
        $options = is_array($grade['publish'] ?? null) ? $grade['publish'] : [];
        return ['scores' => ($options['scores'] ?? 'items') === 'total' ? 'total' : 'items', 'feedback' => ($options['feedback'] ?? true) !== false,
            'notes' => ($options['notes'] ?? false) === true];
    }

    /** D-017: the published 특기사항 text, only when the publication included it. */
    public static function publishedNote(?array $grade): string
    {
        return self::publication($grade)['notes'] && is_string($grade['note']['text'] ?? null) ? $grade['note']['text'] : '';
    }

    /** Whether a published copy carries the approved feedback for the student. */
    public static function publishedFeedback(?array $grade): bool
    {
        return is_array($grade) && self::feedbackApproved($grade) && self::publication($grade)['feedback'];
    }

    /**
     * Removes what a student may not read from a published grade: unapproved or unshared feedback, criterion
     * scores when only the total was shared, and 특기사항 unless the publication included it (D-017).
     */
    public static function studentGrade(?array $grade): ?array
    {
        if (!is_array($grade)) {
            return null;
        }
        $socratic = ($grade['mode'] ?? '') === 'socratic';
        if ($socratic && !self::gradeComplete($grade)) { return null; }
        $shared = self::publication($grade);
        $approved = self::publishedFeedback($grade);
        $summary = self::feedbackSummary($grade);
        $note = self::publishedNote($grade);
        foreach ($grade['items'] ?? [] as $index => $item) {
            unset($item['teacherReview'], $item['evidenceReview'], $item['holdForReview']);
            if (!$approved) {
                unset($item['strength'], $item['rethink'], $item['next'], $item['reason']);
            }
            if ($shared['scores'] === 'total') {
                unset($item['score'], $item['max'], $item['evidence'], $item['reason'], $item['evidenceQuotes'], $item['boundaryEvidence'],
                    $item['assessmentState'], $item['evidenceStatus'], $item['baseScoreApplied'], $item['baseScoreReason'],
                    $item['originalAssessmentState'], $item['originalEvidenceStatus'], $item['teacherReview'], $item['holdForReview']);
            }
            if ($socratic) {
                $visible = $shared['scores'] === 'total' ? ['label', 'strength', 'rethink', 'next']
                    : ['label', 'score', 'max', 'evidence', 'reason', 'observed', 'strength', 'rethink', 'next',
                        'assessmentState', 'baseScoreApplied', 'baseScoreReason', 'achievementLevel', 'standardCodes'];
                $item = array_intersect_key($item, array_flip($visible));
            }
            $grade['items'][$index] = $item;
        }
        foreach (array_keys(self::FEEDBACK) as $key) {
            unset($grade[$key]);
        }
        unset($grade['feedbackApprovedBy'], $grade['publish'], $grade['note']);
        $grade['feedbackApproved'] = self::feedbackApproved($grade);
        $grade['feedbackShared'] = $shared['feedback'];
        $grade['scoreScope'] = $shared['scores'];
        $grade['summary'] = $approved ? $summary : null;
        if ($note !== '') {
            $grade['note'] = $note;
        }
        return $socratic ? array_intersect_key($grade, array_flip(['rubricVersion', 'mode', 'items', 'total', 'max', 'by',
            'complete', 'assessmentStatus', 'baseScoreCount', 'feedbackApproved', 'feedbackShared', 'scoreScope', 'summary', 'note'])) : $grade;
    }

    private static function invalid(string $message, int $status = 400): WP_Error
    {
        return new WP_Error('essay_invalid', $message, ['status' => $status]);
    }

    private static function decode(?string $value): ?array
    {
        return $value === null ? null : json_decode($value, true);
    }

    public static function hasEvidenceConflict(?array $grade): bool
    {
        return in_array(true, array_column($grade['items'] ?? [], 'holdForReview'), true);
    }

    /** Missing judgements never become zero through sums, exports or document adapters. */
    public static function gradeComplete(?array $grade): bool
    {
        if (!is_array($grade) || !is_numeric($grade['total'] ?? null) || !is_numeric($grade['max'] ?? null)) { return false; }
        if (($grade['mode'] ?? '') !== 'socratic') { return true; }
        if (empty($grade['items']) || ($grade['complete'] ?? false) !== true) { return false; }
        foreach ($grade['items'] as $item) {
            if (!is_int($item['score'] ?? null)) { return false; }
        }
        return true;
    }

    /** The engine's actual evidence stays in its ledger; time-only base marks have separate provenance. */
    public static function socraticProposal(array $grade, array $criteria, ?string $finishReason = null): array
    {
        $items = []; $subtotal = 0; $pending = 0; $baseCount = 0;
        foreach ($criteria as $index => $criterion) {
            $item = is_array($grade['items'][$index] ?? null) ? $grade['items'][$index] : [];
            $score = $item['score'] ?? null;
            $state = $item['assessmentState'] ?? 'unobserved';
            $evidenceStatus = $item['evidenceStatus'] ?? 'no_opportunity';
            $scored = $state === 'scored' && $evidenceStatus === 'observed' && ($item['observed'] ?? false) === true
                && is_int($score) && in_array($score, array_column($criterion['levels'], 'score'), true)
                && is_string($item['evidence'] ?? null) && trim($item['evidence']) !== '';
            if (!$scored) {
                $score = null;
                $state = $state === 'unobserved' ? 'unobserved' : 'insufficient';
                if (in_array($finishReason, ['time_limit', 'deadline'], true)) {
                    $base = $criterion['unobservedScore'] ?? null;
                    if (is_int($base) && in_array($base, array_column($criterion['levels'], 'score'), true)) {
                        $score = $base;
                        $item['originalAssessmentState'] = $state;
                        $item['originalEvidenceStatus'] = $evidenceStatus;
                        $state = 'base_score';
                        $evidenceStatus = $evidenceStatus === 'no_opportunity' ? 'no_opportunity' : 'time_insufficient';
                        $item['baseScoreApplied'] = true;
                        $item['baseScoreReason'] = '시간 종료까지 충분히 확인하지 못해 교사가 지정한 시간 종료 기본점수를 적용했습니다.';
                        ++$baseCount;
                    }
                }
            }
            $item = array_replace($item, ['label' => $criterion['label'], 'max' => $criterion['max'], 'score' => $score,
                'assessmentState' => $state, 'evidenceStatus' => $evidenceStatus, 'observed' => $scored,
                'teacherReview' => !$scored || !empty($item['teacherReview']),
                'holdForReview' => !$scored || !empty($item['holdForReview'])]);
            $item['standardCodes'] = $criterion['standardCodes'] ?? [];
            $level = $scored ? array_values(array_filter($criterion['levels'], static fn(array $level): bool => $level['score'] === $score)) : [];
            $item['achievementLevel'] = $level[0]['achievementLevel'] ?? null;
            if ($score === null) { ++$pending; } else { $subtotal += $score; }
            $items[] = $item;
        }
        return array_replace($grade, ['rubricVersion' => 2, 'mode' => 'socratic', 'judgementVersion' => 1,
            'items' => $items, 'subtotal' => $subtotal, 'total' => $pending ? null : $subtotal,
            'max' => array_sum(array_column($criteria, 'max')), 'complete' => $pending === 0,
            'assessmentStatus' => $pending ? 'pending' : 'proposed', 'pendingCriteria' => $pending,
            'baseScoreCount' => $baseCount, 'requiresTeacherReview' => true, 'by' => 'ai']);
    }

    /** Record a comparison for the teacher at grading time, without changing the registered rubric score. */
    public static function reviewTargets(array $grade, array $ledger, array $blueprint, array $messages): array
    {
        $answers = array_values(array_filter($messages, static fn (array $m): bool => $m['role'] === 'student'));
        $review = [];
        foreach ($blueprint['criteria'] ?? [] as $index => $criterion) {
            $item = $grade['items'][$index] ?? null;
            if (!$item || $item['score'] >= $item['max']) {
                continue;
            }
            foreach ($criterion['targets'] as $target) {
                $id = $target['id'];
                $evidence = $ledger['targets'][$id]['completionEvidence'] ?? [];
                if (!$evidence || !is_array($evidence)) {
                    continue;
                }
                foreach ($evidence as $citation) {
                    $number = $citation['answer'] ?? null;
                    $quote = $citation['quote'] ?? '';
                    if (!is_int($number) || !isset($answers[$number - 1]) || !is_string($quote) || trim($quote) === ''
                        || !str_contains($answers[$number - 1]['text'], $quote)) {
                        continue 2;
                    }
                }
                $review[$index][] = $id;
            }
        }
        return $review;
    }

    /** Reasons a teacher should open this record instead of confirming the AI proposal in bulk. */
    private static function flags(array $row, int $departures, int $pastes, ?array $grade, int $answers, int $criteria, int $threshold = 3): array
    {
        $flags = [];
        if (in_array($row['closed_reason'], ['deadline', 'time_limit'], true)) {
            $flags[] = 'deadline';
        }
        if ($row['closed_reason'] === 'teacher_stop') {
            $flags[] = 'teacher_stop';
        }
        if ($row['status'] === 'graded' && $answers < max(1, $criteria)
            && !(($grade['mode'] ?? '') === 'socratic' && self::gradeComplete($grade))) {
            $flags[] = 'short';
        }
        if ($departures >= $threshold || $pastes > 0) {
            $flags[] = 'signals';
        }
        foreach ($grade['items'] ?? [] as $item) {
            if (empty($item['observed'])) {
                $flags[] = 'evidence';
                break;
            }
        }
        foreach ($grade['items'] ?? [] as $item) {
            if (!empty($item['supportAdjusted'])) {
                $flags[] = 'support';
                break;
            }
        }
        $ledger = json_decode((string) ($row['ledger'] ?? ''), true);
        if (self::hasEvidenceConflict($grade) || !empty($ledger['scoreReviewTargets']) || in_array(true, array_column($grade['items'] ?? [], 'teacherReview'), true)) {
            $flags[] = 'grade_review';
        }
        if (is_array($ledger) && in_array('off_task', array_column($ledger['answers'] ?? [], 'response'), true)) {
            $flags[] = 'offtask';
        }
        return $flags;
    }

    private static function release(array $row): string
    {
        if ($row['published_at'] !== null) {
            return $row['reviewed_at'] !== null && $row['reviewed_at'] > $row['published_at'] ? 'stale' : 'published';
        }
        return $row['teacher_grade'] !== null ? 'saved' : ($row['grade'] !== null ? 'proposed' : 'none');
    }

    public static function progress(int $assignmentId, int $teacherId, array $query = []): array|WP_Error
    {
        global $wpdb;
        $assignment = Authoring::detail($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        $target=(int)($query['target'] ?? 0);
        if ($target && is_wp_error($scope=DeploymentReport::scope($assignmentId,$teacherId,$target))) { return $scope; }
        $targetSql=$target ? $wpdb->prepare(' AND s.target_id=%d',$target) : '';
        $roster = $assignment['status'] === 'deployed' ? Deployment::sync($assignmentId, $teacherId) : 'current';
        if ($roster !== 'current') {
            $assignment = Authoring::detail($assignmentId, $teacherId);
            if (is_wp_error($assignment)) {
                return $assignment;
            }
        }
        $currentScope = ($query['rosterScope'] ?? null) === 'current';
        if ($currentScope && !$target) {
            $allowed = DeploymentReport::authorizedTargets($assignmentId, $teacherId);
            if (is_wp_error($allowed)) { return $allowed; }
            $targetSql = $allowed ? ' AND s.target_id IN (' . implode(',', array_map('intval', array_keys($allowed))) . ')' : ' AND 1=0';
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.id, s.student_id, s.attempt, s.target_id, s.status, s.turn, s.transcript, s.grade, s.teacher_grade, s.reviewed_at, s.ledger,
                s.reviewed_by, s.note_record, s.note_revision, s.note_grade_key,
                s.published_grade, s.published_at, s.closed_reason, s.lease_until, s.started_at, s.deadline_at, s.last_question_at, s.finished_at, t.label AS target_label, t.opens_at, t.closes_at,
                u.display_name, u.user_login
             FROM {$base}sessions s LEFT JOIN {$base}targets t ON t.id = s.target_id LEFT JOIN {$wpdb->users} u ON u.ID = s.student_id
             WHERE s.assignment_id = %d {$targetSql} AND {$latest} ORDER BY u.display_name, s.student_id", $assignmentId
        ), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        $checkedAt = time();
        $signalRows=array_map(static fn(array $row):array=>$row+['durationMinutes'=>$assignment['durationMinutes'] ?? 0],$rows);
        $bySession = FocusSignals::forSessions($signalRows,$checkedAt);
        if (is_wp_error($bySession)) { return $bySession; }
        $criteria = count($assignment['rubric']);
        $threshold = $assignment['settings']['signalThreshold'];
        // Explicit current-roster and deployment views carry each student's native note state.
        $noteOptions = null;
        if ($target || $currentScope) {
            $own = Authoring::own($assignmentId, $teacherId);
            if (is_wp_error($own)) {
                return $own;
            }
            $noteOptions = StudentNotes::options($own);
        }
        $students = [];
        foreach ($rows as $row) {
            $events = $bySession[$row['id']];
            $focus = $events['focus'];
            $departures = $focus['departures'];
            $pastes = $events['pastes'];
            $messages = json_decode($row['transcript'], true) ?: [];
            $answers = count(array_filter($messages, static fn (array $message): bool => $message['role'] === 'student'));
            $grade = self::decode($row['grade']);
            $teacher = self::decode($row['teacher_grade']);
            $public = self::decode($row['published_grade']);
            $window = Store::window($row + ['durationMinutes' => $assignment['durationMinutes'] ?? 0]);
            $status = Store::view($row)['status'];
            $draft = self::feedbackSummary($teacher ?? $grade);
            $feedbackState = $teacher !== null && self::feedbackApproved($teacher) ? 'approved' : (implode('', $draft) !== '' ? 'draft' : 'none');
            $note = null;
            if ($noteOptions !== null) {
                $state = StudentNotes::state($row, $row, $noteOptions);
                $publishedNote = self::publishedNote($public);
                $note = ['state' => !$state['revision'] ? 'none' : ($state['stale'] ? 'stale' : ($state['approved'] ? 'approved' : 'draft')),
                    'status' => $state['status'], 'eligible' => $state['eligible'], 'blocked' => $state['blocked'],
                    'revision' => $state['revision'], 'key' => $state['key'], 'skip' => $state['bulkSkip'],
                    'published' => $publishedNote !== '',
                    // An approved note that differs from the published one needs 결과 공개 again.
                    'republish' => $public !== null && $state['approved'] && $publishedNote !== '' && $publishedNote !== $state['text']];
            }
            $students[] = ['studentId' => (int) $row['student_id'], 'name' => $row['display_name'] ?: '학생 ' . $row['student_id'],
                'login' => (string) $row['user_login'], 'attempt' => (int) $row['attempt'], 'targetId' => (int) $row['target_id'],
                'target' => (string) $row['target_label'], 'status' => $status === 'assigned' && $window === 'closed' ? 'missed' : $status,
                'window' => $window, 'turn' => (int) $row['turn'], 'answers' => $answers, 'departures' => $departures, 'focus'=>$focus,
                'pastes' => $pastes, 'pastedChars' => $events['pastedChars'],
                'aiTotal' => $grade['total'] ?? null, 'teacherTotal' => $teacher['total'] ?? null, 'max' => $grade['max'] ?? $teacher['max'] ?? null,
                'assessmentStatus' => $teacher['assessmentStatus'] ?? $grade['assessmentStatus'] ?? null,
                'scoreConfirmed' => $teacher !== null && self::gradeComplete($teacher),
                'pendingCriteria' => $teacher['pendingCriteria'] ?? $grade['pendingCriteria'] ?? 0,
                'baseScoreCount' => $teacher['baseScoreCount'] ?? $grade['baseScoreCount'] ?? 0,
                'release' => self::release($row), 'closedReason' => $row['closed_reason'],
                'scoreApproved' => $teacher !== null && (($teacher['mode'] ?? '') !== 'socratic' || self::gradeComplete($teacher)), 'feedbackApproved' => $teacher !== null && self::feedbackApproved($teacher),
                'publishedFeedback' => self::publishedFeedback($public), 'feedbackState' => $feedbackState,
                'submitted' => $status === 'graded' && $answers > 0,
                'needsFinalize' => $window === 'closed' && in_array($status, ['active', 'pending', 'processing'], true),
                'flags' => self::flags($row, $departures, $pastes, $grade, $answers, $criteria, $threshold)]
                + ($note !== null ? ['note' => $note] : []);
        }
        $stamp = gmdate('Y-m-d\TH:i:s\Z',$checkedAt);
        $result = ['assignment' => $assignment, 'students' => $students, 'roster' => $roster, 'checkedAt' => $stamp, 'serverCheckedAt'=>$stamp];
        $selected = $query['student'] ?? 0;
        if ($selected > 0) {
            if (($target || $currentScope) && !in_array((int)$selected,array_column($students,'studentId'),true)) { return Store::missing(); }
            $detail = self::detail($assignmentId, (int) $selected, isset($query['attempt']) ? (int) $query['attempt'] : null,$target,$currentScope ? $teacherId : 0);
            if (is_wp_error($detail)) {
                return $detail;
            }
            $result['detail'] = $detail;
        }
        return $result;
    }

    /** One student's attempt with questions, their private basis, grades, help and screen events. */
    private static function detail(int $assignmentId, int $studentId, ?int $attempt, int $target=0, int $currentTeacher=0): array|WP_Error
    {
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $filter=$target ? $wpdb->prepare(' AND target_id=%d',$target) : '';
        $attempts = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT attempt FROM {$base}sessions WHERE assignment_id = %d AND student_id = %d {$filter} ORDER BY attempt", $assignmentId, $studentId)));
        if ($wpdb->last_error || !$attempts) {
            return $wpdb->last_error ? Store::dbError() : Store::missing();
        }
        if ($attempt !== null && !in_array($attempt,$attempts,true)) { return Store::missing(); }
        $attempt = $attempt !== null && in_array($attempt, $attempts, true) ? $attempt : max($attempts);
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$base}sessions WHERE assignment_id = %d AND student_id = %d AND attempt = %d",
            $assignmentId, $studentId, $attempt), ARRAY_A);
        if ($wpdb->last_error || !$row) {
            return Store::dbError();
        }
        if ($currentTeacher) {
            $scope = DeploymentReport::scope($assignmentId, $currentTeacher, (int) $row['target_id']);
            if (is_wp_error($scope)) { return $scope; }
        }
        $help = Store::helpHistory((int) $row['id']);
        $events = $wpdb->get_results($wpdb->prepare("SELECT event_name, detail, turn, recorded_at, occurred_at, client_turn, received_after_grade
            FROM {$base}events WHERE session_id = %d ORDER BY id", $row['id']), ARRAY_A);
        if (is_wp_error($help) || $wpdb->last_error) {
            return Store::dbError();
        }
        $state = Store::view($row);
        $bases = json_decode($row['question_bases'] ?? '{}', true) ?: [];
        // The failing AI step of a turn waiting for 'AI 응답 다시 요청', for the teacher only.
        $engine = is_array($bases['_pending']['engine'] ?? null) ? $bases['_pending']['engine'] : [];
        $issue = in_array($engine['public']['state'] ?? '', ['recoverable', 'error'], true) && is_array($engine['diagnostic'] ?? null)
            ? ['state' => $engine['public']['state'], 'stage' => (string) ($engine['diagnostic']['stage'] ?? ''),
                'operation' => (string) ($engine['diagnostic']['operation'] ?? ''), 'kind' => (string) ($engine['diagnostic']['kind'] ?? ''),
                'providerCode' => is_scalar($engine['diagnostic']['providerCode'] ?? null) ? (string) $engine['diagnostic']['providerCode'] : null]
            : null;
        foreach ($bases as $turn => $basis) {
            if (!is_int($turn) || $turn < 1) {
                continue;
            }
            $index = 2 * $turn - 2;
            if (($state['messages'][$index]['role'] ?? '') === 'assistant') {
                $state['messages'][$index]['basis'] = $basis;
            }
        }
        $ledger = json_decode((string) ($row['ledger'] ?? ''), true);
        return $state + ['studentId' => $studentId, 'targetId' => (int) $row['target_id'], 'attempt' => $attempt, 'attempts' => $attempts, 'help' => $help,
            'ledger' => is_array($ledger) ? $ledger : null, 'reflection' => $row['reflection'] ?? null,
            'teacherGrade' => self::decode($row['teacher_grade']), 'publishedGrade' => self::decode($row['published_grade']),
            'feedbackDraft' => self::feedbackSummary(self::decode($row['teacher_grade']) ?? $state['grade']),
            'feedbackApproved' => $row['teacher_grade'] !== null && self::feedbackApproved(self::decode($row['teacher_grade'])),
            'publishedAt' => Store::stamp($row['published_at']), 'reviewedAt' => Store::stamp($row['reviewed_at']),
            'closedReason' => $row['closed_reason'], 'latest' => $attempt === max($attempts), 'engineIssue' => $issue,
            'events' => array_map(static fn (array $event): array => ['event' => $event['event_name'], 'turn' => (int) $event['turn'],
                'detail' => $event['detail'] === null ? null : (int) $event['detail'], 'at' => Store::stamp($event['recorded_at']),
                'occurredAt' => Store::stamp($event['occurred_at']),
                'clientTurn' => $event['client_turn'] === null ? null : (int) $event['client_turn'], 'delayed' => (bool) $event['received_after_grade']],
                $events)];
    }

    private static function students(mixed $value): array|WP_Error
    {
        if (!is_array($value) || !array_is_list($value) || !$value || count($value) > Deployment::MAX_STUDENTS) {
            return self::invalid('학생을 한 명 이상 선택해 주세요.');
        }
        foreach ($value as $id) {
            if (!is_int($id) || $id < 1) {
                return self::invalid('학생을 다시 선택해 주세요.');
            }
        }
        return array_values(array_unique($value));
    }

    /** A teacher's private grade. Scores must be registered levels; feedback is what the student will read. */
    public static function save(int $assignmentId, int $teacherId, int $studentId, mixed $items,int $target=0, mixed $summary = null, ?bool $approveFeedback = null): array|WP_Error
    {
        global $wpdb;
        $assignment = Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        if ($summary !== null) {
            if (!is_array($summary) || array_diff(array_keys($summary), array_keys(self::FEEDBACK))) {
                return self::invalid('피드백 항목을 확인해 주세요.');
            }
            foreach ($summary as $key => $value) {
                if (!is_string($value) || ($value !== '' && !AssignmentInput::validText($value, self::FEEDBACK_MAX))) {
                    return self::invalid(self::FEEDBACK[$key] . '을(를) 1,000자 이내로 적어 주세요.');
                }
            }
        }
        $criteria = Store::policy($assignment)['criteria'];
        $socratic = Store::isSocratic($assignment);
        if ($target && is_wp_error($scope=DeploymentReport::scope($assignmentId,$teacherId,$target))) { return $scope; }
        if (!is_array($items) || !array_is_list($items) || count($items) !== count($criteria)) {
            return self::invalid('모든 항목의 점수를 선택해 주세요.');
        }
        $row = Store::row($assignmentId, $studentId);
        if (is_wp_error($row)) {
            return $row;
        }
        $open = in_array($row['status'], ['assigned', 'active', 'pending', 'processing'], true);
        if ($target && (int)$row['target_id']!==$target) { return Store::missing(); }
        if ($open && Store::window($row) !== 'closed') {
            return self::invalid('응시가 끝나거나 마감된 뒤 채점할 수 있습니다.', 409);
        }
        $ai = self::decode($row['grade']);
        $evidence = array_column($ai['items'] ?? [], 'evidence', 'label');
        $graded = [];
        foreach ($criteria as $index => $criterion) {
            $item = $items[$index];
            $score = is_array($item) ? ($item['score'] ?? null) : null;
            $texts = [];
            foreach (['reason' => 1000, 'strength' => 300, 'rethink' => 300, 'next' => 300] as $field => $max) {
                $value = is_array($item) ? ($item[$field] ?? '') : null;
                if (!is_string($value) || ($value !== '' && !AssignmentInput::validText($value, $max))) {
                    return self::invalid($criterion['label'] . ' 항목의 피드백을 칸마다 300자 이내로 적어 주세요.');
                }
                $texts[$field] = trim($value);
            }
            if (!($socratic && $score === null) && (!is_int($score) || !in_array($score, array_column($criterion['levels'], 'score'), true))) {
                return self::invalid($criterion['label'] . ' 항목에서 등록된 점수를 골라 주세요.');
            }
            $graded[] = ['label' => $criterion['label'], 'score' => $score, 'max' => $criterion['max']] + $texts
                + ['evidence' => $evidence[$criterion['label']] ?? '', 'observed' => ($evidence[$criterion['label']] ?? '') !== ''];
            if ($socratic) {
                $i = count($graded) - 1;
                $aiItem = $ai['items'][$index] ?? [];
                $base = !empty($aiItem['baseScoreApplied']) && $score !== null && $score === ($aiItem['score'] ?? null);
                $graded[$i] += ['assessmentState' => $score === null ? 'insufficient' : ($base ? 'base_score' : 'scored'),
                    'evidenceStatus' => $base ? ($aiItem['evidenceStatus'] ?? 'time_insufficient') : ($score === null ? 'insufficient' : 'teacher_judgment'),
                    'teacherReviewed' => $score !== null, 'baseScoreApplied' => $base];
                $level = $score !== null && !$base ? array_values(array_filter($criterion['levels'], static fn(array $level): bool => $level['score'] === $score)) : [];
                $graded[$i]['achievementLevel'] = $level[0]['achievementLevel'] ?? null;
                $graded[$i]['standardCodes'] = $criterion['standardCodes'] ?? [];
                if ($base) {
                    $graded[$i]['observed'] = false;
                    $graded[$i]['baseScoreReason'] = $aiItem['baseScoreReason'] ?? '시간 종료 기본점수를 교사가 검토했습니다.';
                }
            }
        }
        $grade = ['rubricVersion' => 2, 'items' => $graded, 'total' => array_sum(array_column($graded, 'score')),
            'max' => array_sum(array_column($graded, 'max')), 'by' => 'teacher'];
        if ($socratic) {
            $pending = count(array_filter($graded, static fn(array $item): bool => $item['score'] === null));
            $grade += ['mode' => 'socratic', 'judgementVersion' => 1, 'subtotal' => $grade['total'],
                'complete' => $pending === 0, 'assessmentStatus' => $pending ? 'pending' : 'confirmed',
                'pendingCriteria' => $pending, 'baseScoreCount' => count(array_filter($graded, static fn(array $item): bool => $item['baseScoreApplied']))];
            if ($pending) { $grade['total'] = null; }
        }
        $now = gmdate('Y-m-d H:i:s');
        // D-016: saving approves the score. The feedback set is approved with it unless the teacher saves the score only;
        // clients without the flag keep the earlier single confirmation (score and feedback together).
        $previous = self::decode($row['teacher_grade']);
        foreach (array_keys(self::FEEDBACK) as $key) {
            if (is_array($summary) && array_key_exists($key, $summary)) {
                $grade[$key] = trim($summary[$key]);
            } elseif (is_array($previous) && is_string($previous[$key] ?? null)) {
                $grade[$key] = $previous[$key];
            } elseif (!is_array($previous) && is_string($ai[$key] ?? null)) {
                // D-017: a score saved alone keeps the AI feedback draft for the report step.
                $grade[$key] = $ai[$key];
            }
        }
        $unchanged = is_array($previous) && self::feedbackApproved($previous) && self::feedbackSignature($previous) === self::feedbackSignature($grade);
        $approved = $socratic && !$grade['complete'] ? false : ($approveFeedback ?? true);
        if (!$approved && $unchanged && (!$socratic || $grade['complete'])) {
            $approved = true;
        }
        $grade['feedbackApproved'] = $approved;
        if ($approved) {
            $grade = array_merge($grade, self::feedbackSummary($grade));
            $grade['feedbackApprovedAt'] = $unchanged && isset($previous['feedbackApprovedAt']) ? $previous['feedbackApprovedAt'] : gmdate('Y-m-d\TH:i:s\Z');
            $grade['feedbackApprovedBy'] = $unchanged && isset($previous['feedbackApprovedBy']) ? $previous['feedbackApprovedBy'] : $teacherId;
        }
        $changes = ['teacher_grade' => wp_json_encode($grade, JSON_UNESCAPED_UNICODE), 'reviewed_by' => $teacherId, 'reviewed_at' => $now,
            'note_grade_key' => wp_generate_uuid4()];
        if ($open) {
            // A conversation stopped by the deadline that the teacher grades directly.
            $changes += ['status' => 'graded', 'finished_at' => $now, 'closed_reason' => Store::closeReason($row), 'lease_token' => null, 'lease_until' => null];
        }
        if ($wpdb->update($wpdb->prefix . 'oj_essay_sessions', $changes, ['id' => $row['id']]) === false) {
            return Store::dbError();
        }
        StudentNotes::schedule($assignmentId, $teacherId, (int) $row['target_id'], $row['closes_at']);
        return ['saved' => true, 'grade' => $grade];
    }

    /** D-016: a per-student outcome row for bulk actions. */
    private static function outcome(int $studentId, string $result, string $reason = '', array $extra = []): array
    {
        return ['studentId' => $studentId, 'result' => $result, 'reason' => $reason] + $extra;
    }

    private const FLAG_LABELS = ['deadline' => '마감 종료', 'short' => '짧은 응시', 'signals' => '응시 신호', 'evidence' => '근거 부족',
        'support' => '단서 반영 감점', 'grade_review' => '채점 근거 확인', 'offtask' => '무관한 응답'];

    private static function skipReason(array $student): string
    {
        if ($student['release'] === 'none') {
            return $student['status'] === 'graded' ? 'AI 제안 없음' : '제출 기록 없음';
        }
        if ($student['release'] !== 'proposed') {
            return '이미 점수 승인됨';
        }
        return '확인 필요(' . implode(', ', array_map(static fn (string $flag): string => self::FLAG_LABELS[$flag] ?? $flag, $student['flags'])) . ')';
    }

    /**
     * 점수 일괄 승인: saves the AI proposal as the teacher's score for every selected student that needs no closer look.
     * The proposal's feedback drafts are kept but stay unapproved until 피드백 승인.
     */
    public static function confirm(int $assignmentId, int $teacherId, mixed $studentIds,int $target=0): array|WP_Error
    {
        global $wpdb;
        $students = self::students($studentIds);
        $progress = is_wp_error($students) ? $students : self::progress($assignmentId, $teacherId,['target'=>$target]);
        if (is_wp_error($progress)) {
            return $progress;
        }
        $wanted = array_fill_keys($students, true);
        $confirmed = 0;
        $skipped = [];
        $results = [];
        $table = $wpdb->prefix . 'oj_essay_sessions';
        foreach ($progress['students'] as $student) {
            if (!isset($wanted[$student['studentId']])) {
                continue;
            }
            unset($wanted[$student['studentId']]);
            if ($student['release'] !== 'proposed' || $student['flags']) {
                $skipped[] = $student['studentId'];
                $results[] = self::outcome($student['studentId'], 'skipped', self::skipReason($student));
                continue;
            }
            $proposal = self::decode($wpdb->get_var($wpdb->prepare("SELECT grade FROM {$table}
                WHERE assignment_id = %d AND student_id = %d AND attempt = %d AND status = 'graded' AND teacher_grade IS NULL",
                $assignmentId, $student['studentId'], $student['attempt'])));
            if ($wpdb->last_error) {
                return Store::dbError();
            }
            if (!is_array($proposal)) {
                $results[] = self::outcome($student['studentId'], 'skipped', '이미 처리됨');
                continue;
            }
            if (($progress['assignment']['mode'] ?? '') === 'socratic') {
                if (!self::gradeComplete($proposal) || self::hasEvidenceConflict($proposal)) {
                    $skipped[] = $student['studentId'];
                    $results[] = self::outcome($student['studentId'], 'skipped', '미판정·충돌 또는 기본점수 항목을 먼저 직접 검토해 주세요.');
                    continue;
                }
                $proposal['by'] = 'teacher';
                $proposal['confirmedFrom'] = 'ai_proposal';
                $proposal['assessmentStatus'] = 'confirmed';
                $proposal['requiresTeacherReview'] = false;
            }
            $proposal['feedbackApproved'] = false;
            $updated = $wpdb->query($wpdb->prepare("UPDATE {$table} SET teacher_grade = %s, reviewed_by = %d, reviewed_at = %s, note_grade_key = %s
                WHERE assignment_id = %d AND student_id = %d AND attempt = %d AND status = 'graded' AND grade IS NOT NULL AND teacher_grade IS NULL",
                wp_json_encode($proposal, JSON_UNESCAPED_UNICODE), $teacherId, gmdate('Y-m-d H:i:s'), wp_generate_uuid4(),
                $assignmentId, $student['studentId'], $student['attempt']));
            if ($updated === false) {
                return Store::dbError();
            }
            $confirmed += $updated ? 1 : 0;
            $results[] = self::outcome($student['studentId'], $updated ? 'done' : 'skipped', $updated ? '' : '이미 처리됨');
            if ($updated && $student['window'] === 'closed') {
                StudentNotes::schedule($assignmentId, $teacherId, $student['targetId'], gmdate('Y-m-d H:i:s'));
            }
        }
        foreach (array_keys($wanted) as $missing) {
            $results[] = self::outcome($missing, 'skipped', '대상 아님');
        }
        return ['confirmed' => $confirmed, 'skipped' => $skipped, 'results' => $results];
    }

    /** D-017: publication options. Missing options keep the earlier behaviour (criteria scores, approved feedback, no 특기사항). */
    public static function publishOptions(mixed $value): array|WP_Error
    {
        if ($value === null) {
            return ['scores' => 'items', 'feedback' => true, 'notes' => false];
        }
        if (!is_array($value) || !in_array($value['scores'] ?? 'items', ['total', 'items'], true)
            || !is_bool($value['feedback'] ?? true) || !is_bool($value['notes'] ?? false)) {
            return self::invalid('공개 범위를 확인해 주세요.');
        }
        return ['scores' => $value['scores'] ?? 'items', 'feedback' => $value['feedback'] ?? true, 'notes' => $value['notes'] ?? false];
    }

    /**
     * Copies each saved teacher grade to the student-visible result with what this publication shares.
     * 특기사항 travels only when the teacher chose 특기사항도 공개 and the note is approved (D-017).
     */
    public static function publish(int $assignmentId, int $teacherId, mixed $studentIds,int $target=0, mixed $options = null): array|WP_Error
    {
        global $wpdb;
        $students = self::students($studentIds);
        $options = is_wp_error($students) ? $students : self::publishOptions($options);
        $assignment = is_wp_error($options) ? $options : Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $published = 0;
        if ($target && is_wp_error($scope=DeploymentReport::scope($assignmentId,$teacherId,$target))) { return $scope; }
        $filter=$target ? $wpdb->prepare(' AND s.target_id=%d',$target) : '';
        $noteOptions = StudentNotes::options($assignment);
        $now = gmdate('Y-m-d H:i:s');
        $results = [];
        foreach ($students as $student) {
            $saved = $wpdb->get_row($wpdb->prepare("SELECT s.id, s.status, s.transcript, s.teacher_grade, s.reviewed_by, s.note_record, s.note_revision,
                s.note_grade_key, t.closes_at FROM {$base}sessions s LEFT JOIN {$base}targets t ON t.id = s.target_id
                WHERE s.assignment_id = %d AND s.student_id = %d {$filter} AND {$latest}", $assignmentId, $student), ARRAY_A);
            if ($wpdb->last_error) {
                return Store::dbError();
            }
            if (!$saved || $saved['teacher_grade'] === null) {
                $results[] = self::outcome($student, 'skipped', $saved ? '점수 미승인' : '대상 아님');
                continue;
            }
            $grade = self::decode($saved['teacher_grade']) ?? [];
            if (Store::isSocratic($assignment) && (!self::gradeComplete($grade) || ($grade['by'] ?? '') !== 'teacher')) {
                $results[] = self::outcome($student, 'skipped', '미판정 항목을 교사가 직접 검토·확정해 주세요.');
                continue;
            }
            $copy = $grade + ['publish' => $options];
            $copy['publish'] = $options;
            unset($copy['note']);
            $note = false;
            if ($options['notes']) {
                $state = StudentNotes::state($saved, $saved, $noteOptions);
                if ($state['approved'] && trim($state['text']) !== '') {
                    $copy['note'] = ['text' => $state['text'], 'revision' => $state['revision']];
                    $note = true;
                }
            }
            // Compare-and-set: a grade saved in the meantime is never published unseen.
            $updated = $wpdb->query($wpdb->prepare("UPDATE {$base}sessions SET published_grade = %s, published_at = %s, published_by = %d
                WHERE id = %d AND teacher_grade = %s", wp_json_encode($copy, JSON_UNESCAPED_UNICODE), $now, $teacherId, $saved['id'], $saved['teacher_grade']));
            if ($updated === false) {
                return Store::dbError();
            }
            $published += $updated ? 1 : 0;
            // Unapproved feedback stays private (Grading::studentGrade); the student then reads the score only.
            $results[] = self::outcome($student, $updated ? 'done' : 'failed', $updated ? '' : '공개하지 못함',
                ['feedback' => $options['feedback'] && self::feedbackApproved($grade), 'note' => $note]);
        }
        return ['published' => $published, 'results' => $results];
    }

    /**
     * D-017 보고서 단계: saves the feedback set (and optionally approves it) of a student whose score is approved.
     * The score and 특기사항 are untouched; any change withdraws only the feedback approval.
     */
    public static function saveFeedback(int $assignmentId, int $teacherId, int $studentId, int $target, mixed $summary, mixed $criteria, bool $approve): array|WP_Error
    {
        global $wpdb;
        $assignment = Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        if ($target < 0 || ($target && is_wp_error($scope = DeploymentReport::scope($assignmentId, $teacherId, $target)))) {
            return $target < 0 ? self::invalid('배포본을 확인해 주세요.') : $scope;
        }
        if (!is_array($summary) || array_diff(array_keys($summary), array_keys(self::FEEDBACK))) {
            return self::invalid('피드백 항목을 확인해 주세요.');
        }
        foreach ($summary as $key => $value) {
            if (!is_string($value) || ($value !== '' && !AssignmentInput::validText($value, self::FEEDBACK_MAX))) {
                return self::invalid(self::FEEDBACK[$key] . '을(를) 1,000자 이내로 적어 주세요.');
            }
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $filter = $target ? $wpdb->prepare(' AND s.target_id = %d', $target) : '';
        $row = $wpdb->get_row($wpdb->prepare("SELECT s.id, s.teacher_grade FROM {$base}sessions s WHERE s.assignment_id = %d AND s.student_id = %d
            {$filter} AND {$latest}", $assignmentId, $studentId), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        if (!$row) {
            return Store::missing();
        }
        $previous = self::decode($row['teacher_grade']);
        if (!is_array($previous)) {
            return self::invalid('점수를 먼저 승인해 주세요.', 409);
        }
        if ($approve && ($previous['mode'] ?? '') === 'socratic' && !self::gradeComplete($previous)) {
            return self::invalid('미판정 항목을 먼저 검토·확정해 주세요.', 409);
        }
        $next = $previous;
        foreach ($summary as $key => $value) {
            $next[$key] = trim($value);
        }
        if ($criteria !== null) {
            if (!is_array($criteria) || !array_is_list($criteria) || count($criteria) !== count($previous['items'] ?? [])) {
                return self::invalid('기준별 피드백을 확인해 주세요.');
            }
            foreach ($criteria as $index => $texts) {
                foreach (['strength', 'rethink', 'next'] as $field) {
                    $value = is_array($texts) ? ($texts[$field] ?? '') : null;
                    if (!is_string($value) || ($value !== '' && !AssignmentInput::validText($value, 300))) {
                        return self::invalid(($previous['items'][$index]['label'] ?? '') . ' 항목의 피드백을 칸마다 300자 이내로 적어 주세요.');
                    }
                    $next['items'][$index][$field] = trim($value);
                }
            }
        }
        $unchanged = self::feedbackSignature($previous) === self::feedbackSignature($next);
        $approved = ($approve || ($unchanged && self::feedbackApproved($previous)))
            && (($previous['mode'] ?? '') !== 'socratic' || self::gradeComplete($previous));
        $next['feedbackApproved'] = $approved;
        if ($approved && !($unchanged && self::feedbackApproved($previous))) {
            $next = array_merge($next, self::feedbackSummary($next), ['feedbackApprovedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'feedbackApprovedBy' => $teacherId]);
        } elseif (!$approved) {
            unset($next['feedbackApprovedAt'], $next['feedbackApprovedBy']);
        }
        if ($next === $previous) {
            return ['saved' => true, 'grade' => $next, 'feedbackApproved' => self::feedbackApproved($next)];
        }
        // Compare-and-set: a score saved in the meantime is never overwritten. reviewed_at marks a published result as 재공개 필요.
        $updated = $wpdb->query($wpdb->prepare("UPDATE {$base}sessions SET teacher_grade = %s, reviewed_at = %s WHERE id = %d AND teacher_grade = %s",
            wp_json_encode($next, JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s'), $row['id'], $row['teacher_grade']));
        if ($updated === false) {
            return Store::dbError();
        }
        return $updated ? ['saved' => true, 'grade' => $next, 'feedbackApproved' => $approved]
            : self::invalid('다른 곳에서 먼저 저장했습니다. 다시 열어 확인해 주세요.', 409);
    }

    /**
     * 피드백 일괄 승인: approves the saved feedback set of students whose score is approved. Scores and the
     * published copy are untouched; an already published result then needs publishing again to show it.
     */
    public static function approveFeedback(int $assignmentId, int $teacherId, mixed $studentIds, int $target = 0): array|WP_Error
    {
        global $wpdb;
        $students = self::students($studentIds);
        if (!is_wp_error($students) && count($students) > self::BULK_LIMIT) {
            $students = self::invalid('한 번에 ' . self::BULK_LIMIT . '명까지 처리할 수 있습니다.');
        }
        $assignment = is_wp_error($students) ? $students : Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        if ($target && is_wp_error($scope = DeploymentReport::scope($assignmentId, $teacherId, $target))) {
            return $scope;
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $filter = $target ? $wpdb->prepare(' AND s.target_id=%d', $target) : '';
        $approved = 0;
        $results = [];
        foreach ($students as $student) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT s.id, s.teacher_grade FROM {$base}sessions s WHERE s.assignment_id = %d AND s.student_id = %d {$filter} AND {$latest}",
                $assignmentId, $student), ARRAY_A);
            if ($wpdb->last_error) {
                return Store::dbError();
            }
            $grade = $row ? self::decode($row['teacher_grade']) : null;
            if (!is_array($grade)) {
                $results[] = self::outcome($student, 'skipped', $row ? '점수 미승인' : '대상 아님');
                continue;
            }
            if (($grade['mode'] ?? '') === 'socratic' && !self::gradeComplete($grade)) {
                $results[] = self::outcome($student, 'skipped', '미판정 항목 확인 필요');
                continue;
            }
            if (self::feedbackApproved($grade)) {
                $results[] = self::outcome($student, 'skipped', '이미 피드백 승인됨');
                continue;
            }
            $next = array_merge($grade, self::feedbackSummary($grade),
                ['feedbackApproved' => true, 'feedbackApprovedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'feedbackApprovedBy' => $teacherId]);
            // Compare-and-set: a score saved in the meantime is never overwritten.
            $updated = $wpdb->query($wpdb->prepare("UPDATE {$base}sessions SET teacher_grade = %s, reviewed_at = %s WHERE id = %d AND teacher_grade = %s",
                wp_json_encode($next, JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s'), $row['id'], $row['teacher_grade']));
            if ($updated === false) {
                return Store::dbError();
            }
            $approved += $updated ? 1 : 0;
            $results[] = self::outcome($student, $updated ? 'done' : 'failed', $updated ? '' : '다른 저장과 겹침 · 다시 시도해 주세요');
        }
        return ['approved' => $approved, 'results' => $results];
    }

    /**
     * D-016: data for 학생별 보고서 출력. Teacher-only: it includes unpublished and unapproved content,
     * and every sheet carries its approval and publication state.
     */
    public static function sheets(int $assignmentId, int $teacherId, int $target, mixed $studentIds = null): array|WP_Error
    {
        global $wpdb;
        $students = $studentIds === null ? null : self::students($studentIds);
        $progress = is_wp_error($students) ? $students : self::progress($assignmentId, $teacherId, ['target' => $target]);
        if (is_wp_error($progress)) {
            return $progress;
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $filter = $target ? $wpdb->prepare(' AND s.target_id=%d', $target) : '';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT s.student_id, s.grade, s.teacher_grade, s.published_grade, s.reviewed_at, s.finished_at, s.note_record
            FROM {$base}sessions s WHERE s.assignment_id = %d {$filter} AND {$latest}", $assignmentId), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        $byStudent = array_column($rows, null, 'student_id');
        $notes = [];
        foreach ($rows as $row) {
            $notes[$row['student_id']] = (string) ((json_decode($row['note_record'] ?? '', true) ?: [])['text'] ?? '');
        }
        $wanted = $students === null ? null : array_fill_keys($students, true);
        $sheets = [];
        foreach ($progress['students'] as $student) {
            $row = $byStudent[$student['studentId']] ?? null;
            if (!$row || ($wanted !== null && !isset($wanted[$student['studentId']]))) {
                continue;
            }
            $teacher = self::decode($row['teacher_grade']);
            $grade = $teacher ?? self::decode($row['grade']);
            // Without a selection, print students with a submission or a grade.
            if ($wanted === null && $grade === null && $student['status'] !== 'graded') {
                continue;
            }
            $sheets[] = ['studentId' => $student['studentId'], 'name' => $student['name'], 'target' => $student['target'],
                'attempt' => $student['attempt'], 'status' => $student['status'],
                'total' => $grade['total'] ?? null, 'max' => $grade['max'] ?? null,
                'assessmentStatus' => $grade['assessmentStatus'] ?? null, 'complete' => $grade['complete'] ?? ($grade !== null),
                'items' => array_map(static fn (array $item): array => ['label' => $item['label'] ?? '', 'score' => $item['score'] ?? null, 'max' => $item['max'] ?? null]
                    + array_intersect_key($item, array_flip(['assessmentState', 'evidenceStatus', 'baseScoreApplied', 'baseScoreReason'])),
                    $grade['items'] ?? []),
                'summary' => self::feedbackSummary($grade),
                'scoreApproved' => $teacher !== null && (($teacher['mode'] ?? '') !== 'socratic' || self::gradeComplete($teacher)), 'feedbackApproved' => $teacher !== null && self::feedbackApproved($teacher),
                'release' => $student['release'], 'publishedFeedback' => $student['publishedFeedback'],
                // D-017: the teacher sheet carries 특기사항 whatever its approval, with its approval and publication state.
                'note' => ['text' => $notes[$student['studentId']] ?? '', 'state' => $student['note']['state'] ?? 'none',
                    'approved' => ($student['note']['state'] ?? '') === 'approved', 'published' => $student['note']['published'] ?? false]];
        }
        return ['title' => $progress['assignment']['title'], 'sheets' => $sheets];
    }

    /** Grades a few deadline-stopped conversations per request so a long class never hits a request timeout. */
    /**
     * AI grading of finished or closed attempts. With $close the teacher also ends unfinished attempts first, so
     * an assessment without a deadline can be graded with the dialogue so far.
     */
    public static function finalize(int $assignmentId, int $teacherId, mixed $studentIds, bool $close = false): array|WP_Error
    {
        $students = self::students($studentIds);
        $assignment = is_wp_error($students) ? $students : Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        $results = [];
        foreach (array_slice($students, 0, self::FINALIZE_BATCH) as $student) {
            if ($close) {
                $stopped = Store::teacherStop($assignmentId, $student);
                if (is_wp_error($stopped) || $stopped === 'busy') {
                    $results[] = ['studentId' => $student, 'result' => is_wp_error($stopped) ? 'failed' : 'busy'];
                    continue;
                }
            }
            $outcome = Store::finalize($assignmentId, $student);
            $results[] = ['studentId' => $student, 'result' => is_wp_error($outcome) ? 'failed' : $outcome];
        }
        return ['results' => $results, 'remaining' => array_slice($students, self::FINALIZE_BATCH)];
    }

    /**
     * Class view by learning content. Counts use teacher-confirmed results; unconfirmed AI readings are
     * reported separately. Student names are never part of this view.
     */
    public static function analysis(int $assignmentId, int $teacherId, int $targetId = 0): array|WP_Error
    {
        global $wpdb;
        $assignment = Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT s.target_id, s.status, s.grade, s.teacher_grade, s.ledger, s.reflection, t.label
            FROM {$base}sessions s LEFT JOIN {$base}targets t ON t.id = s.target_id WHERE s.assignment_id = %d AND {$latest}", $assignmentId), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        if ($targetId > 0) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => (int) $row['target_id'] === $targetId));
        }
        $policy = Store::policy($assignment);
        $socraticAnalysis = Store::isSocratic($assignment);
        $units = array_values(array_filter(Authoring::content($assignment)['units'], static fn (array $unit): bool => !$unit['public']));
        $empty = ['correct' => 0, 'partial' => 0, 'misconception' => 0, 'out_of_scope' => 0, 'none' => 0];
        $unitRows = [];
        foreach ($units as $unit) {
            $unitRows[$unit['id']] = ['id' => $unit['id'], 'title' => $unit['title'], 'kind' => $unit['kind'], 'core' => $unit['core'],
                'counts' => $empty, 'pending' => 0];
        }
        $misconceptions = [];
        $candidates = [];
        $criteria = [];
        $criterionEvidence = [];
        foreach ($policy['criteria'] as $criterion) {
            $criteria[$criterion['label']] = ['label' => $criterion['label'], 'max' => $criterion['max'], 'scores' => [],
                'distribution' => array_fill_keys(array_column($criterion['levels'], 'score'), 0)];
            $criterionEvidence[$criterion['label']] = ['label' => $criterion['label'], 'confirmedObserved' => 0, 'confirmedBase' => 0, 'pending' => 0];
        }
        $groups = [];
        $targetRows = [];
        $reflections = [];
        $confirmed = 0;
        $graded = 0;
        foreach ($rows as $row) {
            if ($row['reflection'] !== null && trim($row['reflection']) !== '') {
                $reflections[] = $row['reflection'];
            }
            if ($row['status'] !== 'graded') {
                continue;
            }
            $graded++;
            $teacher = $row['teacher_grade'] !== null ? json_decode($row['teacher_grade'], true) : null;
            $ledger = $row['ledger'] !== null ? json_decode($row['ledger'], true) : null;
            if (!$teacher || (($teacher['mode'] ?? '') === 'socratic' && !self::gradeComplete($teacher))) {
                if ($socraticAnalysis) {
                    foreach ($criterionEvidence as &$entry) { ++$entry['pending']; }
                    unset($entry);
                }
                foreach ($ledger['units'] ?? [] as $id => $verdict) {
                    if (isset($unitRows[$id])) {
                        $unitRows[$id]['pending']++;
                    }
                }
                continue;
            }
            $confirmed++;
            $label = $row['label'] ?: '대상 없음';
            $groups[$label]['scores'][] = $teacher['total'];
            foreach ($teacher['items'] as $item) {
                if (isset($criteria[$item['label']])) {
                    $criteria[$item['label']]['scores'][] = $item['score'];
                    if (array_key_exists($item['score'], $criteria[$item['label']]['distribution'])) {
                        $criteria[$item['label']]['distribution'][$item['score']]++;
                    }
                    if ($socraticAnalysis) {
                        ++$criterionEvidence[$item['label']][!empty($item['baseScoreApplied']) ? 'confirmedBase' : 'confirmedObserved'];
                    }
                }
            }
            if ($socraticAnalysis) { continue; }
            if (!is_array($ledger)) {
                continue;
            }
            foreach ($ledger['targets'] ?? [] as $id => $state) {
                if (($state['status'] ?? 'open') === 'open') {
                    continue;
                }
                $row = $targetRows[$id] ?? ['id' => $id, 'students' => 0, 'level3' => 0, 'transferred' => 0, 'misconception' => 0, 'revised' => 0, 'support' => 0];
                $row['students']++;
                $row['level3'] += ($state['level'] ?? 0) >= 3 ? 1 : 0;
                $row['transferred'] += !empty($state['transferred']) ? 1 : 0;
                $row['misconception'] += !empty($state['misconception']) ? 1 : 0;
                $row['revised'] += !empty($state['revised']) ? 1 : 0;
                $row['support'] += max(array_merge([1], array_column(array_filter($ledger['answers'] ?? [], static fn ($a) => ($a['target'] ?? '') === $id), 'support')));
                $targetRows[$id] = $row;
            }
            foreach ($unitRows as $id => &$unitRow) {
                $verdict = $ledger['units'][$id]['verdict'] ?? 'none';
                $unitRow['counts'][array_key_exists($verdict, $empty) ? $verdict : 'none']++;
            }
            unset($unitRow);
            foreach ($ledger['misconceptions'] ?? [] as $id => $seen) {
                $misconceptions[$id]['students'] = ($misconceptions[$id]['students'] ?? 0) + 1;
                foreach ($seen['quotes'] ?? [] as $quote) {
                    if (($quote['quote'] ?? '') !== '' && count($misconceptions[$id]['samples'] ?? []) < 3) {
                        $misconceptions[$id]['samples'][] = $quote['quote'];
                    }
                }
            }
            $once = [];
            foreach ($ledger['newMisconceptions'] ?? [] as $item) {
                $key = AssignmentInput::comparable($item['text']);
                if ($key !== '' && !isset($once[$key])) {
                    $once[$key] = true;
                    $candidates[$key]['text'] ??= $item['text'];
                    $candidates[$key]['students'] = ($candidates[$key]['students'] ?? 0) + 1;
                }
            }
        }
        $titles = array_column($units, 'title', 'id');
        $average = static fn (array $values): ?float => $values ? round(array_sum($values) / count($values), 1) : null;
        $misconceptionRows = [];
        foreach ($misconceptions as $id => $item) {
            if (isset($titles[$id])) {
                $misconceptionRows[] = ['id' => $id, 'title' => $titles[$id], 'students' => $item['students'], 'samples' => $item['samples'] ?? []];
            }
        }
        usort($misconceptionRows, static fn (array $a, array $b): int => $b['students'] <=> $a['students']);
        $candidates = array_values(array_filter($candidates, static fn (array $item): bool => $item['students'] >= 2));
        usort($candidates, static fn (array $a, array $b): int => $b['students'] <=> $a['students']);
        $settings = json_decode((string) ($assignment['settings'] ?? '{}'), true) ?: [];
        $plan = Authoring::engineBlueprint($assignment);
        $planTargets = $plan && !$socraticAnalysis ? AdaptiveAI::targets($plan, $policy['criteria']) : [];
        $targetRows = array_values(array_map(static fn (array $row): array => $row + ['label' => $planTargets[$row['id']]['label'] ?? '',
            'aim' => $planTargets[$row['id']]['aim'] ?? '', 'averageSupport' => $row['students'] ? round($row['support'] / $row['students'], 1) : null], $targetRows));
        return ['students' => ['total' => count($rows), 'graded' => $graded, 'confirmed' => $confirmed], 'targets' => $targetRows,
            'unitAnalysisAvailable' => !$socraticAnalysis, 'criterionEvidence' => $socraticAnalysis ? array_values($criterionEvidence) : [],
            'units' => array_values($unitRows), 'misconceptions' => $misconceptionRows, 'candidates' => array_slice($candidates, 0, 10),
            'criteria' => array_values(array_map(static fn (array $item): array => ['label' => $item['label'], 'max' => $item['max'],
                'average' => $average($item['scores']), 'distribution' => array_map(static fn ($score, $count): array => ['score' => (int) $score, 'count' => $count],
                    array_keys($item['distribution']), $item['distribution'])], $criteria)),
            'groups' => array_map(static fn (string $label, array $item): array => ['label' => $label, 'students' => count($item['scores']),
                'average' => $average($item['scores'])], array_keys($groups), $groups),
            'max' => array_sum(array_column($policy['criteria'], 'max')), 'reflections' => $reflections, 'summary' => $settings['summary'] ?? null];
    }

    /** Generates and stores the next-class summary from the aggregate counts. */
    public static function summary(int $assignmentId, int $teacherId): array|WP_Error
    {
        global $wpdb;
        $analysis = self::analysis($assignmentId, $teacherId);
        $assignment = is_wp_error($analysis) ? $analysis : Authoring::own($assignmentId, $teacherId);
        if (is_wp_error($assignment)) {
            return $assignment;
        }
        if ($analysis['students']['confirmed'] < 1) {
            return self::invalid('교사가 확정한 결과가 있어야 요약을 만들 수 있습니다.', 409);
        }
        $result = AuthoringAI::summary($assignment, $analysis);
        if (is_wp_error($result)) {
            return $result;
        }
        $settings = json_decode((string) ($assignment['settings'] ?? '{}'), true) ?: [];
        $settings['summary'] = ['lines' => $result['lines'], 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'students' => $analysis['students']['confirmed']];
        if ($wpdb->update($wpdb->prefix . 'oj_essay_assignments', ['settings' => wp_json_encode($settings, JSON_UNESCAPED_UNICODE)],
            ['id' => $assignmentId, 'teacher_id' => $teacherId]) === false) {
            return Store::dbError();
        }
        return self::analysis($assignmentId, $teacherId);
    }

    private static function cell(mixed $value): string
    {
        $text = (string) $value;
        // Spreadsheet programs evaluate a leading formula character.
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@'], true) && !is_numeric($text)) {
            $text = "'" . $text;
        }
        return '"' . str_replace('"', '""', $text) . '"';
    }

    /** Scores for a spreadsheet. Answers are never included. Downloading neither saves nor publishes anything. */
    public static function scores(int $assignmentId, int $teacherId, bool $confirmedOnly, int $targetId = 0): array|WP_Error
    {
        $progress = self::progress($assignmentId, $teacherId);
        if (is_wp_error($progress)) {
            return $progress;
        }
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT s.student_id, s.grade, s.teacher_grade FROM {$base}sessions s
            WHERE s.assignment_id = %d AND {$latest}", $assignmentId), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        $grades = [];
        foreach ($rows as $row) {
            $grades[(int) $row['student_id']] = [self::decode($row['grade']), self::decode($row['teacher_grade'])];
        }
        $labels = array_column($progress['assignment']['rubric'], 'label');
        $header = ['이름', '아이디', '대상', '회차', '상태', 'AI 총점', '교사 확정 총점'];
        foreach ($labels as $label) {
            $header[] = $label . ' (확정)';
        }
        $header[] = '공개';
        $names = ['assigned' => '시작 전', 'missed' => '미응시', 'active' => '응시 중', 'pending' => '처리 대기', 'processing' => '처리 중', 'graded' => '응시 완료'];
        $lines = [implode(',', array_map([self::class, 'cell'], $header))];
        foreach ($progress['students'] as $student) {
            [$ai, $teacher] = $grades[$student['studentId']] ?? [null, null];
            $pending = ($teacher['mode'] ?? '') === 'socratic' && !self::gradeComplete($teacher);
            $display = $teacher ?? $ai;
            $stateLabel = $names[$student['status']] ?? $student['status'];
            if (($display['mode'] ?? '') === 'socratic') {
                $stateLabel .= !self::gradeComplete($display) ? ' · 판정 유보' : (!empty($display['baseScoreCount']) ? ' · 시간 종료 기본점수 포함' : '');
            }
            if ($pending) { $teacher = null; }
            if (($confirmedOnly && $teacher === null) || ($targetId > 0 && $student['targetId'] !== $targetId)) {
                continue;
            }
            $scores = array_column($teacher['items'] ?? [], 'score', 'label');
            $line = [$student['name'], $student['login'], $student['target'], $student['attempt'], $stateLabel,
                $confirmedOnly ? '' : ($ai['total'] ?? ''), $teacher['total'] ?? ''];
            foreach ($labels as $label) {
                $line[] = $scores[$label] ?? '';
            }
            $line[] = in_array($student['release'], ['published', 'stale'], true) ? '공개' : '';
            $lines[] = implode(',', array_map([self::class, 'cell'], $line));
        }
        $title = preg_replace('/[\\\\\/:*?"<>|\s]+/u', '_', $progress['assignment']['title']);
        return ['filename' => mb_substr($title, 0, 60, 'UTF-8') . '_점수.csv', 'content' => implode("\r\n", $lines) . "\r\n"];
    }
}
