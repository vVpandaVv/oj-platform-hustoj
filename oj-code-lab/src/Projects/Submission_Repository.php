<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Database\Installer;
use WP_Error;

/**
 * Submitted snapshots and their grades. check_* and ai_* columns are
 * reserved for the optional server check (P2) and AI draft (P3); P1 keeps
 * them 'off'. Lists never read the snapshot column.
 */
final class Submission_Repository {
    private const SUMMARY_COLUMNS = 'id, project_id, user_id, attempt_no, content_hash, checklist, reflection, submitted_at, check_status, ai_status, grade, feedback, score, graded_by, graded_at, released_at, previous_public, grade_revision';

    /**
     * @param list<array<string, mixed>> $snapshot
     * @param array<string, bool> $checklist
     * @param array<string, string> $reflection
     */
    public static function insert(int $project_id, int $user_id, int $attempt_no, array $snapshot, string $hash, array $checklist, array $reflection, string $now,?string $generation=null): int|false {
        global $wpdb;
        $columns=array(
            'project_id' => $project_id,
            'user_id' => $user_id,
            'attempt_no' => $attempt_no,
            'snapshot' => (string) wp_json_encode($snapshot),
            'content_hash' => $hash,
            'checklist' => (string) wp_json_encode((object) $checklist),
            'reflection' => (string) wp_json_encode((object) $reflection),
            'submitted_at' => $now,
            'check_status' => 'off',
            'ai_status' => 'off',
        );$formats=array('%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s');
        if($generation!==null){$columns['participation_generation']=$generation;$formats[]='%s';}
        $ok=$wpdb->insert(Installer::submissions_table(),$columns,$formats);
        return false === $ok ? false : (int) $wpdb->insert_id;
    }

