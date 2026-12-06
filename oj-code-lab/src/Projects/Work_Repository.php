<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Database\Installer;
use OjCodeLab\Support\Database_Packet;
use WP_Error;

/**
 * One project notebook per learner and assignment. Summary columns
 * (state, counts, score, timestamps) serve every list; the cells column is
 * read only when one notebook is opened.
 */
final class Work_Repository {
    public const SUMMARY_COLUMNS = 'user_id, state, cell_count, has_error, submission_count, score, last_saved_at, last_submitted_at';

    /** @return array<string, mixed>|null|WP_Error */
    public static function find(int $project_id, int $user_id): array|null|WP_Error {
        global $wpdb;
        $table = Installer::work_table();
        $row = $wpdb->get_row($wpdb->prepare('SELECT ' . self::SUMMARY_COLUMNS . ", cells, checklist, revision, participation_generation, participation_state FROM {$table} WHERE project_id = %d AND user_id = %d", $project_id, $user_id), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        if (null === $row) {
            return null;
        }
        $cells = json_decode((string) $row['cells'], true);
        $checklist = json_decode((string) $row['checklist'], true);
        $summary = self::summary($row);
        $summary['participation']=['generation'=>$row['participation_generation']??null,'state'=>$row['participation_state']??'not_started'];
        $summary['cells'] = is_array($cells) && array_is_list($cells) ? $cells : array();
        $summary['revision'] = (int) $row['revision'];
        $summary['checklist'] = is_array($checklist) ? $checklist : array();
        return $summary;
    }

    /** Current generation only; no notebook cells or checklist are read by a monitor. */
    public static function participation(int $project,int $student): array|null|WP_Error {
        global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT participation_generation,participation_state FROM '.Installer::work_table().' WHERE project_id=%d AND user_id=%d',$project,$student),ARRAY_A);
        if($wpdb->last_error!=='')return self::failure();return $row===null?null:['generation'=>$row['participation_generation'],'state'=>$row['participation_state']??'not_started'];
    }

    /** Caller holds the same per-project/student native start/submit lock. Never replaces answers. */
    public static function start_participation(array $project,int $user,string $generation): array|WP_Error {
        $work=self::find($project['internalId'],$user);if(is_wp_error($work))return $work;
        if($work===null){$created=self::save($project['internalId'],$user,Project_Cells::from_starter($project['starter']),[],0);if(is_wp_error($created))return $created;$work=self::find($project['internalId'],$user);if(is_wp_error($work)||$work===null)return $work??self::failure();}
        if(($work['participation']['state']??'')==='active')return $work;
        global $wpdb;$table=Installer::work_table();
        $written=$wpdb->query($wpdb->prepare("UPDATE {$table} SET participation_generation=%s,participation_state='active' WHERE project_id=%d AND user_id=%d AND revision=%d AND (participation_state IS NULL OR participation_state='finished')",$generation,$project['internalId'],$user,$work['revision']));
        if($written!==1)return new WP_Error('oj_code_lab_start_conflict','다른 창에서 평가를 시작했습니다. 다시 불러오세요.',['status'=>409]);
        return self::find($project['internalId'],$user)??self::failure();
    }

    /**
     * Compare-and-set save; revision 0 creates the row.
     *
     * @param list<array<string, mixed>> $cells
     * @param array<string, bool> $checklist
     * @return array{revision: int, updatedAt: string}|WP_Error
     */
    public static function save(int $project_id, int $user_id, array $cells, array $checklist, int $expected_revision): array|WP_Error {
        global $wpdb;
        $table = Installer::work_table();
        $encoded = wp_json_encode($cells);
        if (false === $encoded) {
            return self::failure();
        }
        $limit = Database_Packet::payload_limit(Project_Cells::MAX_PAYLOAD_BYTES);
        if (is_wp_error($limit)) {
            return $limit;
        }
        if (strlen($encoded) > $limit) {
            return new WP_Error('oj_code_lab_payload_too_large', sprintf('현재 서버에서 저장할 내용은 최대 약 %sMB입니다. 그래프가 많은 셀의 출력을 지우고 다시 시도해 주세요.', round($limit / 1_000_000, 1)), array('status' => 413, 'maxBytes' => $limit));
        }
        $now = current_time('mysql');
        $check = (string) wp_json_encode((object) $checklist);
        $has_error = Project_Cells::has_error($cells) ? 1 : 0;
        if (0 === $expected_revision) {
            $result = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$table} (project_id, user_id, cells, revision, state, checklist, cell_count, has_error, submission_count, last_saved_at) VALUES (%d, %d, %s, 1, 'in_progress', %s, %d, %d, 0, %s)",
                $project_id, $user_id, $encoded, $check, count($cells), $has_error, $now
            ));
        } else {
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET cells = %s, checklist = %s, cell_count = %d, has_error = %d, last_saved_at = %s, revision = revision + 1 WHERE project_id = %d AND user_id = %d AND revision = %d",
                $encoded, $check, count($cells), $has_error, $now, $project_id, $user_id, $expected_revision
            ));
        }
        if (false === $result) {
            return self::failure();
        }
        if (0 === $result) {
            return new WP_Error('oj_code_lab_notebook_conflict', '다른 탭이나 기기에서 프로젝트 노트북이 바뀌었습니다. 현재 내용을 다운로드한 뒤 최신 내용을 불러와 주세요.', array('status' => 409));
        }
        return array('revision' => $expected_revision + 1, 'updatedAt' => $now);
    }

    /**
     * Marks a submission inside the caller's transaction. Fails when the
     * notebook changed or another submission was counted meanwhile.
     */
    public static function mark_submitted(int $project_id, int $user_id, int $revision, int $previous_count, string $now): bool {
        global $wpdb;
        $table = Installer::work_table();
        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET state = 'submitted', participation_state = CASE WHEN participation_generation IS NULL THEN NULL ELSE 'finished' END, submission_count = submission_count + 1, last_submitted_at = %s, score = NULL WHERE project_id = %d AND user_id = %d AND revision = %d AND submission_count = %d",
            $now, $project_id, $user_id, $revision, $previous_count
        ));
        return 1 === $result;
    }

    public static function set_result(int $project_id, int $user_id, string $state, ?float $score): bool {
        global $wpdb;
        $table = Installer::work_table();
        $result = null === $score
            ? $wpdb->query($wpdb->prepare("UPDATE {$table} SET state = %s, score = NULL WHERE project_id = %d AND user_id = %d", $state, $project_id, $user_id))
            : $wpdb->query($wpdb->prepare("UPDATE {$table} SET state = %s, score = %f WHERE project_id = %d AND user_id = %d", $state, $score, $project_id, $user_id));
        return false !== $result;
    }

    /**
     * @param list<int> $user_ids
     * @return array<int, array<string, mixed>>|WP_Error
     */
    public static function summaries(int $project_id, array $user_ids): array|WP_Error {
        if (array() === $user_ids) {
            return array();
        }
        global $wpdb;
        $table = Installer::work_table();
        $in = implode(',', array_fill(0, count($user_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT ' . self::SUMMARY_COLUMNS . " FROM {$table} WHERE project_id = %d AND user_id IN ({$in})", array_merge(array($project_id), $user_ids)), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        $result = array();
        foreach ($rows as $row) {
            $result[(int) $row['user_id']] = self::summary($row);
        }
        return $result;
    }

    /**
     * A learner's rows for several assignments (student list).
     *
     * @param list<int> $project_ids
     * @return array<int, array<string, mixed>>|WP_Error
     */
    public static function for_user(int $user_id, array $project_ids): array|WP_Error {
        if (array() === $project_ids) {
            return array();
        }
        global $wpdb;
        $table = Installer::work_table();
        $in = implode(',', array_fill(0, count($project_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT project_id, ' . self::SUMMARY_COLUMNS . " FROM {$table} WHERE user_id = %d AND project_id IN ({$in})", array_merge(array($user_id), $project_ids)), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        $result = array();
        foreach ($rows as $row) {
            $result[(int) $row['project_id']] = self::summary($row);
        }
        return $result;
    }

    /**
     * Learner counts by state for assignment cards.
     *
     * @param list<int> $project_ids
     * @return array<int, array<string, int>>|WP_Error
     */
    public static function state_counts(array $project_ids): array|WP_Error {
        if (array() === $project_ids) {
            return array();
        }
        global $wpdb;
        $table = Installer::work_table();
        $in = implode(',', array_fill(0, count($project_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT project_id, state, COUNT(*) AS total FROM {$table} WHERE project_id IN ({$in}) GROUP BY project_id, state", $project_ids), ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return self::failure();
        }
        $result = array();
        foreach ($rows as $row) {
            $result[(int) $row['project_id']][(string) $row['state']] = (int) $row['total'];
        }
        return $result;
    }

    /** @return list<array<string, mixed>>|WP_Error Rows with cells, for privacy export. */
    public static function all_for_user(int $user_id): array|WP_Error {
        global $wpdb;
        $table = Installer::work_table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT project_id, cells, checklist, state, submission_count, score, last_saved_at, last_submitted_at FROM {$table} WHERE user_id = %d", $user_id), ARRAY_A);
        return '' !== $wpdb->last_error ? self::failure() : $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function summary(array $row): array {
        return array(
            'state' => (string) $row['state'],
            'cellCount' => (int) $row['cell_count'],
            'hasError' => (bool) $row['has_error'],
            'submissionCount' => (int) $row['submission_count'],
            'score' => null === $row['score'] ? null : (float) $row['score'],
            'savedAt' => $row['last_saved_at'],
            'submittedAt' => $row['last_submitted_at'],
        );
    }

    private static function failure(): WP_Error {
        return new WP_Error('oj_code_lab_project_work_failed', '프로젝트 노트북을 처리하지 못했습니다. 내용을 유지한 채 다시 시도해 주세요.', array('status' => 500));
    }
}
