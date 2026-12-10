<?php

namespace OJ\EssayInterview;

use WP_Error;

final class Store
{
    private const SCHEMA_OPTION = 'oj_essay_interview_schema';
    private const SCHEMA = '11';
    public const FINAL_ANSWER_GRACE = 120;
    private const LEASE_SECONDS = 180;
    private const STEP_TTL = 600;
    public const EVENTS = ['hidden', 'visible', 'blur', 'focus', 'fullscreen_exit', 'fullscreen_enter', 'paste'];

    public static function maybeUpgrade(): bool|WP_Error
    {
        return get_option(self::SCHEMA_OPTION) === self::SCHEMA ? true : self::install();
    }

    public static function dbError(): WP_Error
    {
        return new WP_Error('essay_storage', '평가 기록을 불러오거나 저장하지 못했습니다. 다시 시도해 주세요.', ['status' => 503]);
    }

    public static function missing(): WP_Error
    {
        return new WP_Error('essay_not_found', '배정된 평가를 찾을 수 없습니다.', ['status' => 404]);
    }

    public static function install(): bool|WP_Error
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $base = $wpdb->prefix . 'oj_essay_';
        $charset = $wpdb->get_charset_collate();
        $prior = get_option(self::SCHEMA_OPTION);
        $tables = [
            'assignments' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                teacher_id bigint(20) unsigned NOT NULL,
                title varchar(200) NOT NULL DEFAULT '',
                topic text NOT NULL,
                rubric longtext NOT NULL,
                question_limit smallint unsigned NOT NULL,
                student_count int unsigned NOT NULL,
                status varchar(24) NOT NULL DEFAULT 'deployed',
                mode varchar(16) NOT NULL DEFAULT 'fixed',
                materials longtext NULL,
                content_map longtext NULL,
                settings longtext NULL,
                blueprint longtext NULL,
                revision int unsigned NOT NULL DEFAULT 0,
                note_options text NULL,
                note_options_revision int unsigned NOT NULL DEFAULT 0,
                archived tinyint unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL,
                updated_at datetime NULL,
                PRIMARY KEY  (id),
                KEY teacher_assignments (teacher_id,id)",
            'targets' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                assignment_id bigint(20) unsigned NOT NULL,
                context_type varchar(16) NOT NULL,
                context_id varchar(160) NOT NULL DEFAULT '',
                label varchar(200) NOT NULL DEFAULT '',
                context_revision varchar(160) NULL,
                roster_revision varchar(160) NULL,
                opens_at datetime NULL,
                closes_at datetime NULL,
                created_by bigint(20) unsigned NOT NULL,
                created_at datetime NOT NULL,
                synced_at datetime NULL,
                report_body longtext NULL,
                report_revision int unsigned NOT NULL DEFAULT 0,
                report_saved_at datetime NULL,
                participation_policy_revision varchar(191) NULL,
                PRIMARY KEY  (id),
                KEY assignment_targets (assignment_id,id)",
            'sessions' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                assignment_id bigint(20) unsigned NOT NULL,
                student_id bigint(20) unsigned NOT NULL,
                attempt smallint unsigned NOT NULL DEFAULT 1,
                target_id bigint(20) unsigned NULL,
                status varchar(16) NOT NULL,
                turn smallint unsigned NOT NULL DEFAULT 0,
                transcript longtext NOT NULL,
                question_bases longtext NULL,
                grade longtext NULL,
                teacher_grade longtext NULL,
                note_record longtext NULL,
                note_revision int unsigned NOT NULL DEFAULT 0,
                note_grade_key varchar(36) NULL,
                reviewed_by bigint(20) unsigned NULL,
                reviewed_at datetime NULL,
                published_grade longtext NULL,
                published_by bigint(20) unsigned NULL,
                published_at datetime NULL,
                closed_reason varchar(16) NULL,
                ledger longtext NULL,
                reflection text NULL,
                started_at datetime NULL,
                deadline_at datetime NULL,
                last_question_at datetime NULL,
                finished_at datetime NULL,
                lease_token varchar(36) NULL,
                lease_until datetime NULL,
                participation_reservation_id varchar(36) NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY assigned_attempt (assignment_id,student_id,attempt),
                KEY student_assignments (student_id,assignment_id)",
            'events' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                session_id bigint(20) unsigned NOT NULL,
                event_key varchar(64) NOT NULL,
                event_name varchar(24) NOT NULL,
                detail int unsigned NULL,
                turn smallint unsigned NOT NULL,
                recorded_at datetime NOT NULL,
                occurred_at datetime NULL,
                client_turn smallint unsigned NULL,
                received_after_grade tinyint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY session_event (session_id,event_key),
                KEY session_order (session_id,id)",
            'library' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                owner_id bigint(20) unsigned NOT NULL,
                kind varchar(16) NOT NULL,
                title varchar(200) NOT NULL,
                payload longtext NOT NULL,
                shared tinyint unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY owner_items (owner_id,id),
                KEY shared_items (shared,id)",
            'figures' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                assignment_id bigint(20) unsigned NOT NULL,
                kind varchar(8) NOT NULL,
                page smallint unsigned NOT NULL,
                title varchar(200) NOT NULL,
                mime varchar(20) NOT NULL,
                data longtext NOT NULL,
                width smallint unsigned NOT NULL,
                height smallint unsigned NOT NULL,
                description text NULL,
                public tinyint unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY assignment_figures (assignment_id,page,id)",
            'help' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                session_id bigint(20) unsigned NOT NULL,
                turn smallint unsigned NOT NULL,
                slot smallint unsigned NOT NULL,
                request_key varchar(64) NOT NULL,
                question text NOT NULL,
                reply text NULL,
                asked_at datetime NOT NULL,
                answered_at datetime NULL,
                lease_token varchar(36) NULL,
                lease_until datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY request_once (session_id,request_key),
                UNIQUE KEY turn_slot (session_id,turn,slot)",
        ];
        foreach ($tables as $suffix => $columns) {
            $table = $base . $suffix;
            dbDelta("CREATE TABLE {$table} (\n{$columns}\n) ENGINE=InnoDB {$charset};");
            if ($wpdb->last_error || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return self::dbError();
            }
        }
        // A worker running the old PHP version must not publish its unrestricted grade after migration.
        // The old worker compares lease_token when saving. Keep the transcript for the new policy.
        foreach (['assignments' => ['blueprint', 'note_options', 'note_options_revision'], 'sessions' => ['ledger', 'deadline_at', 'last_question_at', 'note_revision', 'note_record', 'note_grade_key', 'participation_reservation_id'], 'events' => ['detail'],
            'library' => ['payload'], 'figures' => ['description'], 'targets' => ['report_body', 'report_revision', 'report_saved_at', 'participation_policy_revision']] as $suffix => $columns) {
            foreach ($columns as $column) {
                if ($wpdb->get_var("SHOW COLUMNS FROM {$base}{$suffix} LIKE '{$column}'") !== $column) {
                    return self::dbError();
                }
            }
        }
        if (!in_array($prior, ['2', '3', '4', '5', '6', '7', '8', '9', '10', self::SCHEMA], true)
            && $wpdb->query("UPDATE {$base}sessions SET status = 'pending', lease_token = NULL, lease_until = NULL
            WHERE status = 'processing' AND assignment_id IN
            (SELECT id FROM {$base}assignments WHERE SUBSTR(TRIM(rubric), 1, 1) = '[')") === false) {
            return self::dbError();
        }
        if (!in_array($prior, ['4', '5', '6', '7', '8', '9', '10', self::SCHEMA], true)) {
            $migrated = self::migrateToWorkflow($base);
            if (is_wp_error($migrated)) {
                return $migrated;
            }
        }
        update_option(self::SCHEMA_OPTION, self::SCHEMA, false);
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA) {
            return self::dbError();
        }
        if ($prior !== self::SCHEMA) {
            wp_schedule_single_event(time(), StudentNotes::BACKFILL, [0, 0]);
        }
        return true;
    }

    /**
     * Schema 4 separates an assessment from its recipients. Every step is idempotent so an interrupted
     * upgrade can run again. Results that 1.7 students could already see stay visible as published results.
     */
    private static function migrateToWorkflow(string $base): bool|WP_Error
    {
        global $wpdb;
        // The old one-session-per-student key blocks retakes. dbDelta adds the new key but never drops one.
        if ($wpdb->get_var("SHOW INDEX FROM {$base}sessions WHERE Key_name = 'assigned_student'")
            && $wpdb->query("ALTER TABLE {$base}sessions DROP INDEX assigned_student") === false) {
            return self::dbError();
        }
        $rows = $wpdb->get_results("SELECT a.id, a.teacher_id, a.topic, a.rubric, a.title, a.materials, a.created_at FROM {$base}assignments a
            WHERE a.materials IS NULL OR NOT EXISTS (SELECT 1 FROM {$base}targets t WHERE t.assignment_id = a.id)", ARRAY_A);
        if ($wpdb->last_error) {
            return self::dbError();
        }
        foreach ($rows as $row) {
            if ($row['materials'] === null) {
                $policy = self::policy($row);
                $material = trim((string) ($policy['material'] ?? ''));
                $units = [];
                foreach ($policy['aids'] ?? [] as $index => $aid) {
                    $units[] = ['id' => 'u' . ($index + 1), 'kind' => 'term', 'title' => $aid['term'], 'statement' => $aid['explanation'],
                        'core' => false, 'public' => true];
                }
                $title = $row['title'] !== '' ? $row['title'] : mb_substr(trim(preg_replace('/\s+/u', ' ', $row['topic'])), 0, 60, 'UTF-8');
                $updated = $wpdb->update($base . 'assignments', [
                    'title' => $title,
                    'materials' => wp_json_encode($material === '' ? [] : [['name' => '수업 자료', 'text' => $material]], JSON_UNESCAPED_UNICODE),
                    'content_map' => wp_json_encode(['units' => $units, 'outOfScope' => ''], JSON_UNESCAPED_UNICODE),
                ], ['id' => $row['id']]);
                if ($updated === false) {
                    return self::dbError();
                }
            }
            $hasTarget = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$base}targets WHERE assignment_id = %d LIMIT 1", $row['id']));
            if (!$hasTarget) {
                if (!$wpdb->insert($base . 'targets', ['assignment_id' => $row['id'], 'context_type' => 'individual', 'context_id' => '',
                    'label' => '개별 배정', 'created_by' => $row['teacher_id'], 'created_at' => $row['created_at']])) {
                    return self::dbError();
                }
                $hasTarget = (int) $wpdb->insert_id;
            }
            if ($wpdb->query($wpdb->prepare("UPDATE {$base}sessions SET target_id = %d WHERE assignment_id = %d AND target_id IS NULL",
                $hasTarget, $row['id'])) === false) {
                return self::dbError();
            }
        }
        if ($wpdb->query("UPDATE {$base}sessions SET teacher_grade = grade, published_grade = grade, reviewed_at = finished_at,
            published_at = COALESCE(finished_at, started_at) WHERE status = 'graded' AND grade IS NOT NULL AND teacher_grade IS NULL
            AND published_at IS NULL") === false) {
            return self::dbError();
        }
        return true;
    }

    public static function policy(array $row): array
    {
        $saved = json_decode($row['rubric'], true);
        return is_array($saved) && isset($saved['criteria']) ? $saved : [
            'criteria' => is_array($saved) ? $saved : [], 'material' => '', 'aids' => [], 'helpEnabled' => false,
        ];
    }

    /** Three persisted discriminators keep older/ongoing interviews on their original engine. */
    public static function isSocratic(array $row): bool
    {
        if (($row['mode'] ?? '') !== 'socratic' || !is_string($row['settings'] ?? null) || !is_string($row['rubric'] ?? null)) { return false; }
        $settings = json_decode((string) ($row['settings'] ?? ''), true);
        $policy = isset($row['rubric']) ? self::policy($row) : [];
        return ($row['mode'] ?? '') === 'socratic' && ($settings['engine'] ?? null) === 3
            && ($policy['dialoguePolicy']['kind'] ?? null) === 'socratic'
            && ($policy['dialoguePolicy']['version'] ?? null) === 1;
    }

    public static function questionLimit(array $row): ?int
    {
        return self::isSocratic($row) ? null : (int) $row['question_limit'];
    }

    public static function hasLevels(array $criteria): bool
    {
        if (!$criteria) {
            return false;
        }
        foreach ($criteria as $criterion) {
            if (empty($criterion['levels']) || !isset($criterion['unobservedScore'])) {
                return false;
            }
        }
        return true;
    }

    public static function publicRubric(array $criteria): array
    {
        return array_map(static fn ($criterion) => ['label' => $criterion['label'], 'max' => $criterion['max']], $criteria);
    }

    public static function hasCoreQuestions(array $criteria): bool
    {
        foreach ($criteria as $criterion) {
            if (empty($criterion['coreQuestions'])) {
                return false;
            }
        }
        return (bool) $criteria;
    }

    public static function cohortStartedSql(): string
    {
        global $wpdb;
        return "EXISTS (SELECT 1 FROM {$wpdb->prefix}oj_essay_sessions peer_session
            WHERE peer_session.assignment_id = a.id AND (peer_session.status <> 'assigned' OR peer_session.started_at IS NOT NULL OR peer_session.turn > 0))";
    }

    /** SQL condition selecting a student's latest attempt. Earlier attempts stay as read-only records. */
    public static function latestAttemptSql(string $alias = 's', bool $studentView = false): string
    {
        global $wpdb;
        // An unstarted retake pauses in the archive; its predecessor's record remains visible.
        $visible = $studentView ? " AND a.archived = 0" : '';
        return "{$alias}.attempt = (SELECT MAX(latest.attempt) FROM {$wpdb->prefix}oj_essay_sessions latest
            WHERE latest.assignment_id = {$alias}.assignment_id AND latest.student_id = {$alias}.student_id{$visible})";
    }

    public static function row(int $assignment, int $student, bool $lock = false, bool $studentView = false): array|WP_Error
    {
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $started = self::cohortStartedSql();
        $latest = self::latestAttemptSql(studentView: $studentView);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT s.*, a.topic, a.title, a.rubric, a.question_limit, a.teacher_id, a.student_count, a.settings,
                a.mode, a.blueprint, a.materials, a.content_map, a.archived, a.status AS assignment_status, t.opens_at, t.closes_at, {$started} AS cohort_started FROM {$base}sessions s
             JOIN {$base}assignments a ON a.id = s.assignment_id LEFT JOIN {$base}targets t ON t.id = s.target_id
             WHERE s.assignment_id = %d AND s.student_id = %d AND {$latest}" . ($lock ? ' FOR UPDATE' : ''),
            $assignment, $student
        ), ARRAY_A);
        return $wpdb->last_error ? self::dbError() : ($row ?: self::missing());
    }

    /** The assignment duration is fixed at deployment. Each retake has its own server-stamped start. */
    private static function duration(array $row): int
    {
        return (int) ($row['durationMinutes'] ?? (isset($row['rubric']) ? (self::policy($row)['durationMinutes'] ?? 0) : 0));
    }

    private static function personalDeadline(array $row): ?int
    {
        if (empty($row['started_at'])) {
            return null;
        }
        $minutes = self::duration($row);
        return $minutes > 0 ? strtotime($row['started_at'] . ' UTC') + $minutes * 60 : null;
    }

    private static function deadline(array $row): ?int
    {
        $cutoff = empty($row['deadline_at']) ? self::personalDeadline($row) : strtotime($row['deadline_at'] . ' UTC');
        return empty($row['closes_at']) ? $cutoff : min(strtotime($row['closes_at'] . ' UTC'), $cutoff ?? PHP_INT_MAX);
    }

    public static function closeReason(array $row): string
    {
        if (($row['closed_reason'] ?? '') === 'teacher_stop') {
            return 'teacher_stop';
        }
        if (self::isSocratic($row) && ($row['closed_reason'] ?? '') === 'student_stop') {
            return 'student_stop';
        }
        $personal = self::personalDeadline($row);
        return $personal !== null && $personal === self::deadline($row) ? 'time_limit' : 'deadline';
    }

    /** Only a question actually issued before the cutoff qualifies. Processing turns already have an answer. */
    private static function finalAnswerUntil(array $row, ?int $cutoff): ?int
    {
        if ($cutoff === null || ($row['status'] ?? null) !== 'active' || empty($row['last_question_at']) || self::duration($row) <= 0) {
            return null;
        }
        $issued = strtotime($row['last_question_at'] . ' UTC');
        return $issued !== false && $issued < $cutoff ? $cutoff + self::FINAL_ANSWER_GRACE : null;
    }

    /** If the group period also ends, the earlier of the two deadlines wins. */
    public static function window(array $row, ?int $now = null): string
    {
        $now ??= time();
        // A teacher ended this attempt for grading with the dialogue so far (AI 채점 요청).
        if (($row['closed_reason'] ?? '') === 'teacher_stop') {
            return 'closed';
        }
        $deadline = self::deadline($row);
        if ($deadline !== null && $now >= $deadline) {
            $until = self::finalAnswerUntil($row, $deadline);
            return $until !== null && $now < $until ? 'grace' : 'closed';
        }
        return !empty($row['opens_at']) && strtotime($row['opens_at'] . ' UTC') > $now ? 'upcoming' : 'open';
    }

    private static function timing(array $row): array
    {
        $now = time();
        $deadline = self::deadline($row);
        $until = self::finalAnswerUntil($row, $deadline);
        return ['window' => self::window($row, $now), 'durationMinutes' => self::duration($row),
            'serverNow' => gmdate('Y-m-d\TH:i:s\Z', $now), 'deadlineAt' => $deadline === null ? null : gmdate('Y-m-d\TH:i:s\Z', $deadline),
            'finalAnswerUntil' => $until === null ? null : gmdate('Y-m-d\TH:i:s\Z', $until),
            'finalAnswerTurn' => $until === null ? null : (int) $row['turn']];
    }

    public static function stamp(?string $value): ?string
    {
        return $value === null || $value === '' ? null : str_replace(' ', 'T', $value) . 'Z';
    }

    public static function view(array $row): array
    {
        // A worker can disappear after persisting an answer. A new request may take its expired lease.
        $status = $row['status'];
        if ($status === 'processing' && (string) $row['lease_until'] <= gmdate('Y-m-d H:i:s')) {
            $status = 'pending';
        }
        return [
            'status' => $status, 'turn' => (int) $row['turn'],
            'messages' => self::transcript($row),
            'grade' => $row['grade'] !== null ? json_decode($row['grade'], true) : null,
        ];
    }

    /** Keep approved wording for scheduling and delivered wording for interpreting the student's answer. */
    private static function transcript(array $row, bool $canonical = false): array
    {
        $messages = json_decode($row['transcript'], true) ?: [];
        $bases = $canonical ? (json_decode((string) ($row['question_bases'] ?? ''), true) ?: []) : [];
        $turn = 0;
        foreach ($messages as &$message) {
            if ($canonical && $message['role'] === 'assistant') {
                ++$turn;
                $rephrase = $bases[$turn]['rephrase'] ?? null;
                if (isset($message['canonicalText']) || is_string($rephrase)) {
                    $message['shownQuestion'] = $message['text'] . (is_string($rephrase) ? "\n다시 말한 질문: " . $rephrase : '');
                    $message['text'] = $message['canonicalText'] ?? $message['text'];
                }
            }
            unset($message['canonicalText']);
        }
        unset($message);
        return $messages;
    }

    public static function session(int $assignmentId, int $studentId): array|WP_Error
    {
        $row = self::row($assignmentId, $studentId, studentView: true);
        if (!is_wp_error($row) && $row['assignment_status'] !== 'deployed') {
            return self::missing();
        }
        return is_wp_error($row) ? $row : self::studentState($row);
    }

    private static function studentState(array $row): array|WP_Error
    {
        $context=WorkflowPublication::context((int)$row['assignment_id'],(int)$row['target_id'],(int)$row['student_id']);
        try { if(!WorkflowSource::studentContexts((int)$row['student_id'],[$context]))return self::missing(); }
        catch(\Throwable $error){WorkflowPublication::diagnose($error,'session.access',[$context]);return new WP_Error('essay_scope_unavailable','현재 평가 참여 권한을 확인하지 못했습니다. 잠시 후 다시 확인해 주세요.',['status'=>$error->getCode()===403?403:503]);}
        try { $participation = class_exists(Participation::class) ? Participation::view($row) : null; }
        catch (\Throwable $error) { return Participation::error($error); }
        $help = self::helpHistory((int) $row['id']);
        if (is_wp_error($help)) {
            return $help;
        }
        $policy = self::policy($row);
        $state = self::view($row);
        // Students see only the result a teacher published. Later edits stay private until published again.
        // D-016: unapproved feedback stays private; the student then sees the score only.
        $state['grade'] = Grading::studentGrade($row['published_grade'] !== null ? json_decode($row['published_grade'], true) : null);
        try { $publication = WorkflowPublication::one($row, (int)$row['student_id']); }
        catch (\Throwable $error) { WorkflowPublication::diagnose($error,'session',[$context]);if(WorkflowPublication::accessDenied($error))return WorkflowPublication::accessError($error);$publication=WorkflowPublication::unavailable($context); }
        $state['publicationStatus']=$publication['publicationStatus']??'available';
        $managed = ($publication['publicationManaged'] ?? false) === true;
        if ($managed) { $state['grade'] = WorkflowPublication::grade($publication['publication'] ?? null); }
        $settings = Authoring::settings($row);
        $rephrases = [];
        $bases = json_decode((string) ($row['question_bases'] ?? '{}'), true) ?: [];
        if (!empty($policy['oralTasks'])) {
            $asked = count(array_filter($state['messages'], static fn(array $message): bool => $message['role'] === 'assistant'));
            $state['readings'] = self::studentReadings($policy['oralTasks'], Authoring::content($row)['materials'], $bases, $asked);
        }
        if (self::isSocratic($row)) {
            $state['readings'] = self::socraticReadings($row, $bases,
                count(array_filter($state['messages'], static fn(array $message): bool => $message['role'] === 'assistant')));
        }
        foreach ($bases as $turn => $basis) {
            if (is_int($turn) && is_string($basis['rephrase'] ?? null)) {
                $rephrases[$turn] = $basis['rephrase'];
            }
        }
        $pacing = self::currentPacing($row, $bases[(int) $row['turn']] ?? null);
        if ($pacing !== null && $state['status'] !== 'graded') { $state['currentPacing'] = $pacing; }
        $progress = self::engineProgress($row);
        if ($progress !== null) { $state['aiProgress'] = $progress; }
        $state['completion'] = self::completion($row, $state, $progress);
        return $state + ['participation' => $participation, 'mode' => $row['mode'] ?? 'fixed', 'limit' => self::questionLimit($row),
            'dialoguePolicy' => self::isSocratic($row) ? ['kind' => 'socratic', 'version' => 1] : null,
            'canStop' => self::isSocratic($row) && in_array($state['status'], ['active', 'pending'], true),
            'help' => $help, 'rephrases' => $rephrases, 'figures' => Figures::publicFor((int) $row['assignment_id']), 'practice' => $settings['practice'],
            'reflectionEnabled' => $settings['reflection'], 'reflection' => $row['reflection'] ?? null,'commonPublication'=>$publication, 'reveal' => $managed ? [] : self::reveal($row, $settings), 'helpEnabled' => $policy['helpEnabled'], 'canTestWindowed' => self::canTestWindowed($row),
            'opensAt' => self::stamp($row['opens_at']), 'closesAt' => self::stamp($row['closes_at']),
            'attempt' => (int) $row['attempt'], 'closedReason' => $row['closed_reason'],
            'needsCoreQuestions' => ($row['mode'] ?? 'fixed') === 'fixed' && !self::hasCoreQuestions($policy['criteria']) && !(bool) $row['cohort_started'],
            'needsRubric' => !self::hasLevels($policy['criteria']) && $row['status'] !== 'graded'] + self::timing($row);
    }

    private static function studentReadings(array $tasks, array $materials, array $bases, int $asked): array
    {
        $texts = array_column($materials, 'text', 'name');
        $public = [];
        foreach ($tasks['materials'] ?? [] as $material) {
            $title = $material['title'] ?? null;
            if (($material['visibility'] ?? '') === 'student' && is_string($title) && isset($texts[$title])) {
                $public[$material['id']] = ['title'=>$title, 'text'=>$texts[$title]];
            }
        }
        $problems = array_column($tasks['problems'] ?? [], null, 'target');
        $shown = $turns = [];
        foreach ($bases as $turn => $basis) {
            if (!is_int($turn) || $turn < 1 || $turn > $asked) { continue; }
            $ids = $problems[$basis['target'] ?? '']['materialIds'] ?? [];
            foreach ($ids as $id) {
                if (isset($public[$id])) {
                    $shown[$id] = $public[$id];
                    $turns[$turn][] = $id;
                }
            }
        }
        return ['instructions'=>$asked ? (string)($tasks['instructions'] ?? '') : '', 'materials'=>$shown, 'turns'=>$turns];
    }

    /** Only the approved public situation for a question actually delivered may leave the server. */
    private static function socraticReadings(array $row, array $bases, int $asked): array
    {
        $blueprint = json_decode((string) ($row['blueprint'] ?? ''), true);
        $criteria = self::policy($row)['criteria'];
        $shown = $turns = [];
        foreach ($bases as $turn => $basis) {
            $index = $basis['criterionIndex'] ?? null;
            if (!is_int($turn) || $turn < 1 || $turn > $asked || !is_int($index) || $index < 1
                || ($basis['criterionId'] ?? null) !== 'c' . $index || !isset($criteria[$index - 1])) {
                continue;
            }
            $text = $blueprint['criteria'][$index - 1]['publicContext'] ?? '';
            if (!is_string($text) || trim($text) === '') { continue; }
            $id = 'socratic-c' . $index;
            $shown[$id] = ['title' => $criteria[$index - 1]['label'], 'text' => $text];
            $turns[$turn] = [$id];
        }
        return ['instructions' => '', 'materials' => $shown, 'turns' => $turns];
    }

    /** Public current-topic display only; never expose the private basis, ledger or evidence plan. */
    private static function currentPacing(array $row, mixed $basis): ?array
    {
        if (!self::isSocratic($row) || !is_array($basis)) { return null; }
        $plan = json_decode((string) ($row['blueprint'] ?? ''), true);
        if (($plan['pacing']['kind'] ?? null) !== 'topic_time' || ($plan['pacing']['version'] ?? null) !== 1) { return null; }
        $pacing = $basis['pacing'] ?? null;
        if (!is_array($pacing) || ($pacing['kind'] ?? null) !== 'topic_time' || ($pacing['version'] ?? null) !== 1
            || !in_array($pacing['phase'] ?? null, ['topic', 'review', 'untimed'], true)
            || !is_int($pacing['criterionIndex'] ?? null) || $pacing['criterionIndex'] < 1) { return null; }
        $criteria = self::policy($row)['criteria'];
        $criterion = $criteria[$pacing['criterionIndex'] - 1] ?? null;
        if (!is_array($criterion)) { return null; }
        foreach (['recommendedSeconds', 'remainingSeconds', 'reviewReservedSeconds'] as $key) {
            if (!array_key_exists($key, $pacing) || ($pacing[$key] !== null && (!is_int($pacing[$key]) || $pacing[$key] < 0))) { return null; }
        }
        return ['kind' => 'topic_time', 'version' => 1, 'phase' => $pacing['phase'],
            'criterionIndex' => $pacing['criterionIndex'], 'criterionLabel' => $criterion['label'],
            'recommendedSeconds' => $pacing['recommendedSeconds'], 'remainingSeconds' => $pacing['remainingSeconds'],
            'reviewReservedSeconds' => $pacing['reviewReservedSeconds']];
    }

    /** Core content statements shown with a published result once every group has closed, if the teacher chose so. */
    private static function reveal(array $row, array $settings): array
    {
        global $wpdb;
        if (!$settings['revealAfterClose'] || $row['published_grade'] === null) {
            return [];
        }
        $open = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}oj_essay_targets WHERE assignment_id = %d
            AND (closes_at IS NULL OR closes_at > %s)", $row['assignment_id'], gmdate('Y-m-d H:i:s')));
        if ((int) $open > 0) {
            return [];
        }
        $units = array_filter(Authoring::content($row)['units'], static fn (array $unit): bool => $unit['core']);
        return array_values(array_map(static fn (array $unit): array => ['title' => $unit['title'], 'statement' => $unit['statement']], $units));
    }

    /**
     * Fields saved together with a new AI grade: optional feedback drafts for the teacher and, when the
     * teacher chose immediate publication and there is no unresolved evidence conflict, the published copy.
     */
    private static function gradeFields(array $row, array $policy, array $grade, array $messages, ?array $ledger = null, bool $allowFeedback = true): array
    {
        $socratic = self::isSocratic($row);
        if ($socratic) {
            $reason = ($row['closed_reason'] ?? '') === 'student_stop' ? 'student_stop'
                : (self::window($row) === 'closed' ? self::closeReason($row) : null);
            $grade = Grading::socraticProposal($grade, $policy['criteria'], $reason);
        }
        foreach ($grade['items'] as $index => $item) {
            // Different rubric readings need a recorded resolution before the proposal can be published.
            $review = $item['evidenceReview'] ?? [];
            if (!empty($item['teacherReview']) && empty($review['levels']) && ($review['maximumCheck']['status'] ?? null) !== 'shown') {
                $grade['items'][$index]['holdForReview'] = true;
            }
        }
        if ($allowFeedback && !$socratic && $messages !== [] && (InterviewAI::available() || isset($policy['tone']))) {
            $content = Authoring::content($row);
            $grade = AdaptiveAI::feedback($policy, $content['units'], $grade, $messages, $content['materials']);
        }
        $fields = ['grade' => wp_json_encode($grade, JSON_UNESCAPED_UNICODE)];
        $ledger ??= json_decode((string) ($row['ledger'] ?? ''), true);
        if (is_array($ledger)) {
            $targets = $socratic ? [] : Grading::reviewTargets($grade, $ledger, Authoring::engineBlueprint($row) ?? [], $messages);
            if ($targets) {
                $ledger['scoreReviewTargets'] = $targets;
            }
            $fields['ledger'] = wp_json_encode($ledger, JSON_UNESCAPED_UNICODE);
        }
        if (!$socratic && Authoring::settings($row)['publishImmediately'] && !Grading::hasEvidenceConflict($grade)) {
            $now = gmdate('Y-m-d H:i:s');
            $fields += ['teacher_grade' => $fields['grade'], 'published_grade' => $fields['grade'], 'reviewed_at' => $now, 'published_at' => $now];
        }
        return $fields;
    }

    private static function socraticStep(array $row, array $policy, array $messages, array $bases, callable $beforeRequest, ?string $finishReason = null): array
    {
        $blueprint = json_decode((string) ($row['blueprint'] ?? ''), true);
        if (($blueprint['kind'] ?? '') !== 'socratic' || ($blueprint['version'] ?? null) !== 1
            || count($blueprint['criteria'] ?? []) !== count($policy['criteria'])) {
            throw new InterviewFailure('socratic.blueprint');
        }
        $content = Authoring::content($row);
        $context = ['policy' => $policy, 'blueprint' => $blueprint, 'mode' => 'socratic', 'limit' => null,
            'units' => $content['units'], 'materials' => $content['materials'], 'topic' => $row['topic'],
            'outOfScope' => $content['outOfScope'], 'questionBases' => $bases,
            'clock' => self::personalDeadline($row) === null ? null : ['startsAt' => strtotime($row['started_at'] . ' UTC'),
                'deadlineAt' => self::deadline($row), 'serverNow' => time()]];
        $ledger = json_decode((string) ($row['ledger'] ?? ''), true) ?: [];
        $help = self::helpHistory((int) $row['id']);
        if (is_wp_error($help)) { throw new \RuntimeException('도움 질문 기록을 확인하지 못했습니다.'); }
        $context['help'] = array_values(array_map(static fn(array $item): array => [
            'turn' => (int) $item['turn'], 'question' => $item['question'], 'reply' => $item['reply']],
            array_filter($help, static fn(array $item): bool => is_string($item['reply'] ?? null) && $item['reply'] !== '')));
        if ($finishReason !== null) {
            $context += ['finish' => true, 'finishReason' => $finishReason];
        }
        return !$messages && $finishReason === null ? SocraticAI::start($context, $beforeRequest)
            : SocraticAI::next($context, $messages, $ledger, $beforeRequest);
    }

    /**
     * Adaptive and hybrid sessions: the first question is a teacher-approved opening, later questions come
     * from the adaptive turn, and the final grade uses the same verified grading as fixed sessions.
     */
    private static function adaptiveStep(array $row, array $policy, array $messages, int $limit, array $bases, callable $beforeRequest): array
    {
        $blueprint = Authoring::engineBlueprint($row);
        if (!$blueprint) {
            throw new InterviewFailure('plan.blueprint');
        }
        $asked = count(array_filter($messages, static fn (array $m): bool => $m['role'] === 'assistant'));
        if ($asked === 0) {
            return AdaptiveAI::start($policy, $blueprint, $row['mode']);
        }
        $ledger = json_decode((string) ($row['ledger'] ?? ''), true);
        $content = Authoring::content($row);
        $clock = self::personalDeadline($row) === null ? null : [
            'startsAt' => strtotime($row['started_at'] . ' UTC'), 'deadlineAt' => self::deadline($row),
        ];
        $turn = AdaptiveAI::next(['policy' => $policy, 'blueprint' => $blueprint, 'mode' => $row['mode'], 'units' => $content['units'], 'materials' => $content['materials'],
            'limit' => $limit, 'topic' => $row['topic'], 'outOfScope' => $content['outOfScope'], 'clock' => $clock,
            'figures' => array_map(static fn (array $f): array => $f['label'] . ' · ' . $f['title'], Figures::publicFor((int) $row['assignment_id']))],
            $messages, is_array($ledger) ? $ledger : [], $beforeRequest);
        if (empty($turn['finish']) && $asked < $limit) {
            return $turn;
        }
        $graded = InterviewAI::next($row['topic'], $policy['criteria'], $messages, $limit, $policy['material'], $beforeRequest, $bases, null, true);
        return ['grade' => $graded['grade'], 'ledger' => $turn['ledger'] ?? $ledger];
    }

    /** "질문을 다시 말해 주세요". Once per question, never counted as a question or as evidence. */
    public static function rephrase(int $assignmentId, int $studentId, int $turn): array|WP_Error
    {
        global $wpdb;
        $row = self::row($assignmentId, $studentId, studentView: true);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($row['assignment_status'] !== 'deployed' || $row['status'] !== 'active' || (int) $row['turn'] !== $turn || $turn < 1 || self::window($row) !== 'open') {
            return self::changedAnswer();
        }
        $bases = json_decode((string) ($row['question_bases'] ?? '{}'), true) ?: [];
        if (isset($bases[$turn]['rephrase'])) {
            return self::studentState($row);
        }
        $messages = self::transcript($row, true);
        $question = $messages[2 * $turn - 2]['text'] ?? '';
        $policy = self::policy($row);
        $text = AdaptiveAI::rephrase($row['topic'], $question, $policy, $bases[$turn]['aim'] ?? null);
        $text = TeacherPersona::question($text, $policy['tone'] ?? '');
        $fresh = self::row($assignmentId, $studentId, studentView: true);
        if (is_wp_error($fresh) || $fresh['status'] !== 'active' || (int) $fresh['turn'] !== $turn || self::window($fresh) !== 'open') {
            return self::changedAnswer();
        }
        $bases = json_decode((string) ($fresh['question_bases'] ?? '{}'), true) ?: [];
        $bases[$turn] = (is_array($bases[$turn] ?? null) ? $bases[$turn] : []) + ['rephrase' => $text];
        if ($wpdb->update($wpdb->prefix . 'oj_essay_sessions', ['question_bases' => wp_json_encode($bases, JSON_UNESCAPED_UNICODE)],
            ['id' => $fresh['id'], 'turn' => $turn, 'status' => 'active']) === false) {
            return self::dbError();
        }
        return self::session($assignmentId, $studentId);
    }

    /** The closing reflection. Kept apart from grading. */
    public static function reflect(int $assignmentId, int $studentId, string $text): array|WP_Error
    {
        global $wpdb;
        $row = self::row($assignmentId, $studentId, studentView: true);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($row['status'] !== 'graded' || !Authoring::settings($row)['reflection'] || ($row['reflection'] ?? null) !== null) {
            return new WP_Error('essay_reflection', '지금은 성찰을 남길 수 없습니다.', ['status' => 409]);
        }
        if (!AssignmentInput::validText($text, 1000)) {
            return new WP_Error('essay_invalid', '1,000자 이내로 적어 주세요.', ['status' => 400]);
        }
        if ($wpdb->update($wpdb->prefix . 'oj_essay_sessions', ['reflection' => trim($text)], ['id' => $row['id']]) === false) {
            return self::dbError();
        }
        return self::session($assignmentId, $studentId);
    }

    /** The student's own assessments in groups that have opened. */
    public static function studentListing(int $student): array|WP_Error
    {
        global $wpdb;
        $base = $wpdb->prefix . 'oj_essay_';
        $latest = self::latestAttemptSql(studentView: true);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.title, a.topic, a.rubric, a.question_limit, a.mode, a.settings, s.target_id, s.status, s.turn, s.attempt, s.started_at, s.deadline_at, s.last_question_at, s.published_at, s.closed_reason,
                t.opens_at, t.closes_at FROM {$base}sessions s JOIN {$base}assignments a ON a.id = s.assignment_id
             JOIN {$base}targets t ON t.id = s.target_id AND t.assignment_id=a.id
             WHERE s.student_id = %d AND a.status = 'deployed' AND {$latest} ORDER BY a.id DESC", $student
        ), ARRAY_A);
        if ($wpdb->last_error) {
            return self::dbError();
        }
        $contexts=array_map(static fn($row)=>WorkflowPublication::context((int)$row['id'],(int)$row['target_id'],$student),$rows);
        try{$authorized=[];foreach(array_chunk($contexts,100) as $page){foreach(WorkflowSource::studentContexts($student,$page) as $context)$authorized[$context['evaluation']]=true;}}
        catch(\Throwable $error){WorkflowPublication::diagnose($error,'listing.access',$contexts);return new WP_Error('essay_scope_unavailable','현재 평가 참여 권한을 확인하지 못했습니다. 잠시 후 다시 확인해 주세요.',['status'=>$error->getCode()===403?403:503]);}
        $contexts=array_values(array_filter($contexts,static fn(array $context):bool=>isset($authorized[$context['evaluation']])));
        try{$publicationRows=WorkflowPublication::listing($student,$contexts);}
        catch(\Throwable $error){WorkflowPublication::diagnose($error,'listing',$contexts);return WorkflowPublication::accessError($error);}
        $items = [];
        foreach ($rows as $row) {
            if(!isset($authorized['essay.target:'.$row['target_id']]))continue;
            $publication=$publicationRows['essay.target:'.$row['target_id']]??null;
            if(!empty($publication['accessDenied']))continue;
            $timing = self::timing($row);
            if ($timing['window'] === 'upcoming' && $row['status'] === 'assigned') {
                continue;
            }
            $policy = self::policy($row);
            $items[] = ['id' => (int) $row['id'], 'title' => $row['title'] !== '' ? $row['title'] : $row['topic'], 'topic' => $row['topic'],
                'rubric' => self::publicRubric($policy['criteria']), 'limit' => self::questionLimit($row), 'mode' => $row['mode'] ?? 'fixed',
                'dialoguePolicy' => self::isSocratic($row) ? ['kind' => 'socratic', 'version' => 1] : null,
                'helpEnabled' => $policy['helpEnabled'], 'status' => $row['status'], 'turn' => (int) $row['turn'],
                'attempt' => (int) $row['attempt'], 'publicationStatus'=>$publication['publicationStatus']??'unavailable', 'published' => ($publication['publicationStatus']??'unavailable')==='available'&&(($publication['publicationManaged']??false)===true?($publication['published']??false):$row['published_at'] !== null),
                'closesAt' => self::stamp($row['closes_at']), 'closedReason' => $row['closed_reason'],
                'needsRubric' => !self::hasLevels($policy['criteria']) && $row['status'] !== 'graded', 'needsCoreQuestions' => false] + $timing;
        }
        return $items;
    }

    private static function canTestWindowed(array $row): bool
    {
        $actor = get_current_user_id();
        return $actor > 0 && $actor === (int) $row['student_id'] && $actor === (int) $row['teacher_id']
            && (int) $row['student_count'] === 1 && class_exists(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::class)
            && current_user_can(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress(Core\Plugin::TEACH));
    }

    public static function helpHistory(int $sessionId): array|WP_Error
    {
        global $wpdb;
        $table = $wpdb->prefix . 'oj_essay_help';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT turn, question, reply, asked_at, answered_at, request_key FROM {$table} WHERE session_id = %d ORDER BY id", $sessionId
        ), ARRAY_A);
        if ($wpdb->last_error) {
            return self::dbError();
        }
        return array_map(static fn ($row) => [
            'turn' => (int) $row['turn'], 'question' => $row['question'], 'reply' => $row['reply'],
            'at' => str_replace(' ', 'T', $row['asked_at']) . 'Z', 'requestId' => $row['request_key'],
            'answeredAt' => $row['answered_at'] === null ? null : str_replace(' ', 'T', $row['answered_at']) . 'Z',
        ], $rows);
    }

    public static function help(int $assignmentId, int $studentId, int $turn, string $question, string $requestId): array|WP_Error
    {
        global $wpdb;
        if ($turn < 1 || trim($question) === '' || str_contains($question, "\0") || preg_match('//u', $question) !== 1
            || mb_strlen($question, 'UTF-8') > 1000 || !preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $requestId)) {
            return new WP_Error('essay_help_input', '현재 문항에서 1,000자 이내로 도움을 요청해 주세요.', ['status' => 400]);
        }
        $table = $wpdb->prefix . 'oj_essay_help';
        if ($wpdb->query('START TRANSACTION') === false) {
            return self::dbError();
        }
        // Serialize only reservation against this student's current turn. The external call happens after commit.
        try {
            $row = self::row($assignmentId, $studentId, true, true);
            if (is_wp_error($row)) {
                return $row;
            }
            $policy = self::policy($row);
            if (!$policy['helpEnabled'] || !self::hasLevels($policy['criteria'])) {
                return new WP_Error('essay_help_disabled', '이 평가에서는 도움말을 사용할 수 없습니다.', ['status' => 403]);
            }
            $record = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE session_id = %d AND request_key = %s",
                $row['id'], $requestId), ARRAY_A);
            if ($wpdb->last_error) {
                return self::dbError();
            }
            if ($record && ($record['question'] !== $question || (int) $record['turn'] !== $turn || $record['request_key'] !== $requestId)) {
                return self::changedAnswer();
            }
            if ($record && $record['reply'] !== null) {
                return self::studentState($row);
            }
            if ($row['status'] !== 'active' || (int) $row['turn'] !== $turn || self::window($row) !== 'open') {
                return self::changedAnswer();
            }
            $now = time();
            $token = wp_generate_uuid4();
            $lease = ['lease_token' => $token, 'lease_until' => gmdate('Y-m-d H:i:s', $now + 180)];
            if ($record) {
                if ($record['lease_token'] !== null && (string) $record['lease_until'] > gmdate('Y-m-d H:i:s', $now)) {
                    return new WP_Error('essay_help_pending', '도움말을 준비 중입니다. 잠시 후 다시 확인해 주세요.', ['status' => 409]);
                }
                $id = (int) $record['id'];
                if (!$wpdb->update($table, $lease, ['id' => $id])) {
                    return self::dbError();
                }
            } else {
                $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE session_id = %d AND turn = %d", $row['id'], $turn));
                if ($wpdb->last_error || $count === null) {
                    return self::dbError();
                }
                if ((int) $count >= 3) {
                    return new WP_Error('essay_help_limit', '문항 하나에 도움말을 세 번까지 요청할 수 있습니다.', ['status' => 429]);
                }
                if (!$wpdb->insert($table, $lease + ['session_id' => $row['id'], 'turn' => $turn, 'slot' => (int) $count + 1,
                    'request_key' => $requestId, 'question' => $question, 'asked_at' => gmdate('Y-m-d H:i:s', $now)])) {
                    return self::dbError();
                }
                $id = (int) $wpdb->insert_id;
            }
            $committed = $wpdb->query('COMMIT') !== false;
            if (!$committed) {
                return self::dbError();
            }
        } finally {
            if (empty($committed)) {
                $wpdb->query('ROLLBACK');
            }
        }
        $owner = ['id' => $id, 'lease_token' => $token];
        $release = ['lease_token' => null, 'lease_until' => null];
        try {
            $messages = self::transcript($row, true);
            $history = $wpdb->get_results($wpdb->prepare("SELECT question, reply FROM {$table} WHERE session_id = %d AND turn = %d AND id <> %d
                AND reply IS NOT NULL ORDER BY id", $row['id'], $turn, $id), ARRAY_A) ?: [];
            $figures = array_map(static fn (array $f): string => $f['label'] . ' · ' . $f['title'], Figures::publicFor((int) $row['assignment_id']));
            $reply = InterviewAI::help($row['topic'], $messages[2 * $turn - 2]['text'], $question, $policy['aids'],
                array_map(static fn (array $h): array => ['question' => (string) $h['question'], 'reply' => (string) $h['reply']], $history),
                AssignmentInput::sentencesFor($policy['material'], $policy['criteria']), $figures, $policy);
        } catch (\Throwable $e) {
            if ($wpdb->update($table, $release, $owner) === false) {
                return self::dbError();
            }
            return new WP_Error('essay_help_provider', '도움 요청을 저장했습니다. 같은 요청으로 다시 시도해 주세요.', ['status' => 503]);
        }
        if ($wpdb->update($table, $release + ['reply' => $reply, 'answered_at' => gmdate('Y-m-d H:i:s')], $owner) === false) {
            return self::dbError();
        }
        return self::session($assignmentId, $studentId);
    }

    public static function message(string $role, string $text): array
    {
        return ['role' => $role, 'text' => $text, 'at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    public static function changedAnswer(): WP_Error
    {
        return new WP_Error('essay_turn_conflict', '이 문항의 상태가 바뀌었습니다. 저장된 대화를 다시 확인해 주세요.', ['status' => 409]);
    }

    /** Called under a short session/target row lock. The server timestamp here determines acceptance. */
    private static function acceptTurn(array $row, int $turn, ?string $answer): array|WP_Error
    {
        global $wpdb;
        if ($row['assignment_status'] !== 'deployed') {
            return self::missing();
        }
        if ($row['archived'] && $row['status'] === 'assigned') {
            return new WP_Error('essay_archived', '교사가 보관한 평가입니다. 보관을 해제하면 응시를 시작할 수 있습니다.', ['status' => 409]);
        }
        $now = time();
        $window = self::window($row, $now);
        $messages = json_decode($row['transcript'], true) ?: [];
        $sameAnswer = $answer !== null && ($messages[2 * $turn - 1]['role'] ?? null) === 'student'
            && $messages[2 * $turn - 1]['text'] === $answer;
        if ($row['status'] === 'graded') {
            return $answer === null || $sameAnswer ? ['row' => $row] : self::changedAnswer();
        }
        if (($row['mode'] ?? '') === 'socratic' && !self::isSocratic($row)) {
            return new WP_Error('essay_policy', '새 문답 방식의 확정된 설계와 정책을 확인해 주세요.', ['status' => 409]);
        }
        if (self::isSocratic($row) && ($row['closed_reason'] ?? '') === 'student_stop') {
            return $answer === null || $sameAnswer ? ['row' => $row, 'finalize' => true] : self::changedAnswer();
        }
        if ($window === 'upcoming') {
            return new WP_Error('essay_not_open', '아직 시작 시각 전입니다. 시작 시각 이후에 다시 열어 주세요.', ['status' => 409]);
        }
        if ($window === 'closed') {
            if ($row['status'] === 'assigned' || ($answer !== null && !$sameAnswer)) {
                return new WP_Error('essay_closed', ($row['closed_reason'] ?? '') === 'teacher_stop'
                    ? '선생님이 응시를 종료했습니다. 지금까지 나눈 대화로 채점합니다.' : '마감된 평가입니다. 마감 전까지 나눈 대화로 채점합니다.', ['status' => 409]);
            }
            return ['row' => $row, 'finalize' => true];
        }
        if ($window === 'grace' && $answer === null) {
            return ['row' => $row];
        }
        $policy = self::policy($row);
        if (!self::hasLevels($policy['criteria'])) {
            return new WP_Error('essay_rubric_required', '교사가 기존 평가에 루브릭 점수 단계를 등록하면 이어서 응시할 수 있습니다.', ['status' => 409]);
        }
        // A legacy group keeps its single policy. An entirely unstarted group can only start after the teacher sets its plan.
        if (($row['mode'] ?? 'fixed') === 'fixed' && !self::hasCoreQuestions($policy['criteria']) && !$row['cohort_started']) {
            return new WP_Error('essay_core_required', '교사가 공통 핵심 질문을 등록하면 평가를 시작할 수 있습니다.', ['status' => 409]);
        }
        $table = $wpdb->prefix . 'oj_essay_sessions';
        if ($answer !== null) {
            if ($row['status'] === 'active' && (int) $row['turn'] === $turn) {
                $messages[] = ['role' => 'student', 'text' => $answer, 'at' => gmdate('Y-m-d\TH:i:s\Z', $now)];
                $changes = ['transcript' => wp_json_encode($messages, JSON_UNESCAPED_UNICODE), 'status' => 'pending'];
                if (!$wpdb->update($table, $changes, ['id' => $row['id'], 'status' => 'active', 'turn' => $turn])) {
                    return self::dbError();
                }
                $row = $changes + $row;
                if ($window === 'grace') {
                    return ['row' => $row, 'finalize' => true];
                }
            } elseif (!$sameAnswer) {
                return self::changedAnswer();
            }
            if ((int) $row['turn'] > $turn) {
                return ['row' => $row];
            }
        }
        $state = self::view($row);
        if (!in_array($state['status'], ['assigned', 'pending'], true)) {
            return ['row' => $row];
        }
        $token = wp_generate_uuid4();
        $changes = ['status' => 'processing', 'lease_token' => $token, 'lease_until' => gmdate('Y-m-d H:i:s', $now + self::LEASE_SECONDS)];
        $schedule = null;
        if (empty($row['started_at'])) {
            $changes['started_at'] = gmdate('Y-m-d H:i:s', $now);
            if (self::duration($row) > 0) {
                $cutoff = self::deadline($changes + $row);
                $changes['deadline_at'] = gmdate('Y-m-d H:i:s', $cutoff);
                $schedule = $cutoff + self::FINAL_ANSWER_GRACE;
            }
        }
        if (!$wpdb->update($table, $changes, ['id' => $row['id']])) {
            return self::dbError();
        }
        return ['row' => $changes + $row, 'token' => $token, 'schedule' => $schedule];
    }

    public static function advance(int $assignmentId, int $studentId, int $turn, ?string $answer, ?int $expectedAttempt = null): array|WP_Error
    {
        global $wpdb;
        $reservation = null;
        if ($turn === 0 && $answer === null && class_exists(Participation::class)) {
            $native = self::row($assignmentId, $studentId, studentView: true);
            if (is_wp_error($native)) { return $native; }
            try { $reservation = Participation::prepare($native); }
            catch (\Throwable $error) { return Participation::error($error); }
        }
        if (($answer === null && $turn !== 0) || ($answer !== null && ($turn < 1 || trim($answer) === ''))) {
            return new WP_Error('essay_answer', '현재 문항에 답변을 입력해 주세요.', ['status' => 400]);
        }
        if ($wpdb->query('START TRANSACTION') === false) {
            return self::dbError();
        }
        try {
            $row = self::row($assignmentId, $studentId, true, true);
            if (!is_wp_error($row) && $expectedAttempt !== null && (int) $row['attempt'] !== $expectedAttempt) {
                return self::changedAnswer();
            }
            if (!is_wp_error($row) && $reservation !== null && !empty($reservation['reservationId'])) {
                $proof=(string)$reservation['reservationId'];
                if (!preg_match('/^[a-f0-9-]{36}$/D',$proof)
                    || (!empty($row['participation_reservation_id']) && $row['participation_reservation_id']!==$proof)
                    || (empty($row['participation_reservation_id']) && !empty($row['started_at']))) {
                    return new WP_Error('essay_participation','원래 응시 시작 준비의 연결을 확인하세요.',['status'=>409]);
                }
                if (empty($row['participation_reservation_id'])) {
                    if ($wpdb->update($wpdb->prefix.'oj_essay_sessions',['participation_reservation_id'=>$proof],['id'=>$row['id']])===false) { return self::dbError(); }
                    $row['participation_reservation_id']=$proof;
                }
            }
            $claim = is_wp_error($row) ? $row : self::acceptTurn($row, $turn, $answer);
            if (is_wp_error($claim)) {
                return $claim;
            }
            $committed = $wpdb->query('COMMIT') !== false;
            if (!$committed) {
                return self::dbError();
            }
        } finally {
            if (empty($committed)) {
                $wpdb->query('ROLLBACK');
            }
        }
        $row = $claim['row'];
        if (isset($claim['schedule'])) {
            Core\Plugin::scheduleTimedEnd((int) $row['id'], $claim['schedule']);
        }
        if ($reservation !== null || class_exists(Participation::class)) {
            try { Participation::begun($row, $reservation); }
            catch (\Throwable $error) {
                // No provider call has begun. Release only this request's native worker lease for an immediate exact-run retry.
                if (isset($claim['token']) && $wpdb->update($wpdb->prefix . 'oj_essay_sessions',
                    ['status' => 'pending', 'lease_token' => null, 'lease_until' => null],
                    ['id' => $row['id'], 'lease_token' => $claim['token']]) === false) { return self::dbError(); }
                return Participation::error($error);
            }
        }
        if (!empty($claim['finalize'])) {
            $result = self::finalize($assignmentId, $studentId, (int) $row['id']);
            return is_wp_error($result) ? $result : self::session($assignmentId, $studentId);
        }
        if (!isset($claim['token'])) {
            return self::studentState($row);
        }
        $token = $claim['token'];
        $table = $wpdb->prefix . 'oj_essay_sessions';
        $policy = self::policy($row);

        // No database lock or transaction spans the provider call. Only the current lease can publish a result.
        $messages = self::transcript($row, true);
        $limit = (int) $row['question_limit'];
        $beforeRequest = static function () use ($wpdb, $table, $row, $token): void {
            $now = time();
            $owner = $wpdb->prepare("id = %d AND status = 'processing' AND lease_token = %s AND lease_until > %s",
                $row['id'], $token, gmdate('Y-m-d H:i:s', $now));
            $until = $wpdb->prepare('%s', gmdate('Y-m-d H:i:s', $now + self::LEASE_SECONDS));
            $renewed = $wpdb->query("UPDATE {$table} SET lease_until = {$until} WHERE {$owner}");
            // MySQL reports zero changed rows when two calls start within the same second.
            if ($renewed === false || (!$renewed && !$wpdb->get_var("SELECT id FROM {$table} WHERE {$owner}"))) {
                throw new \RuntimeException('평가 응답 처리 권한을 다시 확인해 주세요.');
            }
        };
        $checkpoint = self::engineCheckpoint($row, $token);
        try {
            // Another attempt may have saved steps between our first read and lease acquisition.
            $saved = $wpdb->get_var($wpdb->prepare("SELECT COALESCE(question_bases, '{}') FROM {$table} WHERE id = %d AND lease_token = %s",
                $row['id'], $token));
            if (!is_string($saved)) {
                throw new \RuntimeException('평가 응답 처리 권한을 다시 확인해 주세요.');
            }
            $bases = json_decode($saved, true, flags: JSON_THROW_ON_ERROR) ?? [];
            $pending = $bases['_pending'] ?? [];
            unset($bases['_pending']);
            $turnNumber = (int) $row['turn'];
            if (($pending['turn'] ?? null) !== $turnNumber || ($pending['version'] ?? '') !== OJ_ESSAY_INTERVIEW_VERSION
                || ($pending['expires'] ?? 0) <= time()) {
                $pending = ['turn' => $turnNumber, 'version' => OJ_ESSAY_INTERVIEW_VERSION, 'expires' => time() + self::STEP_TTL, 'steps' => []];
            }
            $runStep = static function (array $input, callable $execute) use ($wpdb, $table, $row, $token, $turnNumber, $bases, &$pending): array {
                $mode = $input['mode'] ?? '';
                if (!in_array($mode, ['core_coverage', 'verify_core', 'core_probe'], true)) {
                    return $execute();
                }
                $key = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if ($pending['expires'] <= time()) {
                    $pending['steps'] = [];
                }
                $entry = $pending['steps'][$mode] ?? null;
                if (($entry['key'] ?? '') === $key && is_array($entry['result'] ?? null)) {
                    return $entry['result'];
                }
                $result = $execute(); // The engine validates the provider's returned fields and evidence before returning.
                $pending['steps'][$mode] = ['key' => $key, 'result' => $result];
                $pending['expires'] = time() + self::STEP_TTL;
                $stored = $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET question_bases = %s WHERE id = %d AND turn = %d AND status = 'processing'
                     AND lease_token = %s AND lease_until > %s",
                    wp_json_encode($bases + ['_pending' => $pending], JSON_UNESCAPED_UNICODE), $row['id'], $turnNumber, $token, gmdate('Y-m-d H:i:s')
                ));
                if (!$stored) {
                    throw new \RuntimeException('평가 응답의 중간 검토 결과를 저장하지 못했습니다.');
                }
                return $result;
            };
            // A 1.x fixed session already under way keeps the engine it started with.
            $legacy = Authoring::engineBlueprint($row) === null || (($row['mode'] ?? 'fixed') === 'fixed' && $row['ledger'] === null && (int) $row['turn'] > 0);
            $next = InterviewAI::checkpointing($checkpoint, static fn (): array => self::isSocratic($row) ? self::socraticStep($row, $policy, $messages, $bases, $beforeRequest) : ($legacy
                ? InterviewAI::next($row['topic'], $policy['criteria'], $messages, $limit, $policy['material'], $beforeRequest, $bases, $runStep)
                : self::adaptiveStep($row, $policy, $messages, $limit, $bases, $beforeRequest)));
            if (is_wp_error($next)) {
                throw new InterviewFailure('session.result');
            }
            if (isset($next['grade']) && (int) $row['turn'] > 0) {
                $update = ['status' => 'graded', 'finished_at' => gmdate('Y-m-d H:i:s')] + self::feedbackFields($row, $policy, $next['grade'], $messages, $next['ledger'] ?? null, $checkpoint);
                if (self::isSocratic($row)) {
                    $update['closed_reason'] = self::window($row) === 'closed' ? self::closeReason($row)
                        : (($next['ledger']['stopReason'] ?? '') === 'evidence_sufficient' ? 'evidence_sufficient' : 'review_required');
                }
                $last = (int) $row['turn'];
                if (!empty($next['coveredEarlier']) && isset($bases[$last])) {
                    $bases[$last]['coveredEarlier'] = ($bases[$last]['coveredEarlier'] ?? []) + $next['coveredEarlier'];
                }
                $update['question_bases'] = wp_json_encode($bases, JSON_UNESCAPED_UNICODE);
            } elseif (!empty($next['question']) && isset($next['basis']) && (self::isSocratic($row) || (int) $row['turn'] < $limit)) {
                return self::publishQuestion($row, $token, $policy, $bases, $next);
            } else {
                throw new InterviewFailure('session.result');
            }
        } catch (\Throwable $e) {
            if (!self::recordEngineIssue($row, $token, $e)) { return self::dbError(); }
            $released = $wpdb->update($table, ['status' => 'pending', 'lease_token' => null, 'lease_until' => null],
                ['id' => $row['id'], 'lease_token' => $token]);
            if ($released === false) {
                return self::dbError();
            }
            if (!$released) {
                return self::session($assignmentId, $studentId);
            }
            if ($e instanceof InterviewFailure && $e->getCode() === 202) { return self::session($assignmentId, $studentId); }
            $diagnostic = '';
            if (self::canTestWindowed($row)) {
                $stage = match (true) {
                    $e instanceof InterviewFailure => $e->stage,
                    $e instanceof \Error => 'php.error',
                    default => 'session.internal',
                };
                $diagnostic = ' 교사 점검 · ' . $stage;
            }
            if ($e instanceof \RuntimeException && $e->getCode() === 422) {
                return new WP_Error('essay_question_scope', '수업자료와 채점 기준에 맞는 질문을 확인하지 못했습니다. 같은 문제가 계속되면 담당 교사에게 알려 주세요.' . $diagnostic, ['status' => 422]);
            }
            $uncertain = $e instanceof InterviewFailure && $e->stage === 'gateway.uncertain';
            $message = $uncertain ? 'AI 요청 결과를 확정하지 못했습니다. 답변은 보관되어 있습니다. 같은 요청을 새로 만들지 말고 담당 교사에게 확인해 주세요.'
                : 'AI 응답을 확인하지 못했습니다. 답변은 보관되어 있으며, 저장된 상태를 확인한 뒤 이어서 처리할 수 있습니다.';
            return new WP_Error($uncertain ? 'essay_ai_uncertain' : 'essay_provider', $message . $diagnostic,
                ['status' => 503, 'aiProgress' => self::engineProgress(self::row($assignmentId, $studentId))]);
        }
        $update['lease_token'] = null;
        $update['lease_until'] = null;
        if ($wpdb->update($table, $update, ['id' => $row['id'], 'lease_token' => $token]) === false) {
            return self::dbError();
        }
        return self::session($assignmentId, $studentId);
    }

    /** Explicit student stop: the optional current answer is submitted only when the client chose that action. */
    public static function stop(int $assignmentId, int $studentId, int $attempt, int $turn, ?string $answer = null): array|WP_Error
    {
        global $wpdb;
        if (get_current_user_id() !== $studentId || $attempt < 1 || $turn < 1
            || ($answer !== null && !AssignmentInput::validText($answer, 6000))) {
            return new WP_Error('essay_stop', '현재 학생·회차·답변을 확인해 주세요.', ['status' => 400]);
        }
        if ($wpdb->query('START TRANSACTION') === false) { return self::dbError(); }
        try {
            $row = self::row($assignmentId, $studentId, true, true);
            if (is_wp_error($row)) { return $row; }
            if (!self::isSocratic($row) || $row['assignment_status'] !== 'deployed') {
                return new WP_Error('essay_stop', '이 문답 방식에서만 직접 마칠 수 있습니다.', ['status' => 409]);
            }
            if ((int) $row['attempt'] !== $attempt || (int) $row['turn'] !== $turn) { return self::changedAnswer(); }
            // Participation rights are independent of the availability of published results.
            try { if(!WorkflowSource::studentContexts($studentId,[WorkflowPublication::context($assignmentId,(int)$row['target_id'],$studentId)]))throw new \DomainException('현재 평가 참여 권한을 확인하세요.',403); }
            catch (\Throwable $error) { return new WP_Error('essay_stop_scope', '현재 응시 권한을 확인하지 못했습니다. 입력은 보관한 뒤 다시 확인해 주세요.', ['status' => $error->getCode() === 403 ? 403 : 503]); }
            try { WorkflowPublication::one($row,$studentId); }
            catch(\Throwable $error){WorkflowPublication::diagnose($error,'stop',[WorkflowPublication::context($assignmentId,(int)$row['target_id'],$studentId)]);if(WorkflowPublication::accessDenied($error))return WorkflowPublication::accessError($error,'essay_stop_scope');}
            $messages = json_decode($row['transcript'], true) ?: [];
            $same = $answer !== null && ($messages[2 * $turn - 1]['role'] ?? '') === 'student'
                && ($messages[2 * $turn - 1]['text'] ?? null) === $answer;
            $status = self::view($row)['status'];
            if ($status === 'graded') {
                if ($answer !== null && !$same) { return self::changedAnswer(); }
            } else {
                if (!in_array($status, ['active', 'pending'], true) || empty($row['started_at'])) {
                    return new WP_Error('essay_stop_busy', '진행 중인 응답을 확인한 뒤 다시 마쳐 주세요.', ['status' => 409]);
                }
                if ($answer !== null && !$same) {
                    if ($status !== 'active' || self::window($row) === 'closed') { return self::changedAnswer(); }
                    $messages[] = ['role' => 'student', 'text' => $answer, 'at' => gmdate('Y-m-d\TH:i:s\Z')];
                }
                $reason = in_array(self::window($row), ['closed', 'grace'], true) ? self::closeReason($row) : 'student_stop';
                $changes = ['status' => 'pending', 'closed_reason' => $reason,
                    'transcript' => wp_json_encode($messages, JSON_UNESCAPED_UNICODE), 'lease_token' => null, 'lease_until' => null];
                if ($wpdb->update($wpdb->prefix . 'oj_essay_sessions', $changes,
                    ['id' => $row['id'], 'attempt' => $attempt, 'turn' => $turn, 'status' => $row['status']]) === false) { return self::dbError(); }
            }
            $committed = $wpdb->query('COMMIT') !== false;
            if (!$committed) { return self::dbError(); }
        } finally {
            if (empty($committed)) { $wpdb->query('ROLLBACK'); }
        }
        if (class_exists(Participation::class)) {
            try { Participation::finishAfterCommit(($changes ?? []) + $row); }
            catch (\Throwable $error) { return Participation::error($error); }
        }
        $result = self::finalize($assignmentId, $studentId, (int) $row['id']);
        if (is_wp_error($result)) { return $result; }
        return self::session($assignmentId, $studentId);
    }

    /** A model call can cross the cutoff or a teacher can close the group while it is running. */
    private static function publishQuestion(array $row, string $token, array $policy, array $bases, array $next): array|WP_Error
    {
        global $wpdb;
        $assignment = (int) $row['assignment_id'];
        $student = (int) $row['student_id'];
        $table = $wpdb->prefix . 'oj_essay_sessions';
        $display = TeacherPersona::question($next['question'], $policy['tone'] ?? '');
        if ($wpdb->query('START TRANSACTION') === false) {
            return self::dbError();
        }
        try {
            $fresh = self::row($assignment, $student, true, true);
            if (is_wp_error($fresh)) {
                return $fresh;
            }
            if ($fresh['lease_token'] !== $token) {
                return self::studentState($fresh);
            }
            $now = time();
            $closed = self::window($fresh, $now) === 'closed';
            $update = ['status' => 'pending', 'lease_token' => null, 'lease_until' => null];
            if (!$closed) {
                $message = ['role' => 'assistant', 'text' => $display, 'at' => gmdate('Y-m-d\TH:i:s\Z', $now)];
                if ($display !== $next['question']) {
                    $message['canonicalText'] = $next['question'];
                }
                $record = json_decode($fresh['transcript'], true) ?: [];
                $turn = (int) $fresh['turn'] + 1;
                if (isset($next['ledger']['pacing'], $next['ledger']['questions'][$turn])) {
                    if ($next['ledger']['pacing']['clockMode'] === 'timed') {
                        $next = SocraticAI::atPublication($next, $now, self::deadline($fresh));
                    }
                    // Server elapsed time waiting for an issued question, including continuations.
                    // This interval is separate from the student's response time and is not pure model latency.
                    $last = $record ? end($record) : null;
                    $from = $last === null && !empty($fresh['started_at']) ? strtotime($fresh['started_at'] . ' UTC')
                        : ((($last['role'] ?? '') === 'student' && is_string($last['at'] ?? null)) ? strtotime($last['at']) : false);
                    $next['ledger']['questions'][$turn]['waitSeconds'] = $from === false ? null : max(0, $now - $from);
                }
                $record[] = $message;
                $bases[$turn] = $next['basis'];
                $update['status'] = 'active';
                $update['turn'] = $turn;
                $update['last_question_at'] = gmdate('Y-m-d H:i:s', $now);
                $update['transcript'] = wp_json_encode($record, JSON_UNESCAPED_UNICODE);
                $update['question_bases'] = wp_json_encode($bases, JSON_UNESCAPED_UNICODE);
                if (isset($next['ledger'])) {
                    $update['ledger'] = wp_json_encode($next['ledger'], JSON_UNESCAPED_UNICODE);
                }
            }
            if (!$wpdb->update($table, $update, ['id' => $fresh['id'], 'lease_token' => $token])) {
                return self::dbError();
            }
            $committed = $wpdb->query('COMMIT') !== false;
            if (!$committed) {
                return self::dbError();
            }
        } finally {
            if (empty($committed)) {
                $wpdb->query('ROLLBACK');
            }
        }
        if ($closed) {
            $graded = self::finalize($assignment, $student, (int) $row['id']);
            if (is_wp_error($graded)) {
                return $graded;
            }
        }
        return self::session($assignment, $student);
    }

    public static function focus(int $assignmentId, int $studentId, string $event, string $eventId,
        ?string $occurredAt = null, ?int $turn = null, ?int $detail = null, ?int $attempt = null, ?array $state = null): array|WP_Error
    {
        global $wpdb;
        $heartbeat = $event === 'heartbeat';
        if ((!$heartbeat && !in_array($event, self::EVENTS, true)) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $eventId)
            || ($detail !== null && ($event !== 'paste' || $detail < 0 || $detail > 100000))
            || ($attempt !== null && $attempt < 1) || ($state !== null && !FocusSignals::validState($state))) {
            return new WP_Error('essay_event', '화면 상태 기록을 확인해 주세요.', ['status' => 400]);
        }
        $observation = null;
        if ($occurredAt !== null) {
            if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $occurredAt)) {
                $observation = strtotime($occurredAt);
            }
            if (!is_int($observation) || $observation < 0) {
                return new WP_Error('essay_event_time', '기기에 기록된 시각을 확인해 주세요.', ['status' => 400]);
            }
        }
        $base = $wpdb->prefix . 'oj_essay_';
        if ($observation !== null && $observation > time()+300) {
            return new WP_Error('essay_event_time', '기기의 현재 시각을 확인해 주세요.', ['status'=>400]);
        }
        if ($wpdb->query('START TRANSACTION') === false) { return self::dbError(); }
        $committed=false;
        try {
            $session = $wpdb->get_row($wpdb->prepare(
                "SELECT s.id, s.status, s.attempt FROM {$base}sessions s WHERE s.assignment_id = %d AND s.student_id = %d AND " . self::latestAttemptSql() . ' FOR UPDATE',
                $assignmentId, $studentId
            ), ARRAY_A);
            if ($wpdb->last_error || !$session) { return $wpdb->last_error ? self::dbError() : self::missing(); }
            if ($attempt !== null && $attempt !== (int)$session['attempt']) {
                return new WP_Error('essay_event_attempt', '이전 응시의 화면 상태 기록입니다. 현재 응시를 다시 확인해 주세요.', ['status'=>409]);
            }
            $cache=null;
            $ongoing=in_array($session['status'],['active','pending','processing'],true);
            if ($heartbeat) {
                if ($ongoing) {
                    $cache=FocusSignals::observe($session,$event,$eventId,$occurredAt,$state,time());
                    if (is_wp_error($cache)) { return $cache; }
                }
                $result=['recorded'=>false,'heartbeat'=>true] + ($ongoing ? ['lastSeenAt'=>gmdate('Y-m-d\TH:i:s\Z')] : []);
            } else {
                $affected = $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$base}events (session_id, event_key, event_name, detail, turn, recorded_at, occurred_at, client_turn, received_after_grade)
                     SELECT id, %s, %s, NULLIF(%d, -1), turn, %s, NULLIF(%s,''), CASE WHEN %d BETWEEN 0 AND turn THEN %d ELSE NULL END,
                            CASE WHEN status = 'graded' THEN 1 ELSE 0 END FROM {$base}sessions
                     WHERE id = %d AND (status IN ('pending','processing','active')
                         OR (status = 'graded' AND %d = 1 AND started_at <= %s AND finished_at >= %s))
                     ON DUPLICATE KEY UPDATE event_key = {$base}events.event_key",
                    $eventId, $event, $detail ?? -1, gmdate('Y-m-d H:i:s'), $observation !== null ? gmdate('Y-m-d H:i:s', $observation) : '',
                    $turn ?? -1, $turn ?? -1, $session['id'], (int) ($observation !== null),
                    gmdate('Y-m-d H:i:s', ($observation ?? 0) + 300), gmdate('Y-m-d H:i:s', ($observation ?? 0) - 300)
                ));
                if ($affected === false) { return self::dbError(); }
                if ($affected > 0 && $ongoing) {
                    $cache=FocusSignals::observe($session,$event,$eventId,$occurredAt,$state,time());
                    if (is_wp_error($cache)) { return $cache; }
                }
                $result=['recorded'=>$affected>0];
            }
            if ($wpdb->query('COMMIT') === false) { return self::dbError(); }
            $committed=true;
            if ($cache!==null) { FocusSignals::remember((int)$session['id'],$cache); }
            return $result;
        } finally {
            if (!$committed) { $wpdb->query('ROLLBACK'); }
        }
    }

    /**
     * A teacher ends an unfinished attempt so the AI grades the dialogue so far. Only a started attempt that is
     * not being processed can be ended; an attempt already closed by time or by the student is left as it is.
     */
    public static function teacherStop(int $assignmentId, int $studentId): string|WP_Error
    {
        global $wpdb;
        $row = self::row($assignmentId, $studentId);
        if (is_wp_error($row)) { return $row; }
        if ($row['status'] === 'graded' || $row['status'] === 'assigned' || empty($row['started_at'])) { return 'skipped'; }
        if (self::window($row) === 'closed' || ($row['closed_reason'] ?? '') === 'student_stop') { return 'closed'; }
        if (self::view($row)['status'] === 'processing') { return 'busy'; }
        $updated = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}oj_essay_sessions SET closed_reason = 'teacher_stop'
            WHERE id = %d AND attempt = %d AND turn = %d AND status = %s AND (closed_reason IS NULL OR closed_reason = '')",
            $row['id'], $row['attempt'], $row['turn'], $row['status']));
        if ($updated === false) { return self::dbError(); }
        return $updated === 1 ? 'closed' : 'busy';
    }

    /**
     * Serialize deadline grading with the last answer, an existing worker, and a retake. An attempt with
     * no answer receives the rubric's unobserved scores without contacting the AI provider.
     */
    public static function finalize(int $assignmentId, int $studentId, ?int $expectedSessionId = null): string|WP_Error
    {
        global $wpdb;
        $table = $wpdb->prefix . 'oj_essay_sessions';
        if ($wpdb->query('START TRANSACTION') === false) {
            return self::dbError();
        }
        try {
            $row = self::row($assignmentId, $studentId, true);
            if (is_wp_error($row)) {
                return $row;
            }
            if ($expectedSessionId !== null && $expectedSessionId !== (int) $row['id']) {
                return 'skipped';
            }
            if ($row['status'] === 'graded') {
                return 'graded';
            }
            if ($row['status'] === 'assigned' || (self::window($row) !== 'closed'
                && !(self::isSocratic($row) && ($row['closed_reason'] ?? '') === 'student_stop'))) {
                return 'skipped';
            }
            $previous = self::view($row)['status'];
            if ($previous === 'processing') {
                return 'busy';
            }
            $token = wp_generate_uuid4();
            $changes = ['status' => 'processing', 'lease_token' => $token, 'lease_until' => gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS)];
            if (!$wpdb->update($table, $changes, ['id' => $row['id']])) {
                return self::dbError();
            }
            $committed = $wpdb->query('COMMIT') !== false;
            if (!$committed) {
                return self::dbError();
            }
        } finally {
            if (empty($committed)) {
                $wpdb->query('ROLLBACK');
            }
        }
        $policy = self::policy($row);
        $messages = self::transcript($row, true);
        $answers = count(array_filter($messages, static fn (array $message): bool => $message['role'] === 'student'));
        $checkpoint = self::engineCheckpoint($row, $token);
        try {
            if (class_exists(Participation::class)) { Participation::finishAfterCommit($row); }
            if ($answers === 0) {
                $items = [];
                foreach ($policy['criteria'] as $criterion) {
                    $items[] = ['label' => $criterion['label'], 'score' => $criterion['unobservedScore'], 'max' => $criterion['max'],
                        'reason' => '마감 전까지 답변이 없어 교사가 지정한 근거 부족 점수를 적용했습니다.', 'evidence' => '', 'observed' => false];
                }
                $grade = ['rubricVersion' => 2, 'items' => $items, 'total' => array_sum(array_column($items, 'score')),
                    'max' => array_sum(array_column($items, 'max'))];
                if (self::isSocratic($row)) {
                    $grade = ['items' => array_map(static fn(array $criterion): array => ['label' => $criterion['label'],
                        'score' => null, 'max' => $criterion['max'], 'assessmentState' => 'unobserved', 'evidenceStatus' => 'no_opportunity',
                        'reason' => '확인할 학생 답변이 없습니다.', 'evidence' => '', 'observed' => false], $policy['criteria'])];
                }
            } else {
                $renew = static function () use ($wpdb, $table, $row, $token): void {
                    $owner = $wpdb->prepare("id = %d AND lease_token = %s", $row['id'], $token);
                    $until = $wpdb->prepare('%s', gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS));
                    if ($wpdb->query("UPDATE {$table} SET lease_until = {$until} WHERE {$owner}") === false) {
                        throw new \RuntimeException('마감 채점 권한을 다시 확인해 주세요.');
                    }
                };
                $bases = json_decode((string) ($row['question_bases'] ?? '{}'), true) ?: [];
                unset($bases['_pending']);
                $engine = Authoring::engineBlueprint($row);
                $next = InterviewAI::checkpointing($checkpoint, static function () use ($row, $policy, $messages, $bases, $renew, $engine): array {
                if (self::isSocratic($row)) {
                    $next = self::socraticStep($row, $policy, $messages, $bases, $renew, self::closeReason($row));
                } elseif ($engine && $row['ledger'] !== null && end($messages)['role'] === 'student') {
                    // Grade the accepted final reply with the same support/understanding analysis as an ordinary last turn.
                    // Setting the interview limit to the number already issued prevents another question.
                    $next = self::adaptiveStep($row, $policy, $messages, (int) $row['turn'], $bases, $renew);
                } else {
                    $next = InterviewAI::next($row['topic'], $policy['criteria'], $messages, (int) $row['question_limit'], $policy['material'],
                        $renew, $bases, null, true);
                }
                return $next;
                });
                $grade = $next['grade'] ?? null;
                if (!is_array($grade)) {
                    throw new InterviewFailure('session.result');
                }
            }
        } catch (\Throwable $e) {
            if (!self::recordEngineIssue($row, $token, $e)) { return self::dbError(); }
            $wpdb->update($table, ['status' => $previous, 'lease_token' => null, 'lease_until' => null],
                ['id' => $row['id'], 'lease_token' => $token]);
            // The worker budget ran out between validated stages; the next request resumes from the checkpoint.
            if ($e instanceof InterviewFailure && $e->getCode() === 202) { return 'queued'; }
            return new WP_Error('essay_finalize', 'AI 채점을 완료하지 못했습니다. 다시 시도하거나 직접 채점해 주세요.', ['status' => 503]);
        }
        $fields = self::feedbackFields($row, $policy, $grade, $answers === 0 ? [] : $messages, $next['ledger'] ?? null, $checkpoint);
        $saved = $wpdb->update($table, ['status' => 'graded', 'finished_at' => gmdate('Y-m-d H:i:s'), 'closed_reason' => self::closeReason($row),
            'lease_token' => null, 'lease_until' => null] + $fields, ['id' => $row['id'], 'lease_token' => $token]);
        return $saved === false ? self::dbError() : ($saved ? 'graded' : 'busy');
    }

    /** Optional feedback failure (including exhausted worker budget) cannot hold or discard an acquired grade. */
    private static function feedbackFields(array $row, array $policy, array $grade, array $messages, ?array $ledger, callable $checkpoint): array
    {
        $base = self::gradeFields($row, $policy, $grade, $messages, $ledger, false);
        if (self::isSocratic($row) || $messages === [] || (!InterviewAI::available() && !isset($policy['tone']))) { return $base; }
        try {
            $content = Authoring::content($row);
            $value = InterviewAI::checkpointing($checkpoint, static fn (): array => InterviewAI::stage('fixed.feedback',
                compact('policy', 'content', 'grade', 'messages'), static fn (): array =>
                    AdaptiveAI::feedback($policy, $content['units'], $grade, $messages, $content['materials']),
                static function (array $value) use ($grade): void {
                    if (($value['total'] ?? null) !== ($grade['total'] ?? null) || ($value['max'] ?? null) !== ($grade['max'] ?? null)
                        || array_column($value['items'] ?? [], 'score') !== array_column($grade['items'] ?? [], 'score')) {
                        throw new InterviewFailure('grade.score');
                    }
                }));
            return self::gradeFields($row, $policy, $value, $messages, $ledger, false);
        } catch (\Throwable) { return $base; }
    }

    /** Only normalized public processing status leaves the private stage ledger. */
    private static function completion(array $row,array $state,?array $progress): ?array
    {
        $messages=$state['messages'];$last=$messages?end($messages):null;
        $finalAnswer=!self::isSocratic($row)&&(int)$row['question_limit']>0
            &&(int)$row['turn']>=(int)$row['question_limit']&&($last['role']??null)==='student';
        if($state['status']!=='graded'&&!$finalAnswer)return null;
        $reason=$row['closed_reason']??null;
        if(!in_array($reason,['time_limit','deadline','student_stop','teacher_stop','evidence_sufficient','review_required'],true))$reason=$finalAnswer?'question_limit':'completed';
        return ['state'=>$state['status']==='graded'?'completed':'submitted','reason'=>$reason,
            'answeredTurn'=>(int)$row['turn'],'savedAt'=>($last['role']??null)==='student'?($last['at']??null):null,
            'grading'=>$state['status']==='graded'?'teacher_review':($progress['state']??($state['status']==='processing'?'working':'queued'))];
    }

    private static function engineProgress(array|WP_Error $row): ?array
    {
        if (is_wp_error($row) || !in_array($row['status'] ?? '', ['active', 'pending', 'processing'], true)) { return null; }
        $bases = json_decode((string) ($row['question_bases'] ?? '{}'), true);
        $public = $bases['_pending']['engine']['public'] ?? null;
        if (!is_array($public) || !in_array($public['state'] ?? null, ['queued', 'working', 'recoverable', 'error'], true)
            || !in_array($public['kind'] ?? null, ['question', 'grading'], true)
            || !is_string($public['diagnosticRef'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $public['diagnosticRef'])) { return null; }
        $state=$public['state'];
        if($row['status']==='processing')$state=(string)$row['lease_until']>gmdate('Y-m-d H:i:s')?'working'
            :(in_array($state,['recoverable','error'],true)?$state:'queued');
        return ['state' => $state,
            'kind' => $public['kind'], 'diagnosticRef' => $public['diagnosticRef']];
    }

    private static function engineBases(array $row, string $token): array
    {
        global $wpdb;
        $saved = $wpdb->get_var($wpdb->prepare("SELECT COALESCE(question_bases, '{}') FROM {$wpdb->prefix}oj_essay_sessions
            WHERE id = %d AND attempt = %d AND turn = %d AND status = 'processing' AND lease_token = %s",
            $row['id'], $row['attempt'], $row['turn'], $token));
        if (!is_string($saved)) { throw new \RuntimeException('문답 처리 권한을 다시 확인해 주세요.'); }
        $bases = json_decode($saved, true, flags: JSON_THROW_ON_ERROR) ?? [];
        if (!is_array($bases)) { throw new \RuntimeException('문답 처리 기록을 확인해 주세요.'); }
        $pending = $bases['_pending'] ?? [];
        if (($pending['turn'] ?? null) !== (int) $row['turn'] || ($pending['version'] ?? null) !== OJ_ESSAY_INTERVIEW_VERSION
            || ($pending['expires'] ?? 0) <= time()) {
            $pending = ['turn' => (int) $row['turn'], 'version' => OJ_ESSAY_INTERVIEW_VERSION, 'expires' => time() + self::STEP_TTL, 'steps' => []];
        }
        $bases['_pending'] = $pending;
        return $bases;
    }

    private static function saveEngineBases(array $row, string $token, array $bases): void
    {
        global $wpdb;
        $json = wp_json_encode($bases, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 2097152) { throw new \RuntimeException('문답 중간 검토 기록이 기술 한도를 넘었습니다. 교사 확인이 필요합니다.'); }
        $saved = $wpdb->update($wpdb->prefix . 'oj_essay_sessions', ['question_bases' => $json],
            ['id' => $row['id'], 'attempt' => $row['attempt'], 'turn' => $row['turn'], 'status' => 'processing', 'lease_token' => $token]);
        if ($saved === false || (!$saved && !$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}oj_essay_sessions
            WHERE id = %d AND attempt = %d AND turn = %d AND status = 'processing' AND lease_token = %s",
            $row['id'], $row['attempt'], $row['turn'], $token)))) {
            throw new \RuntimeException('문답 중간 검토를 저장하지 못했습니다.');
        }
    }

    /** A soft worker budget yields only between validated stages, never an educational stop or score. */
    private static function engineCheckpoint(array $row, string $token): \Closure
    {
        $started = microtime(true); $completed = 0; $requests = 0;
        return static function (array $step, callable $execute, string $operation = 'run') use ($row, $token, $started, &$completed, &$requests): array {
            $name = $step['mode'] ?? '';
            if (!is_string($name) || !preg_match('/^(?:socratic|fixed)\.[a-z_]+$/D', $name)) { throw new InterviewFailure('session.result'); }
            if ($operation === 'before_request') {
                if ($requests > 0 && microtime(true) - $started >= 15.0) { throw new InterviewFailure('gateway.pending', 202); }
                ++$requests; return [];
            }
            $key = hash('sha256', wp_json_encode($step, JSON_UNESCAPED_UNICODE));
            $bases = self::engineBases($row, $token); $engine = $bases['_pending']['engine'] ?? [];
            $entry = $engine['stages'][$key] ?? ['generation' => 0];
            if ($operation === 'invalidate') {
                $engine['stages'][$key] = ['generation' => (int) $entry['generation'] + 1];
                $bases['_pending']['engine'] = $engine; self::saveEngineBases($row, $token, $bases);
                return ['generation' => (int) $entry['generation'] + 1];
            }
            if (isset($entry['result']) && is_array($entry['result'])) { return $entry['result']; }
            if ($completed > 0 && microtime(true) - $started >= 15.0) { throw new InterviewFailure('gateway.pending', 202); }
            if (count($engine['stages'] ?? []) > 64) { throw new \RuntimeException('문답 중간 검토가 기술 한도를 넘었습니다. 교사 확인이 필요합니다.'); }
            $request = 'essay-' . hash('sha256', wp_json_encode([$row['id'], $row['attempt'], $row['turn'], $key, $entry['generation']], JSON_UNESCAPED_UNICODE));
            $entry['requestId'] = $request;
            $engine['stages'][$key] = $entry;
            $engine['public'] = ['state' => 'working', 'kind' => str_starts_with($name, 'fixed.') ? 'grading' : 'question',
                'diagnosticRef' => substr(hash('sha256', $request), 0, 32)];
            $bases['_pending']['engine'] = $engine; self::saveEngineBases($row, $token, $bases);
            $result = $execute($request); // Domain validators run before this callback returns.
            $bases = self::engineBases($row, $token);
            $bases['_pending']['engine']['stages'][$key] = $entry + ['result' => $result];
            $bases['_pending']['expires'] = time() + self::STEP_TTL;
            self::saveEngineBases($row, $token, $bases); ++$completed;
            return $result;
        };
    }

    private static function recordEngineIssue(array $row, string $token, \Throwable $error): bool
    {
        global $wpdb;
        try {
            // A worker that lost its lease cannot write diagnostics into the replacement worker.
            if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}oj_essay_sessions
                WHERE id = %d AND attempt = %d AND turn = %d AND status = 'processing' AND lease_token = %s",
                $row['id'], $row['attempt'], $row['turn'], $token))) { return $wpdb->last_error === ''; }
            $bases = self::engineBases($row, $token); $engine = $bases['_pending']['engine'] ?? [];
            $diagnostic = InterviewAI::failureDiagnostic($error);
            $state = $diagnostic['kind'] === 'continuation' ? 'queued'
                : ($error instanceof InterviewFailure && !str_starts_with($error->stage, 'gateway.') ? 'recoverable' : 'error');
            $engine['public'] = ['state' => $state,
                'kind' => str_starts_with($diagnostic['operation'], 'fixed.') || self::window($row) === 'closed' ? 'grading' : 'question',
                'diagnosticRef' => substr(hash('sha256', $token . ':' . $row['id'] . ':' . $row['attempt'] . ':' . $row['turn']), 0, 32)];
            $engine['diagnostic'] = $diagnostic;
            $bases['_pending']['engine'] = $engine; self::saveEngineBases($row, $token, $bases);
            return true;
        } catch (\Throwable) { return false; }
    }
}
