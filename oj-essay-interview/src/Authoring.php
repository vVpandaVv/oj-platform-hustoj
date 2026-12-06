<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use WP_Error;

/**
 * Steps 1-3 of the teacher workflow: learning content, goals and rubric, and the interview design.
 * Each step is confirmed in order. Changing an earlier step keeps later input but withdraws later
 * confirmations, and a deployed assessment is read-only so recipients always share one policy.
 */
final class Authoring
{
    public const STEPS = ['draft' => 0, 'content_confirmed' => 1, 'criteria_confirmed' => 2, 'design_approved' => 3, 'deployed' => 4];

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'oj_essay_assignments';
    }

    private static function invalid(string $message, int $status = 400, string $code = 'essay_invalid'): WP_Error
    {
        return new WP_Error($code, $message, ['status' => $status]);
    }

    private static function stale(): WP_Error
    {
        return self::invalid('다른 창에서 이 평가가 먼저 저장되었습니다. 최신 내용을 다시 불러온 뒤 수정해 주세요.', 409, 'essay_revision');
    }

    private static function json(mixed $value): string
    {
        return wp_json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private static function decode(?string $value, mixed $fallback): mixed
    {
        $decoded = $value === null ? null : json_decode($value, true);
        return $decoded ?? $fallback;
    }

    public static function own(int $assignmentId, int $teacherId, bool $lock = false): array|WP_Error
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d AND teacher_id = %d' . ($lock ? ' FOR UPDATE' : ''),
            $assignmentId, $teacherId), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        return $row ?: Store::missing();
    }

    public static function content(array $row): array
    {
        $map = self::decode($row['content_map'] ?? null, []);
        return ['materials' => self::decode($row['materials'] ?? null, []), 'units' => $map['units'] ?? [],
            'outOfScope' => $map['outOfScope'] ?? ''];
    }

    public static function create(int $teacherId, string $title, mixed $persona = AssignmentInput::DEFAULT_PERSONA): array|WP_Error
    {
        global $wpdb;
        if (!AssignmentInput::validText($title, 200)) {
            return self::invalid('평가 이름을 200자 이내로 입력해 주세요.');
        }
        $persona = AssignmentInput::persona($persona);
        if (is_wp_error($persona)) {
            return $persona;
        }
        $now = gmdate('Y-m-d H:i:s');
        $saved = $wpdb->insert(self::table(), [
            'teacher_id' => $teacherId, 'title' => trim($title), 'topic' => '', 'question_limit' => 0, 'student_count' => 0,
            'rubric' => self::json(['criteria' => [], 'material' => '', 'aids' => [], 'helpEnabled' => false,
                'dialoguePolicy' => AssignmentInput::socraticPolicy()] + $persona),
            'status' => 'draft', 'mode' => 'socratic', 'materials' => '[]', 'content_map' => self::json(['units' => [], 'outOfScope' => '']),
            'settings' => self::json(['engine' => 3]), 'revision' => 0, 'archived' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
        return $saved ? self::detail((int) $wpdb->insert_id, $teacherId) : Store::dbError();
    }

    /** A new draft that starts from a saved content set. */
    public static function createFrom(int $teacherId, string $title, string $libraryId, mixed $persona = AssignmentInput::DEFAULT_PERSONA): array|WP_Error
    {
        $item = Library::item($teacherId, $libraryId);
        if (is_wp_error($item)) {
            return $item;
        }
        $draft = self::create($teacherId, $title !== '' ? $title : $item['title'], $persona);
        return is_wp_error($draft) ? $draft : self::import($draft['id'], $teacherId, $libraryId);
    }

    /** Copies everything a teacher authored, including confirmations. Recipients, sessions and scores stay with the original. */
    public static function copy(int $assignmentId, int $teacherId): array|WP_Error
    {
        global $wpdb;
        $row = self::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $now = gmdate('Y-m-d H:i:s');
        $status = $row['status'] === 'deployed' ? 'design_approved' : $row['status'];
        $policy = Store::policy($row);
        $designed = in_array($row['mode'], ['adaptive', 'socratic'], true) ? self::blueprintOf($row) !== null
            : Store::hasCoreQuestions($policy['criteria']) && ($row['mode'] === 'fixed' || self::blueprintOf($row) !== null);
        if ($status === 'design_approved' && (!$designed || !isset($policy['tone']))) {
            $status = Store::hasLevels($policy['criteria']) ? 'criteria_confirmed' : 'content_confirmed';
        }
        $title = mb_substr($row['title'] !== '' ? $row['title'] : $row['topic'], 0, 190, 'UTF-8') . ' 복사본';
        $saved = $wpdb->insert(self::table(), [
            'teacher_id' => $teacherId, 'title' => $title, 'topic' => $row['topic'], 'rubric' => self::json($policy + AssignmentInput::DEFAULT_PERSONA),
            'question_limit' => $row['question_limit'], 'student_count' => 0, 'status' => $status, 'mode' => $row['mode'],
            'materials' => $row['materials'] ?? '[]', 'content_map' => $row['content_map'] ?? self::json(['units' => [], 'outOfScope' => '']),
            'settings' => self::json(['engine' => $row['mode'] === 'socratic' ? 3 : 2] + (is_array(self::decode($row['settings'] ?? null, [])) ? self::decode($row['settings'] ?? null, []) : [])),
            'blueprint' => $row['blueprint'] ?? null, 'revision' => 0, 'archived' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if (!$saved) {
            return Store::dbError();
        }
        $copyId = (int) $wpdb->insert_id;
        Figures::copy((int) $row['id'], $copyId);
        return self::detail($copyId, $teacherId);
    }

    /**
     * Rebuilds the engine's private material after a figure changed. A figure is step-1 content, so a
     * confirmed assessment returns to draft (later input is kept). Returns the new status.
     */
    public static function refreshMaterial(array $row): string|WP_Error
    {
        global $wpdb;
        $policy = Store::policy($row);
        $content = self::content($row);
        $material = trim(AssignmentInput::engineMaterial($content['materials'], $content['units'], $content['outOfScope']) . "\n\n" . Figures::material((int) $row['id']));
        if ($material === $policy['material']) {
            return $row['status'];
        }
        $policy['material'] = $material;
        $status = $row['status'] === 'deployed' ? 'deployed' : 'draft';
        $updated = $wpdb->update(self::table(), ['rubric' => self::json($policy), 'status' => $status, 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['id' => $row['id'], 'teacher_id' => $row['teacher_id']]);
        return $updated === false ? Store::dbError() : $status;
    }

    public static function settings(array $row): array
    {
        $saved = self::decode($row['settings'] ?? null, []);
        $saved = is_array($saved) ? $saved : [];
        return array_intersect_key($saved, AssignmentInput::SETTINGS) + AssignmentInput::SETTINGS + ['engine' => (int) ($saved['engine'] ?? 1)];
    }

    /**
     * Fixed mode runs on the same interview engine: each teacher question is one target that every student
     * answers in the teacher's words, with the teacher's follow-up and fixed probes when the answer falls short.
     */
    public static function fixedBlueprint(array $criteria, array $units = []): array
    {
        $misconceptions = array_column(array_filter($units, static fn (array $unit): bool => $unit['kind'] === 'misconception'), 'id');
        $rows = [];
        foreach ($criteria as $index => $criterion) {
            $targets = [];
            foreach ($criterion['coreQuestions'] ?? [] as $number => $pair) {
                $targets[] = ['id' => 'c' . ($index + 1) . 't' . ($number + 1), 'aim' => 'explain', 'units' => $criterion['units'] ?? [],
                    'evidence' => $criterion['goal'] ?? '', 'question' => $pair['question'], 'followUp' => $pair['followUp'] ?? ''];
            }
            $rows[] = ['targets' => $targets, 'openers' => array_column($criterion['coreQuestions'] ?? [], 'question'), 'misconceptions' => $misconceptions];
        }
        return ['criteria' => $rows];
    }

    /** The plan the interview engine follows, or null for assessments that still use the 1.x engine. */
    public static function engineBlueprint(array $row): ?array
    {
        $mode = $row['mode'] ?? 'fixed';
        if ($mode === 'socratic') {
            return self::blueprintOf($row);
        }
        if ($mode !== 'fixed') {
            return self::blueprintOf($row);
        }
        $policy = Store::policy($row);
        if ((self::settings($row)['engine'] ?? 1) < 2 || !Store::hasCoreQuestions($policy['criteria'])) {
            return null;
        }
        return self::fixedBlueprint($policy['criteria'], self::content($row)['units']);
    }

    public static function blueprintOf(array $row): ?array
    {
        $blueprint = self::decode($row['blueprint'] ?? null, null);
        return is_array($blueprint) ? $blueprint : null;
    }

    /** Assessment options can change at any time, including after deployment. */
    public static function saveSettings(int $assignmentId, int $teacherId, mixed $input): array|WP_Error
    {
        global $wpdb;
        $row = self::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $settings = AssignmentInput::assessmentSettings($input, self::settings($row));
        if (is_wp_error($settings)) {
            return $settings;
        }
        $merged = self::decode($row['settings'] ?? null, []);
        $merged = (is_array($merged) ? $merged : []);
        $merged = array_merge($merged, $settings);
        if ($wpdb->update(self::table(), ['settings' => self::json($merged)], ['id' => $assignmentId, 'teacher_id' => $teacherId]) === false) {
            return Store::dbError();
        }
        return self::detail($assignmentId, $teacherId);
    }

    /** Copies a saved content set or rubric into an assessment that is not deployed yet. */
    public static function import(int $assignmentId, int $teacherId, string $libraryId): array|WP_Error
    {
        $row = self::own($assignmentId, $teacherId);
        $item = Library::item($teacherId, $libraryId);
        if (is_wp_error($row) || is_wp_error($item)) {
            return is_wp_error($row) ? $row : $item;
        }
        $payload = $item['payload'];
        if ($item['kind'] === 'content') {
            return self::saveContent($assignmentId, $teacherId, ['title' => $row['title'] !== '' ? $row['title'] : $item['title'],
                'topic' => $payload['topic'] ?? '', 'materials' => $payload['materials'] ?? [], 'units' => $payload['units'] ?? [],
                'outOfScope' => $payload['outOfScope'] ?? '', 'helpEnabled' => (bool) ($payload['helpEnabled'] ?? false), 'revision' => (int) $row['revision']]);
        }
        return self::saveCriteria($assignmentId, $teacherId, ['rubric' => $payload['rubric'] ?? [], 'revision' => (int) $row['revision']]);
    }

    /** AI drafts for steps 1-3. The result is shown to the teacher and saved only through the normal step. */
    public static function draft(int $assignmentId, int $teacherId, string $kind, array $body): array|WP_Error
    {
        $row = self::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($row['status'] === 'deployed') {
            return self::invalid('배포한 평가는 고칠 수 없습니다. 복제해서 새 평가로 고쳐 주세요.', 409, 'essay_locked');
        }
        if ($kind === 'rubric' && (array_key_exists('standards', $body) || array_key_exists('learningGoals', $body))) {
            $policy = Store::policy($row);
            $goals = AssignmentInput::goals($body + ['learningGoals'=>$policy['learningGoals'] ?? [], 'standards'=>$policy['standards'] ?? []]);
            if (is_wp_error($goals)) { return $goals; }
            $row['rubric'] = self::json($goals + $policy);
        }
        return match ($kind) {
            'units' => AuthoringAI::extractUnits($row),
            'rubric' => AuthoringAI::draftRubric($row),
            'blueprint' => ($body['mode'] ?? $row['mode']) === 'socratic' ? AuthoringAI::socraticPlan($row)
                : AuthoringAI::blueprint($row, in_array($body['mode'] ?? '', ['hybrid', 'adaptive'], true) ? $body['mode'] : 'adaptive'),
            default => Store::missing(),
        };
    }

    /**
     * "직접 해 보기": the teacher answers as a student against the current (possibly unsaved) design.
     * Nothing is stored. The private analysis is returned so the teacher can see how answers were read.
     */
    public static function rehearse(int $assignmentId, int $teacherId, array $body): array|WP_Error
    {
        $row = self::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $mode = $body['mode'] ?? 'adaptive';
        if (!in_array($mode, AssignmentInput::MODES, true)) {
            return self::invalid('문답 방식을 확인해 주세요.');
        }
        $policy = Store::policy($row);
        $content = self::content($row);
        if ($mode === 'socratic') {
            return self::rehearseSocratic($row, $policy, $content, $body);
        }
        $limit = is_int($body['limit'] ?? null) ? max(2, min(AssignmentInput::MAX_QUESTIONS, $body['limit'])) : (int) $row['question_limit'];
        if ($mode !== 'adaptive') {
            $questions = $body['questions'] ?? array_map(static fn ($c): array => $c['coreQuestions'] ?? [], $policy['criteria']);
            $criteria = self::designCriteria($policy, $questions, $limit);
            if (is_wp_error($criteria)) {
                return $criteria;
            }
            $policy['criteria'] = $criteria;
        }
        $blueprint = $mode === 'fixed' ? self::fixedBlueprint($policy['criteria'], $content['units'])
            : AssignmentInput::blueprint($body['blueprint'] ?? null, $policy['criteria'], $content['units'], $policy['material'], 'draft');
        $messages = $body['messages'] ?? [];
        if (is_wp_error($blueprint)) {
            return $blueprint;
        }
        if (!is_array($messages) || !array_is_list($messages) || count($messages) > 2 * AssignmentInput::MAX_QUESTIONS) {
            return self::invalid('연습 대화를 다시 시작해 주세요.');
        }
        foreach ($messages as $i => $message) {
            if (!is_array($message) || !in_array($message['role'] ?? '', ['assistant', 'student'], true) || !AssignmentInput::validText($message['text'] ?? null, 6000)) {
                return self::invalid('연습 대화를 다시 시작해 주세요.');
            }
            $text = $message['role'] === 'assistant' ? ($message['canonicalText'] ?? $message['text']) : $message['text'];
            if (!AssignmentInput::validText($text, 6000)) {
                return self::invalid('연습 대화를 다시 시작해 주세요.');
            }
            $messages[$i] = ['role' => $message['role'], 'text' => $text];
        }
        if (!InterviewAI::available() && $messages) {
            return self::invalid('AI 작업이 배정되지 않아 직접 해 보기를 할 수 없습니다.', 409, 'essay_ai_unavailable');
        }
        try {
            if ($messages) {
                $ledger = $body['ledger'] ?? null;
                if (!is_array($ledger)) {
                    return self::invalid('연습 대화를 다시 시작해 주세요.');
                }
                $result = AdaptiveAI::next(['policy' => $policy, 'blueprint' => $blueprint, 'mode' => $mode, 'units' => $content['units'],
                    'limit' => $limit, 'topic' => $row['topic'], 'materials' => $content['materials'], 'outOfScope' => $content['outOfScope']], $messages, $ledger);
            } else {
                $result = AdaptiveAI::start($policy, $blueprint, $mode);
            }
            if (isset($result['question'])) {
                $result['canonicalQuestion'] = $result['question'];
                $result['question'] = TeacherPersona::question($result['question'], $policy['tone'] ?? '');
            }
            return $result;
        } catch (\Throwable) {
            return self::invalid('AI 응답을 받지 못했습니다. 다시 시도해 주세요.', 503, 'essay_ai_draft');
        }
    }

    /** Apply the same draft questions and safeguards for rehearsal and approval. */
    private static function designCriteria(array $policy, mixed $questions, ?int $requiredLimit): array|WP_Error
    {
        if (!is_array($questions) || !array_is_list($questions) || count($questions) !== count($policy['criteria'])) {
            return self::invalid('항목마다 질문 목록을 확인해 주세요.');
        }
        $criteria = [];
        foreach ($policy['criteria'] as $index => $criterion) {
            unset($criterion['coreQuestions']);
            $pairs = $questions[$index];
            if (!is_array($pairs) || !array_is_list($pairs)) {
                return self::invalid('항목마다 질문 목록을 확인해 주세요.');
            }
            $pairs = array_values(array_filter($pairs, static fn ($pair) => !is_array($pair)
                || trim((string) ($pair['question'] ?? '')) !== '' || trim((string) ($pair['followUp'] ?? '')) !== ''));
            if ($pairs) {
                $criterion['coreQuestions'] = $pairs;
            } elseif ($requiredLimit !== null) {
                return self::invalid($criterion['label'] . ' 항목에 모든 학생에게 물을 질문을 하나 이상 입력해 주세요.');
            }
            $criteria[] = $criterion;
        }
        $criteria = AssignmentInput::rubric($criteria, $requiredLimit);
        if (is_wp_error($criteria)) {
            return $criteria;
        }
        $checked = AssignmentInput::validateQuestions($policy['material'], $criteria);
        return is_wp_error($checked) ? $checked : $criteria;
    }

    public static function personaPreview(int $assignmentId, int $teacherId, mixed $questions): array|WP_Error
    {
        $row = self::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        if (!is_array($questions) || !array_is_list($questions) || count($questions) > 128) {
            return self::invalid('미리 볼 질문 목록을 확인해 주세요.');
        }
        $tone = Store::policy($row)['tone'] ?? '';
        $display = [];
        foreach ($questions as $question) {
            if (!AssignmentInput::validText($question, 500)) {
                return self::invalid('미리 볼 질문을 500자 이내로 입력해 주세요.');
            }
            $display[] = TeacherPersona::question($question, $tone);
        }
        return ['questions' => $display];
    }

    public static function archive(int $assignmentId, int $teacherId, bool $archived): array|WP_Error
    {
        global $wpdb;
        $row = self::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $updated = $wpdb->update(self::table(), ['archived' => (int) $archived, 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['id' => $assignmentId, 'teacher_id' => $teacherId, 'archived' => (int) !$archived]);
        if ($updated === false) {
            return Store::dbError();
        }
        if ($updated > 0) {
            self::auditArchive($assignmentId, $teacherId, $archived);
        }
        return self::detail($assignmentId, $teacherId);
    }

    private static function auditArchive(int $assignmentId, int $teacherId, bool $archived): void
    {
        $event = $archived ? 'oj_essay_interview.archived' : 'oj_essay_interview.restored';
        $record = ['assignment_id' => $assignmentId, 'actor_user_id' => $teacherId];
        if (function_exists('oj_log_audit_event')) {
            try {
                oj_log_audit_event($event, $archived ? '논술 평가 보관' : '논술 평가 보관 해제', $record, 'info');
                return;
            } catch (\Throwable) {
                // The archive is already saved. Use the server log when the optional logger is unavailable.
            }
        }
        error_log($event . ' ' . self::json($record));
    }

    /** Teacher list with the counts that decide which step opens first. */
    public static function listing(int $teacherId, bool $archived): array|WP_Error
    {
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$base}assignments WHERE teacher_id = %d AND archived = %d ORDER BY id DESC",
            $teacherId, (int) $archived), ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        if (!$rows) {
            return [];
        }
        $ids = implode(',', array_map('intval', array_column($rows, 'id')));
        $counts = self::counts($ids);
        $targets = $wpdb->get_results("SELECT id, assignment_id, label, context_type, context_id FROM {$base}targets WHERE assignment_id IN ({$ids}) ORDER BY id", ARRAY_A);
        if (is_wp_error($counts) || $wpdb->last_error) {
            return Store::dbError();
        }
        $submitted = DeploymentReport::submittedByTarget($teacherId, $targets);
        if (is_wp_error($submitted)) { return $submitted; }
        $labels = $groupLabels = $receipts = [];
        foreach ($targets as $target) {
            $labels[$target['assignment_id']][] = $target['label'];
            if (in_array($target['context_type'], ['class', 'group'], true)) {
                $groupLabels[$target['assignment_id']][] = $target['label'];
            }
            if (isset($submitted[$target['id']])) {
                $receipts[$target['assignment_id']][] = ['id'=>(int)$target['id'], 'label'=>$target['label'], 'submitted'=>$submitted[$target['id']]];
            }
        }
        $items = [];
        foreach ($rows as $row) {
            $count = $counts[$row['id']] ?? self::emptyCounts();
            $items[] = ['id' => (int) $row['id'], 'title' => $row['title'] !== '' ? $row['title'] : $row['topic'], 'status' => $row['status'],
                'archived' => (bool) $row['archived'], 'targets' => array_values(array_unique($labels[$row['id']] ?? [])),
                'groups' => array_values(array_unique($groupLabels[$row['id']] ?? [])),
                'receipts'=>$receipts[$row['id']] ?? [], 'counts' => $count, 'nextStep' => self::nextStep($row['status'], $count), 'updatedAt' => Store::stamp($row['updated_at'] ?? $row['created_at'])];
        }
        return $items;
    }

    private static function emptyCounts(): array
    {
        return ['students' => 0, 'notStarted' => 0, 'active' => 0, 'toGrade' => 0, 'toPublish' => 0, 'published' => 0];
    }

    /** Aggregates over each student's latest attempt. */
    public static function counts(string $ids): array|WP_Error
    {
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = Store::latestAttemptSql();
        $rows = $wpdb->get_results("SELECT s.assignment_id, COUNT(*) AS students,
                SUM(CASE WHEN s.status = 'assigned' THEN 1 ELSE 0 END) AS notStarted,
                SUM(CASE WHEN s.status IN ('active','pending','processing') THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN s.status = 'graded' AND s.teacher_grade IS NULL THEN 1 ELSE 0 END) AS toGrade,
                SUM(CASE WHEN s.teacher_grade IS NOT NULL AND (s.published_at IS NULL OR s.reviewed_at > s.published_at) THEN 1 ELSE 0 END) AS toPublish,
                SUM(CASE WHEN s.published_at IS NOT NULL THEN 1 ELSE 0 END) AS published
            FROM {$base}sessions s WHERE s.assignment_id IN ({$ids}) AND {$latest} GROUP BY s.assignment_id", ARRAY_A);
        if ($wpdb->last_error) {
            return Store::dbError();
        }
        $counts = [];
        foreach ($rows as $row) {
            $id = $row['assignment_id'];
            unset($row['assignment_id']);
            $counts[$id] = array_map('intval', $row);
        }
        return $counts;
    }

    private static function nextStep(string $status, array $count): string
    {
        return match (true) {
            $status === 'draft' => 'content',
            $status === 'content_confirmed' => 'goals',
            $status === 'criteria_confirmed' => 'design',
            $status === 'design_approved' => 'deploy',
            $count['toGrade'] > 0 => 'grading',
            $count['active'] > 0 => 'progress',
            $count['toPublish'] > 0 => 'release',
            default => 'progress',
        };
    }

    public static function detail(int $assignmentId, int $teacherId, bool $receiptDirectory = false): array|WP_Error
    {
        global $wpdb;
        $row = self::own($assignmentId, $teacherId);
        if (is_wp_error($row)) {
            return $row;
        }
        $base = $wpdb->prefix . 'oj_essay_';
        $counts = self::counts((string) (int) $row['id']);
        $targets = $wpdb->get_results($wpdb->prepare("SELECT t.id, t.context_type, t.context_id, t.label, t.opens_at, t.closes_at, t.participation_policy_revision,
            (SELECT COUNT(DISTINCT s.student_id) FROM {$base}sessions s WHERE s.target_id = t.id) AS students
            FROM {$base}targets t WHERE t.assignment_id = %d ORDER BY t.id", $assignmentId), ARRAY_A);
        if (is_wp_error($counts) || $wpdb->last_error) {
            return Store::dbError();
        }
        $policy = Store::policy($row);
        $content = self::content($row);
        $directory = [];
        if ($receiptDirectory && $row['status'] === 'deployed') {
            $receipts = DeploymentReport::submittedByTarget($teacherId, $targets);
            if (is_wp_error($receipts)) { return $receipts; }
            foreach ($targets as $t) {
                if (isset($receipts[$t['id']])) {
                    $directory[] = ['id'=>(int)$t['id'], 'label'=>$t['label'], 'students'=>(int)$t['students'], 'submitted'=>$receipts[$t['id']]];
                }
            }
        }
        return ['id' => (int) $row['id'], 'title' => $row['title'] !== '' ? $row['title'] : $row['topic'], 'topic' => $row['topic'],
            'status' => $row['status'], 'mode' => $row['mode'], 'archived' => (bool) $row['archived'], 'revision' => (int) $row['revision'],
            'limit' => $row['mode'] === 'socratic' ? null : (int) $row['question_limit'], 'durationMinutes' => (int) ($policy['durationMinutes'] ?? 0),
            'helpEnabled' => $policy['helpEnabled'], 'rubric' => $policy['criteria'],
            'learningGoals' => $policy['learningGoals'] ?? [], 'standards' => $policy['standards'] ?? [],
            'materials' => $content['materials'], 'units' => $content['units'], 'outOfScope' => $content['outOfScope'],
            'oralTasks' => $policy['oralTasks'] ?? null,
            'settings' => self::settings($row), 'persona' => array_intersect_key($policy, AssignmentInput::DEFAULT_PERSONA) + AssignmentInput::DEFAULT_PERSONA,
            'blueprint' => self::blueprintOf($row), 'aiAvailable' => InterviewAI::available(),
            'imageAi' => InterviewAI::imagesSupported(), 'figures' => is_array($figures = Figures::listing((int) $row['id'])) ? $figures : [],
            'summary' => self::decode($row['settings'] ?? null, [])['summary'] ?? null,
            'needsRubric' => !Store::hasLevels($policy['criteria']), 'hasQuestions' => Store::hasCoreQuestions($policy['criteria']),
            'counts' => $counts[$row['id']] ?? self::emptyCounts(),
            'targets' => array_map(static fn (array $target): array => ['id' => (int) $target['id'], 'type' => $target['context_type'],
                'contextId' => $target['context_id'], 'label' => $target['label'], 'opensAt' => Store::stamp($target['opens_at']),
                'closesAt' => Store::stamp($target['closes_at']), 'window' => Store::window($target), 'students' => (int) $target['students'],
                'participationPolicyRevision' => $target['participation_policy_revision']], $targets),
            'createdAt' => Store::stamp($row['created_at']), 'updatedAt' => Store::stamp($row['updated_at'] ?? $row['created_at'])]
            + ($receiptDirectory ? ['receipts'=>$directory] : [])
            + ($row['mode'] === 'socratic' ? ['dialoguePolicy'=>$policy['dialoguePolicy'] ?? AssignmentInput::socraticPolicy()] : []);
    }

    private static function editable(array $row, int $revision, string $minimum): ?WP_Error
    {
        if ($row['status'] === 'deployed') {
            return self::invalid('배포한 평가는 고칠 수 없습니다. 복제해서 새 평가로 고쳐 주세요.', 409, 'essay_locked');
        }
        if (self::STEPS[$row['status']] < self::STEPS[$minimum]) {
            return self::invalid('앞 단계를 먼저 확정해 주세요.', 409, 'essay_step');
        }
        return (int) $row['revision'] === $revision ? null : self::stale();
    }

    private static function save(array $row, array $changes): array|WP_Error
    {
        global $wpdb;
        $changes['revision'] = (int) $row['revision'] + 1;
        $changes['updated_at'] = gmdate('Y-m-d H:i:s');
        $updated = $wpdb->update(self::table(), $changes, ['id' => $row['id'], 'teacher_id' => $row['teacher_id'], 'revision' => $row['revision']]);
        if ($updated === false) {
            return Store::dbError();
        }
        return $updated ? self::detail((int) $row['id'], (int) $row['teacher_id']) : self::stale();
    }

    /** Lower the status to $ceiling when content changed, or raise it to $confirmed when the teacher confirmed. */
    private static function nextStatus(string $current, bool $changed, bool $confirm, string $ceiling, string $confirmed): string
    {
        if ($changed) {
            return $confirm ? $confirmed : $ceiling;
        }
        return $confirm && self::STEPS[$current] < self::STEPS[$confirmed] ? $confirmed : $current;
    }

    private static function revision(array $body): int|WP_Error
    {
        $revision = $body['revision'] ?? null;
        return is_int($revision) && $revision >= 0 ? $revision : self::invalid('평가를 다시 불러온 뒤 저장해 주세요.');
    }

    /** Step 1: named materials and teacher-checked content units. Term units marked public become student help. */
    public static function saveContent(int $assignmentId, int $teacherId, array $body): array|WP_Error
    {
        $row = self::own($assignmentId, $teacherId);
        $revision = self::revision($body);
        if (is_wp_error($row) || is_wp_error($revision)) {
            return is_wp_error($row) ? $row : $revision;
        }
        $blocked = self::editable($row, $revision, 'draft');
        $input = AssignmentInput::content($body);
        if ($blocked || is_wp_error($input)) {
            return $blocked ?? $input;
        }
        $confirm = ($body['confirm'] ?? false) === true;
        if ($confirm && ($input['topic'] === '' || (!$input['materials'] && !$input['units']))) {
            return self::invalid('학생에게 보일 주제와 함께 학습 자료나 학습 내용을 하나 이상 넣은 뒤 확정해 주세요.');
        }
        // A cited source must really be in the materials. AI proposals stay unchecked until the teacher reviews them.
        $flagged = [];
        foreach ($body['units'] ?? [] as $sent) {
            if (is_array($sent) && is_string($sent['id'] ?? null) && ($sent['sourceMissing'] ?? false) === true) {
                $flagged[$sent['id']] = true;
            }
        }
        foreach ($input['units'] as &$unit) {
            $missing = isset($unit['source']) && !AuthoringAI::quoted($input['materials'], $unit['source']['material'], $unit['source']['quote']);
            if ($missing) {
                unset($unit['source']);
            }
            $unit['sourceMissing'] = $unit['kind'] !== 'misconception' && ($missing || (isset($flagged[$unit['id']]) && !isset($unit['source'])));
        }
        unset($unit);
        $unchecked = array_column(array_filter($input['units'], static fn (array $unit): bool => !$unit['checked']), 'title');
        if ($confirm && $unchecked) {
            return self::invalid('확인하지 않은 학습 내용이 있습니다 · ' . implode(', ', array_slice($unchecked, 0, 5)));
        }
        $policy = Store::policy($row);
        $known = array_column($input['units'], 'id');
        $oldPersona = array_intersect_key($policy, AssignmentInput::DEFAULT_PERSONA);
        $persona = array_key_exists('persona', $body) ? AssignmentInput::persona($body['persona']) : $oldPersona;
        if (is_wp_error($persona)) {
            return $persona;
        }
        $criteria = array_map(static function (array $criterion) use ($known): array {
            if (isset($criterion['units'])) {
                $criterion['units'] = array_values(array_intersect($criterion['units'], $known));
            }
            return $criterion;
        }, $policy['criteria']);
        $material = trim(AssignmentInput::engineMaterial($input['materials'], $input['units'], $input['outOfScope']) . "\n\n" . Figures::material((int) $row['id']));
        $settings = AssignmentInput::settings(['material' => $material, 'helpEnabled' => $input['helpEnabled'],
            'aids' => AssignmentInput::aids($input['units'])], $criteria);
        if (is_wp_error($settings)) {
            return $settings;
        }
        if (isset($policy['oralTasks'])) {
            $tasks = OralTaskPack::edited($policy['oralTasks'], $criteria, $input['materials'], $material, $row['mode']);
            if (is_wp_error($tasks)) { return $tasks; }
        }
        $map = self::json(['units' => $input['units'], 'outOfScope' => $input['outOfScope']]);
        $materials = self::json($input['materials']);
        $changed = $row['title'] !== $input['title'] || $row['topic'] !== $input['topic'] || ($row['materials'] ?? '[]') !== $materials
            || ($row['content_map'] ?? '') !== $map || $policy['helpEnabled'] !== $input['helpEnabled'] || $persona !== $oldPersona;
        $policy = ['criteria' => $criteria, 'material' => $settings['material'], 'aids' => $settings['aids'], 'helpEnabled' => $settings['helpEnabled']] + $persona + $policy;
        return self::save($row, ['title' => $input['title'], 'topic' => $input['topic'], 'materials' => $materials, 'content_map' => $map,
            'rubric' => self::json($policy), 'status' => self::nextStatus($row['status'], $changed, $confirm, 'draft', 'content_confirmed')]);
    }

    /** Step 2: criteria with goals, levels and linked content. Questions written in step 3 follow their criterion by name. */
    public static function saveCriteria(int $assignmentId, int $teacherId, array $body): array|WP_Error
    {
        $row = self::own($assignmentId, $teacherId);
        $revision = self::revision($body);
        if (is_wp_error($row) || is_wp_error($revision)) {
            return is_wp_error($row) ? $row : $revision;
        }
        $blocked = self::editable($row, $revision, 'content_confirmed');
        if ($blocked) {
            return $blocked;
        }
        $input = $body['rubric'] ?? null;
        if (is_array($input) && array_is_list($input)) {
            $input = array_map(static fn ($item) => is_array($item) ? array_diff_key($item, ['coreQuestions' => true]) : $item, $input);
        }
        $criteria = AssignmentInput::rubric($input);
        if (is_wp_error($criteria)) {
            return $criteria;
        }
        $confirm = ($body['confirm'] ?? false) === true;
        $known = array_column(self::content($row)['units'], 'id');
        $policy = Store::policy($row);
        $questions = array_column($policy['criteria'], 'coreQuestions', 'label');
        foreach ($criteria as &$criterion) {
            if (array_diff($criterion['units'] ?? [], $known)) {
                return self::invalid($criterion['label'] . ' 항목에 연결한 학습 내용을 1단계에서 찾을 수 없습니다.');
            }
            if ($confirm && trim($criterion['goal'] ?? '') === '') {
                return self::invalid($criterion['label'] . ' 항목의 평가 방법을 입력한 뒤 확정해 주세요.');
            }
            if (isset($questions[$criterion['label']])) {
                $criterion['coreQuestions'] = $questions[$criterion['label']];
            }
        }
        unset($criterion);
        $checked = AssignmentInput::validateQuestions($policy['material'], $criteria);
        if (is_wp_error($checked)) {
            return $checked;
        }
        if (isset($policy['oralTasks'])) {
            try { OralTaskPack::validate($policy['oralTasks'], $criteria, self::content($row)['materials'], $policy['material'], $row['mode']); }
            catch (\DomainException $e) { return self::invalid($e->getMessage()); }
        }
        $goals = AssignmentInput::goals($body + ['learningGoals' => $policy['learningGoals'] ?? [], 'standards' => $policy['standards'] ?? []]);
        if (is_wp_error($goals)) {
            return $goals;
        }
        $changed = $criteria !== $policy['criteria'] || $goals['learningGoals'] !== ($policy['learningGoals'] ?? []) || $goals['standards'] !== ($policy['standards'] ?? []);
        $policy['criteria'] = $criteria;
        $policy = $goals + $policy;
        return self::save($row, ['rubric' => self::json($policy),
            'status' => self::nextStatus($row['status'], $changed, $confirm, 'content_confirmed', 'criteria_confirmed')]);
    }

    /**
     * Step 3 in fixed mode: the common questions every student receives, an optional follow-up for each,
     * and the question limit. Approval requires a question for every criterion.
     */
    public static function saveDesign(int $assignmentId, int $teacherId, array $body): array|WP_Error
    {
        $row = self::own($assignmentId, $teacherId);
        $revision = self::revision($body);
        if (is_wp_error($row) || is_wp_error($revision)) {
            return is_wp_error($row) ? $row : $revision;
        }
        $blocked = self::editable($row, $revision, 'criteria_confirmed');
        if ($blocked) {
            return $blocked;
        }
        $mode = $body['mode'] ?? 'fixed';
        $limit = $body['limit'] ?? null;
        $questions = $body['questions'] ?? null;
        $policy = Store::policy($row);
        $oldDuration = (int) ($policy['durationMinutes'] ?? 0);
        $duration = array_key_exists('durationMinutes', $body) ? $body['durationMinutes'] : $oldDuration;
        if (!is_int($duration) || $duration < 0 || $duration > AssignmentInput::MAX_DURATION_MINUTES) {
            return self::invalid('응답 시간을 제한하지 않으려면 0을, 제한하려면 1~1,440분의 정수를 입력해 주세요.');
        }
        if ($mode === 'socratic') {
            return self::saveSocraticDesign($row, $policy, $body, $duration);
        }
        if (!in_array($mode, AssignmentInput::MODES, true) || !is_int($limit) || $limit < 2 || $limit > AssignmentInput::MAX_QUESTIONS) {
            return self::invalid('문답 방식과 항목별 질문을 확인하고 최대 질문 수를 2~32개로 지정해 주세요.');
        }
        $approve = ($body['approve'] ?? false) === true;
        $needsQuestions = $approve && $mode !== 'adaptive';
        $criteria = self::designCriteria($policy, $questions, $needsQuestions ? $limit : null);
        if (is_wp_error($criteria)) {
            return $criteria;
        }
        $count = array_sum(array_map(static fn (array $criterion): int => count($criterion['coreQuestions'] ?? []), $criteria));
        if ($mode === 'fixed' && $count > $limit) {
            return self::invalid('질문 수가 최대 질문 수보다 많습니다. 최대 질문 수를 늘리거나 질문을 줄여 주세요.');
        }
        $blueprint = null;
        if ($mode !== 'fixed' && ($approve || isset($body['blueprint']))) {
            $blueprint = AssignmentInput::blueprint($body['blueprint'] ?? null, $criteria, self::content($row)['units'], $policy['material'], $approve ? $mode : 'draft');
            if (is_wp_error($blueprint)) {
                return $blueprint;
            }
            if ($approve && $blueprint['targets'] > $limit) {
                return self::invalid('최대 질문 수(' . $limit . ')가 확인 목표 수(' . $blueprint['targets'] . ')보다 적습니다. 모든 학생이 모든 목표에 답할 수 있게 늘려 주세요.');
            }
            unset($blueprint['targets']);
        }
        if ($approve && $mode !== 'fixed' && !InterviewAI::available()) {
            return self::invalid('AI 작업이 배정되지 않아 적응형·혼합 방식을 승인할 수 없습니다. 공통 질문 방식을 쓰거나 AI 작업 배정을 요청해 주세요.', 409, 'essay_ai_unavailable');
        }
        $stored = $blueprint !== null ? self::json($blueprint) : ($mode === 'fixed' ? null : ($row['blueprint'] ?? null));
        $changed = $criteria !== $policy['criteria'] || $limit !== (int) $row['question_limit'] || $duration !== $oldDuration
            || $mode !== $row['mode'] || $stored !== ($row['blueprint'] ?? null);
        if (isset($policy['oralTasks'])) {
            if (array_key_exists('oralTasks', $body)) {
                try { $tasks = OralTaskPack::validate($body['oralTasks'], $criteria, self::content($row)['materials'], $policy['material'], $mode); }
                catch (\DomainException $e) { return self::invalid($e->getMessage()); }
            } else {
                $tasks = OralTaskPack::edited($policy['oralTasks'], $criteria, self::content($row)['materials'], $policy['material'], $mode);
                if (is_wp_error($tasks)) { return $tasks; }
            }
            $changed = $changed || $tasks !== $policy['oralTasks'];
            $policy['oralTasks'] = $tasks;
        }
        $policy['criteria'] = $criteria;
        $policy['durationMinutes'] = $duration;
        unset($policy['dialoguePolicy']);
        $settings = self::decode($row['settings'] ?? null, []);
        $settings = (is_array($settings) ? $settings : []) + [];
        $settings['engine'] = 2;
        return self::save($row, ['rubric' => self::json($policy), 'question_limit' => $limit, 'mode' => $mode, 'blueprint' => $stored, 'settings' => self::json($settings),
            'status' => self::nextStatus($row['status'], $changed, $approve, 'criteria_confirmed', 'design_approved')]);
    }

    private static function saveSocraticDesign(array $row, array $policy, array $body, int $duration): array|WP_Error
    {
        if (($body['limit'] ?? null) !== null) {
            return self::invalid('소크라테스 문답은 질문 수 상한을 사용하지 않습니다.');
        }
        $approve = ($body['approve'] ?? false) === true;
        $raw = array_map(static fn (array $criterion): array => array_diff_key($criterion, ['coreQuestions'=>true]), $policy['criteria']);
        $criteria = AssignmentInput::rubric($raw);
        if (is_wp_error($criteria)) { return $criteria; }
        $blueprint = AssignmentInput::socraticPlan($body['blueprint'] ?? self::blueprintOf($row), $criteria,
            $policy['standards'] ?? [], $policy['material'], $approve);
        if (is_wp_error($blueprint)) { return $blueprint; }
        if ($approve && !InterviewAI::available()) {
            return self::invalid('AI 작업을 배정한 뒤 소크라테스 문답 계획을 승인해 주세요.', 409, 'essay_ai_unavailable');
        }
        $next = $policy;
        $next['criteria'] = $criteria;
        $next['durationMinutes'] = $duration;
        $next['dialoguePolicy'] = AssignmentInput::socraticPolicy();
        // The original deployed assessment remains intact; this is its editable copy or a new draft.
        unset($next['oralTasks']);
        $stored = self::json($blueprint);
        $changed = $next !== $policy || $row['mode'] !== 'socratic' || (int) $row['question_limit'] !== 0
            || $stored !== ($row['blueprint'] ?? null);
        $settings = self::decode($row['settings'] ?? null, []);
        $settings = is_array($settings) ? $settings : [];
        $settings['engine'] = 3;
        return self::save($row, ['rubric'=>self::json($next), 'question_limit'=>0, 'mode'=>'socratic',
            'blueprint'=>$stored, 'settings'=>self::json($settings),
            'status'=>self::nextStatus($row['status'], $changed, $approve, 'criteria_confirmed', 'design_approved')]);
    }

    private static function rehearseSocratic(array $row, array $policy, array $content, array $body): array|WP_Error
    {
        $plan = AssignmentInput::socraticPlan($body['blueprint'] ?? self::blueprintOf($row), $policy['criteria'],
            $policy['standards'] ?? [], $policy['material']);
        if (is_wp_error($plan)) { return $plan; }
        $messages = $body['messages'] ?? [];
        if (!is_array($messages) || !array_is_list($messages) || strlen(self::json($messages)) > 1048576) {
            return self::invalid('문답 미리보기의 요청 크기를 줄여 다시 시도해 주세요.');
        }
        foreach ($messages as $index => $message) {
            if (!is_array($message) || ($message['role'] ?? null) !== ($index % 2 === 0 ? 'assistant' : 'student')
                || !AssignmentInput::validText($message['canonicalText'] ?? $message['text'] ?? null, 6000)) {
                return self::invalid('문답 미리보기의 대화 순서를 확인해 주세요.');
            }
            $messages[$index] = ['role'=>$message['role'], 'text'=>$message['canonicalText'] ?? $message['text']];
        }
        if (count($messages) % 2 !== 0) { return self::invalid('현재 질문에 답한 뒤 문답을 이어 주세요.'); }
        if (!InterviewAI::available()) {
            return self::invalid('AI 작업을 배정한 뒤 문답을 미리 확인해 주세요.', 409, 'essay_ai_unavailable');
        }
        $policy['dialoguePolicy'] = AssignmentInput::socraticPolicy();
        $context = ['policy'=>$policy, 'blueprint'=>$plan, 'mode'=>'socratic', 'limit'=>null,
            'topic'=>$row['topic'], 'units'=>$content['units'], 'materials'=>$content['materials'], 'outOfScope'=>$content['outOfScope']];
        try {
            $result = $messages ? SocraticAI::next($context, $messages, is_array($body['ledger'] ?? null) ? $body['ledger'] : [])
                : SocraticAI::start($context);
            if (isset($result['question'])) {
                $result['canonicalQuestion'] = $result['question'];
                $result['question'] = TeacherPersona::question($result['question'], $policy['tone'] ?? '');
            }
            return $result;
        } catch (\Throwable) {
            return self::invalid('문답을 준비하지 못했습니다. 현재 내용을 보존했으니 다시 시도해 주세요.', 503, 'essay_ai_draft');
        }
    }
}