    /** Indexed exact completed generation, without reading the submitted snapshot. */
    public static function participation_finished(int $project,int $student,string $generation): bool|WP_Error {
        global $wpdb;$id=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Installer::submissions_table().' WHERE project_id=%d AND user_id=%d AND participation_generation=%s LIMIT 1',$project,$student,$generation));
        return $wpdb->last_error!==''?self::failure():$id!==null;
    }
    /** @return array<string, mixed>|null|WP_Error */
    public static function latest(int $project_id, int $user_id): array|null|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $row = $wpdb->get_row($wpdb->prepare('SELECT ' . self::SUMMARY_COLUMNS . " FROM {$table} WHERE project_id = %d AND user_id = %d ORDER BY attempt_no DESC LIMIT 1", $project_id, $user_id), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return null === $row ? null : self::decode($row);
    }

    /** @return list<array<string, mixed>>|WP_Error */
    public static function for_learner(int $project_id, int $user_id, bool $with_snapshot): array|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $columns = self::SUMMARY_COLUMNS . ($with_snapshot ? ', check_result, snapshot' : '');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT {$columns} FROM {$table} WHERE project_id = %d AND user_id = %d ORDER BY attempt_no DESC", $project_id, $user_id), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return array_map(array(__CLASS__, 'decode'), $rows);
    }

    /** Frozen evidence only: the status screen never needs grading or an unsubmitted notebook. */
    public static function sources(int $project_id, int $user_id): array|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,attempt_no,submitted_at,snapshot,checklist,reflection FROM {$table} WHERE project_id=%d AND user_id=%d ORDER BY attempt_no DESC", $project_id, $user_id), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { return self::failure(); }
        return array_map(static fn(array $row): array => [
            'id'=>(int)$row['id'], 'attemptNo'=>(int)$row['attempt_no'], 'submittedAt'=>$row['submitted_at'],
            'snapshot'=>json_decode($row['snapshot'], true) ?? [], 'checklist'=>json_decode($row['checklist'], true) ?? [],
            'reflection'=>json_decode($row['reflection'], true) ?? [],
        ], $rows);
    }

    /** Read only the ordered (project, learner) pairs on a workspace page. */
    public static function workspace_page(array $pairs, bool $teacher, bool $today = false): array {
        if (!$pairs) { return []; }
        if (count($pairs)>100) { throw new \InvalidArgumentException('Invalid workspace page.'); }
        global $wpdb;
        $table = Installer::submissions_table();
        $work = Installer::work_table();
        $values = $args = [];
        foreach ($pairs as $i=>[$project,$student]) {
            $values[] = 'SELECT %d AS pos,%d AS project_id,%d AS user_id';
            array_push($args,$i,$project,$student);
        }
        $page = implode(' UNION ALL ', $values);
        $join = " LEFT JOIN {$work} w ON w.project_id=p.project_id AND w.user_id=p.user_id
            LEFT JOIN {$table} s ON s.id=(SELECT x.id FROM {$table} x WHERE x.project_id=p.project_id AND x.user_id=p.user_id ORDER BY x.attempt_no DESC LIMIT 1)";
        $fields = $teacher ? ',s.graded_at,s.grade,s.score,s.released_at,s.feedback,s.attempt_no,s.content_hash,s.submitted_at,s.grade_revision' : '';
        if (!$teacher && !$today) {
            $join .= " LEFT JOIN {$table} pub ON pub.id=(SELECT x.id FROM {$table} x WHERE x.project_id=p.project_id AND x.user_id=p.user_id
                AND (x.released_at IS NOT NULL OR x.previous_public IS NOT NULL) ORDER BY x.attempt_no DESC LIMIT 1)";
            $fields = ',pub.released_at,pub.previous_public,pub.feedback,pub.attempt_no,pub.content_hash,pub.submitted_at,pub.grade_revision,CASE WHEN pub.released_at IS NOT NULL THEN pub.grade END AS grade,
                CASE WHEN pub.released_at IS NOT NULL THEN pub.score END AS score';
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT w.id AS work_id,s.id AS submission_id$fields FROM ($page) p $join ORDER BY p.pos", ...$args), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows) || count($rows)!==count($pairs)) { throw new \RuntimeException('Assessment page unavailable.'); }
        return $rows;
    }

    /** @return array<string, mixed>|null|WP_Error One submission including its snapshot. */
    public static function find_with_snapshot(int $id): array|null|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $row = $wpdb->get_row($wpdb->prepare('SELECT ' . self::SUMMARY_COLUMNS . ", check_result, snapshot FROM {$table} WHERE id = %d", $id), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return null === $row ? null : self::decode($row);
    }

    /** @return array<string, mixed>|null|WP_Error */
    public static function find(int $id): array|null|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $row = $wpdb->get_row($wpdb->prepare('SELECT ' . self::SUMMARY_COLUMNS . " FROM {$table} WHERE id = %d", $id), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return null === $row ? null : self::decode($row);
    }

    /**
     * Latest attempt per learner, without snapshots (teacher roster).
     *
     * @param list<int> $user_ids
     * @return array<int, array<string, mixed>>|WP_Error
     */
    public static function latest_for_learners(int $project_id, array $user_ids, bool $status_only = false): array|WP_Error {
        if (array() === $user_ids) {
            return array();
        }
        global $wpdb;
        $table = Installer::submissions_table();
        $in = implode(',', array_fill(0, count($user_ids), '%d'));
        $columns = $status_only ? 's.id,s.user_id,s.submitted_at' : implode(', ', array_map(static fn (string $column): string => 's.' . trim($column), explode(',', self::SUMMARY_COLUMNS)));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT {$columns} FROM {$table} s INNER JOIN (SELECT user_id, MAX(attempt_no) AS attempt_no FROM {$table} WHERE project_id = %d AND user_id IN ({$in}) GROUP BY user_id) latest ON latest.user_id = s.user_id AND latest.attempt_no = s.attempt_no WHERE s.project_id = %d",
            array_merge(array($project_id), $user_ids, array($project_id))
        ), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        $result = array();
        foreach ($rows as $row) {
            $result[(int) $row['user_id']] = $status_only ? ['id'=>(int)$row['id'], 'submittedAt'=>$row['submitted_at']] : self::decode($row);
        }
        return $result;
    }

    /**
     * Stores a teacher-browser execution check for the exact snapshot it ran
     * (content hash guard); a stale or mismatched result is never written.
     *
     * @param array<string, mixed> $result
     */
    public static function save_check(int $id, string $content_hash, string $status, array $result): bool {
        global $wpdb;
        $table = Installer::submissions_table();
        $done = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET check_status = %s, check_result = %s WHERE id = %d AND content_hash = %s",
            $status, (string) wp_json_encode($result), $id, $content_hash
        ));
        // Callers check the hash first; 0 rows here means an identical re-save.
        return false !== $done && '' === $wpdb->last_error;
    }

    /**
     * Submissions of one assignment still to be checked (or all failed ones on retry).
     *
     * @return list<array<string, mixed>>|WP_Error
     */
    public static function check_queue(int $project_id, bool $retry, int $limit = 500): array|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $states = $retry ? "'off', 'failed', 'outdated'" : "'off', 'outdated'";
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id, attempt_no, content_hash FROM {$table} WHERE project_id = %d AND check_status IN ({$states}) ORDER BY id LIMIT %d",
            $project_id, $limit
        ), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        return array_map(static fn (array $row): array => array('id' => (int) $row['id'], 'userId' => (int) $row['user_id'], 'attemptNo' => (int) $row['attempt_no'], 'contentHash' => (string) $row['content_hash']), $rows);
    }

    /** Count actual attempts and each current learner's latest state, never snapshot or score columns. */
    public static function receipt_counts(array $scopes): array|WP_Error {
        global $wpdb;
        $sub = Installer::submissions_table();
        $work = Installer::work_table();
        $counts = $conditions = $args = [];
        $flush = static function () use (&$counts, &$conditions, &$args, $wpdb, $sub, $work): bool {
            if (!$conditions) { return true; }
            $where = implode(' OR ', $conditions);
            $sql = "SELECT current_rows.project_id, CASE WHEN s.released_at IS NOT NULL THEN 'released'
                    WHEN s.graded_at IS NOT NULL THEN 'graded' ELSE 'submitted' END AS state,
                    COUNT(*) AS learners, SUM(current_rows.attempts) AS attempts
                FROM (SELECT project_id,user_id,MAX(attempt_no) AS latest,COUNT(*) AS attempts
                      FROM {$sub} WHERE {$where} GROUP BY project_id,user_id) current_rows
                JOIN {$sub} s ON s.project_id=current_rows.project_id AND s.user_id=current_rows.user_id AND s.attempt_no=current_rows.latest
                GROUP BY current_rows.project_id,state
                UNION ALL SELECT project_id,'in_progress',COUNT(*),0 FROM {$work}
                WHERE submission_count=0 AND ({$where}) GROUP BY project_id";
            $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($args, $args)), ARRAY_A);
            if (!is_array($rows) || $wpdb->last_error !== '') { return false; }
            foreach ($rows as $row) {
                $id = (int)$row['project_id']; $state = $row['state'];
                $counts[$id][$state] = ($counts[$id][$state] ?? 0) + (int)$row['learners'];
                $counts[$id]['attempts'] = ($counts[$id]['attempts'] ?? 0) + (int)$row['attempts'];
            }
            $conditions = $args = [];
            return true;
        };
        foreach ($scopes as $scope) {
            $projects = $scope['projects'];
            foreach (array_chunk($scope['learners'], 150) as $users) {
                if (count($args) + count($projects) + count($users) > 450 && !$flush()) { return self::failure(); }
                $p = implode(',', array_fill(0, count($projects), '%d'));
                $u = implode(',', array_fill(0, count($users), '%d'));
                $conditions[] = "(project_id IN ({$p}) AND user_id IN ({$u}))";
                array_push($args, ...array_merge($projects, $users));
            }
        }
        return $flush() ? $counts : self::failure();
    }

    /** @return array<string, int>|WP_Error Submission count per check status. */
    public static function check_counts(int $project_id): array|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT check_status, COUNT(*) AS total FROM {$table} WHERE project_id = %d GROUP BY check_status", $project_id), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        $result = array();
        foreach ($rows as $row) {
            $result[(string) $row['check_status']] = (int) $row['total'];
        }
        return $result;
    }

    /** @param array<string, mixed> $grade */
    public static function save_grade(int $id, array $grade, string $feedback, float $score, int $grader, bool $release, string $now, ?int $expectedRevision=null): bool {
        global $wpdb;
        $table = Installer::submissions_table();
        $cas=$expectedRevision===null?'':$wpdb->prepare(' AND grade_revision = %d',$expectedRevision);
        $result = $release
            ? $wpdb->query($wpdb->prepare("UPDATE {$table} SET grade_revision = grade_revision + 1, grade = %s, feedback = %s, score = %f, graded_by = %d, graded_at = %s, released_at = %s WHERE id = %d{$cas}", (string) wp_json_encode($grade), $feedback, $score, $grader, $now, $now, $id))
            : $wpdb->query($wpdb->prepare("UPDATE {$table} SET grade_revision = grade_revision + 1, previous_public = CASE WHEN released_at IS NULL THEN previous_public ELSE JSON_OBJECT('grade', grade, 'feedback', feedback, 'score', score, 'releasedAt', released_at) END, grade = %s, feedback = %s, score = %f, graded_by = %d, graded_at = %s, released_at = NULL WHERE id = %d{$cas}", (string) wp_json_encode($grade), $feedback, $score, $grader, $now, $id));
        return 1 === $result;
    }

    /**
     * D-016: approve the saved feedback bundle without touching the score,
     * grade revision or release state. Guarded by the revision the caller read.
     */
    public static function approve_feedback(array $submission, int $user, string $now): bool {
        global $wpdb;
        $table = Installer::submissions_table();
        $grade = self::compose_grade((array) $submission['grade'], $submission['feedbackDetails'], true, $now, $user, $submission['published'] ?? null);
        return 1 === $wpdb->query($wpdb->prepare("UPDATE {$table} SET grade = %s WHERE id = %d AND grade_revision = %d AND graded_at IS NOT NULL",
            (string) wp_json_encode($grade), $submission['id'], $submission['gradeRevision']));
    }

    /**
     * D-016: the grade JSON keeps the score part (levels / points) and, added
     * later, the feedback bundle and its approval. Readers that only need the
     * score see the score part alone.
     *
     * @param array<string, mixed> $score Levels or points.
     * @param array<string, string> $details strengths / next / overall.
     * @return array<string, mixed>
     */
    public static function compose_grade(array $score, array $details, bool $approved, ?string $at, ?int $by, ?array $published = null): array {
        $grade = array_intersect_key($score, array_flip(array('levels', 'points')));
        foreach (self::DETAIL_KEYS as $key) {
            $grade[$key] = (string) ($details[$key] ?? '');
        }
        $grade['feedbackApproved'] = $approved;
        $grade['feedbackApprovedAt'] = $approved ? $at : null;
        $grade['feedbackApprovedBy'] = $approved ? $by : null;
        // D-017: what the last release showed the learner (kept until the next release).
        if (null !== $published) { $grade['published'] = $published; }
        return $grade;
    }

    /**
     * D-017: saves the feedback bundle on its own (report stage). The score, grade
     * revision and release stay; the feedback approval is cleared when the text
     * changes. A result released before D-017 first keeps what the learner saw.
     *
     * @param array<string, string> $details
     */
    public static function save_feedback(array $submission, string $feedback, array $details): bool {
        global $wpdb;
        $table = Installer::submissions_table();
        $unchanged = $submission['feedbackApproved'] && $feedback === $submission['feedback'] && $details === $submission['feedbackDetails'];
        $published = $submission['published'] ?? null;
        if (null === $published && null !== $submission['releasedAt']) {
            $published = self::release_view($submission, null, 'criteria', (string) $submission['releasedAt']);
        }
        $grade = self::compose_grade((array) $submission['grade'], $details, $unchanged,
            $unchanged ? $submission['feedbackApprovedAt'] : null, $unchanged ? $submission['feedbackApprovedBy'] : null, $published);
        return 1 === $wpdb->query($wpdb->prepare("UPDATE {$table} SET grade = %s, feedback = %s WHERE id = %d AND grade_revision = %d AND graded_at IS NOT NULL",
            (string) wp_json_encode($grade), $feedback, $submission['id'], $submission['gradeRevision']));
    }

    /**
     * D-017: the learner-visible part of a release. Feedback only when approved;
     * the special note only when it was approved and the teacher chose to include it.
     *
     * @return array<string, mixed>
     */
    public static function release_view(array $submission, ?string $note, string $scope, string $at): array {
        $approved = (bool) $submission['feedbackApproved'];
        $view = array('at' => $at, 'scope' => 'total' === $scope ? 'total' : 'criteria', 'feedbackApproved' => $approved,
            'feedback' => $approved ? (string) $submission['feedback'] : '');
        foreach (self::DETAIL_KEYS as $key) {
            $view[$key] = $approved ? (string) ($submission['feedbackDetails'][$key] ?? '') : '';
        }
        $view['note'] = null === $note || '' === trim($note) ? null : $note;
        return $view;
    }

    /** D-017: true when a new release would show the learner something different. */
    public static function release_differs(?array $shown, array $next): bool {
        if (null === $shown) { return true; }
        unset($shown['at'], $next['at']);
        $shown += array('note' => null, 'scope' => 'criteria');
        ksort($shown);
        ksort($next);
        return $shown !== $next;
    }

    public const DETAIL_KEYS = array('strengths', 'next', 'overall');

    /** @return array<string, string> */
    private static function details(?array $raw): array {
        $out = array();
        foreach (self::DETAIL_KEYS as $key) {
            $out[$key] = is_string($raw[$key] ?? null) ? $raw[$key] : '';
        }
        return $out;
    }

    /** Saved before D-016 (no flag) = the old single confirmation, so score and feedback both count as approved. */
    private static function feedback_approved(?array $raw, mixed $graded_at): bool {
        if (null === $raw || null === $graded_at) { return false; }
        return array_key_exists('feedbackApproved', $raw) ? true === $raw['feedbackApproved'] : true;
    }

    /**
     * Releases (or, D-017, re-releases) a score-approved result together with the
     * snapshot of what the learner sees. Feedback or note approvals made later
     * reach the learner only with the next release.
     */
    public static function publish(array $submission, ?array $view = null): bool {
        global $wpdb;
        $table = Installer::submissions_table();
        $now = current_time('mysql');
        $view = $view ?? self::release_view($submission, null, 'criteria', $now);
        $view['at'] = $now;
        $grade = self::compose_grade((array) $submission['grade'], $submission['feedbackDetails'], (bool) $submission['feedbackApproved'],
            $submission['feedbackApprovedAt'], $submission['feedbackApprovedBy'], $view);
        return 1 === $wpdb->query($wpdb->prepare("UPDATE {$table} SET grade = %s, released_at = %s WHERE id = %d AND grade_revision = %d AND graded_at IS NOT NULL",
            (string) wp_json_encode($grade), $now, $submission['id'], $submission['gradeRevision']));
    }

    /** @return list<array<string, mixed>>|WP_Error For privacy export. */
    public static function all_for_user(int $user_id): array|WP_Error {
        global $wpdb;
        $table = Installer::submissions_table();
        $rows = $wpdb->get_results($wpdb->prepare('SELECT ' . self::SUMMARY_COLUMNS . ", snapshot FROM {$table} WHERE user_id = %d", $user_id), ARRAY_A);
        return '' !== $wpdb->last_error ? self::failure() : array_map(array(__CLASS__, 'decode'), $rows);
    }

    public static function unlink_grader(int $user_id): int|false {
        global $wpdb;
        return $wpdb->update(Installer::submissions_table(), array('graded_by' => 0), array('graded_by' => $user_id), array('%d'), array('%d'));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function decode(array $row): array {
        $json = static function (mixed $value): array {
            $decoded = is_string($value) ? json_decode($value, true) : null;
            return is_array($decoded) ? $decoded : array();
        };
        $raw = null === ($row['grade'] ?? null) ? null : $json($row['grade']);
        $approved = self::feedback_approved($raw, $row['graded_at'] ?? null);
        $submission = array(
            'id' => (int) $row['id'],
            'projectId' => (int) $row['project_id'],
            'userId' => (int) $row['user_id'],
            'attemptNo' => (int) $row['attempt_no'],
            'contentHash' => (string) $row['content_hash'],
            'checklist' => $json($row['checklist'] ?? null),
            'reflection' => $json($row['reflection'] ?? null),
            'submittedAt' => $row['submitted_at'],
            'checkStatus' => (string) $row['check_status'],
            'aiStatus' => (string) $row['ai_status'],
            // Score part only: report, notes and workspace readers keep their earlier view.
            'grade' => null === $raw ? null : array_intersect_key($raw, array_flip(array('levels', 'points'))),
            'feedbackDetails' => self::details($raw),
            'feedbackApproved' => $approved,
            'feedbackApprovedAt' => $approved && is_string($raw['feedbackApprovedAt'] ?? null) ? $raw['feedbackApprovedAt'] : null,
            'feedbackApprovedBy' => $approved && is_int($raw['feedbackApprovedBy'] ?? null) ? $raw['feedbackApprovedBy'] : null,
            'feedback' => (string) ($row['feedback'] ?? ''),
            // D-017: teacher-side copy of the last release (null before D-017 or before any release).
            'published' => is_array($raw['published'] ?? null) ? $raw['published'] : null,
            'score' => null === ($row['score'] ?? null) ? null : (float) $row['score'],
            'gradedAt' => $row['graded_at'] ?? null,
            'gradeRevision' => (int) ($row['grade_revision'] ?? 0),
            'releasedAt' => $row['released_at'] ?? null,
        );
        $submission['publicResult'] = self::public_snapshot($row);
        if (array_key_exists('snapshot', $row)) {
            $submission['snapshot'] = $json($row['snapshot']);
        }
        if (array_key_exists('check_result', $row)) {
            $submission['checkResult'] = null === $row['check_result'] ? null : $json($row['check_result']);
        }
        return $submission;
    }

    /** The last private edit never supersedes the saved public snapshot. */
    public static function public_snapshot(array $row, bool $strict = false): ?array {
        $json = static function (mixed $value) use ($strict): array {
            if ($value === null) { return []; }
            $decoded = is_string($value) ? json_decode($value,true,512,$strict ? JSON_THROW_ON_ERROR : 0) : null;
            if ($strict && !is_array($decoded)) { throw new \UnexpectedValueException('Invalid assessment snapshot.'); }
            return is_array($decoded) ? $decoded : [];
        };
        if (($row['released_at'] ?? null) !== null) {
            return self::public_bundle(isset($row['grade']) ? $json($row['grade']) : null, (string)($row['feedback'] ?? ''),
                isset($row['score']) ? (float)$row['score'] : null, $row['released_at']);
        }
        if (!isset($row['previous_public'])) { return null; }
        $old = $json($row['previous_public']);
        if (!isset($old['releasedAt'])) { return null; }
        if ($strict && !is_numeric($old['score'] ?? null)) { throw new \UnexpectedValueException('Invalid assessment snapshot.'); }
        return self::public_bundle($json($old['grade']), (string)($old['feedback'] ?? ''), (float)$old['score'], $old['releasedAt']);
    }

    /**
     * D-016: a released result shows the feedback bundle only when it was approved; otherwise the score alone.
     * D-017: a release made since D-017 carries its own snapshot (feedback, special note, score scope), so
     * approvals made later reach the learner only with the next release. Earlier releases carry no note.
     */
    private static function public_bundle(?array $raw, string $feedback, ?float $score, mixed $released_at): array {
        $grade = null === $raw ? null : array_intersect_key($raw, array_flip(['levels','points']));
        $shown = is_array($raw['published'] ?? null) ? $raw['published'] : null;
        if (null !== $shown) {
            $approved = true === ($shown['feedbackApproved'] ?? false);
            $details = array();
            foreach (self::DETAIL_KEYS as $key) { $details[$key] = $approved && is_string($shown[$key] ?? null) ? $shown[$key] : ''; }
            $total = 'total' === ($shown['scope'] ?? '');
            return ['grade'=>$total ? null : $grade,
                'feedback'=>$approved && is_string($shown['feedback'] ?? null) ? $shown['feedback'] : '','score'=>$score,'releasedAt'=>$released_at,
                'feedbackApproved'=>$approved,'specialNote'=>is_string($shown['note'] ?? null) ? $shown['note'] : '',
                'scoreScope'=>$total ? 'total' : 'criteria'] + $details;
        }
        $approved = null !== $raw && (!array_key_exists('feedbackApproved', $raw) || true === $raw['feedbackApproved']);
        $details = $approved ? self::details($raw) : array_fill_keys(self::DETAIL_KEYS, '');
        return ['grade'=>$grade,
            'feedback'=>$approved ? $feedback : '','score'=>$score,'releasedAt'=>$released_at,'feedbackApproved'=>$approved,
            'specialNote'=>'','scoreScope'=>'criteria'] + $details;
    }

    private static function failure(): WP_Error {
        return new WP_Error('oj_code_lab_submission_failed', '제출 기록을 처리하지 못했습니다. 잠시 뒤 다시 시도해 주세요.', array('status' => 500));
    }
}
