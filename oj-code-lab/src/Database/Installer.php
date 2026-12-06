<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Database;

use OjCodeLab\Datasets\Sample_Dataset_Seeder;
use OjCodeLab\Projects\Sample_Projects;

final class Installer {
    public const SCHEMA_VERSION = '6';
    public static function maybe_install(): void {
        if (! self::ready()) {
            self::install();
            return;
        }
        // Bundled sample templates can gain content without a schema change.
        Sample_Projects::maybe_sync();
    }

    public static function install(): void {
        $previous = (string) get_option('oj_code_lab_db_version');
        $first_install = '' === $previous;
        self::create_notebooks_table();
        self::create_datasets_table();
        self::create_dataset_cache_table();
        self::create_uploads_table();
        self::create_project_tables();
        global $wpdb;
        if (! self::tables_exist()) {
            update_option('oj_code_lab_install_error', '필수 테이블 생성에 실패했습니다.', false);
            return;
        }
        $error = self::column_error();
        if ($error !== null) {
            update_option('oj_code_lab_install_error', $error, false);
            return;
        }
        if ($first_install) {
            $seeded = Sample_Dataset_Seeder::restore_missing();
            if (is_wp_error($seeded)) {
                update_option('oj_code_lab_install_error', $seeded->get_error_message(), false);
                return;
            }
        }
        // Legacy (schema 1) cache timestamps used site time. Cache content is disposable.
        if (! $first_install && version_compare($previous, '2', '<')) {
            if (false === $wpdb->query('DELETE FROM ' . self::dataset_cache_table())) {
                update_option('oj_code_lab_install_error', '캐시 시간대 마이그레이션에 실패했습니다.', false);
                return;
            }
        }
        Notebook_Repository::backfill_summaries();
        if ('' !== $wpdb->last_error) {
            update_option('oj_code_lab_install_error', '노트북 요약 마이그레이션에 실패했습니다.', false);
            return;
        }
        // Schema 3 (1.5.0): bundled project templates. Capabilities are granted
        // only on the addon permission screen (D-012).
        $samples = Sample_Projects::sync();
        if (is_wp_error($samples)) {
            update_option('oj_code_lab_install_error', $samples->get_error_message(), false);
            return;
        }
        update_option(Sample_Projects::VERSION_OPTION, Sample_Projects::VERSION, true);
        delete_option('oj_code_lab_install_error');
        update_option('oj_code_lab_db_version', self::SCHEMA_VERSION, false);
    }

    public static function notebooks_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oj_code_lab_notebooks';
    }

    public static function datasets_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oj_code_lab_datasets';
    }

    public static function dataset_cache_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oj_code_lab_dataset_cache';
    }

    public static function uploads_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oj_code_lab_uploads';
    }

    public static function projects_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oj_code_lab_projects';
    }

    public static function work_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oj_code_lab_project_work';
    }

    public static function submissions_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oj_code_lab_project_submissions';
    }

    /** @return list<string> */
    public static function all_tables(): array {
        return array(self::notebooks_table(), self::datasets_table(), self::dataset_cache_table(), self::uploads_table(),
            self::projects_table(), self::work_table(), self::submissions_table());
    }

    /**
     * Schema 3: project templates/assignments, one notebook per learner and
     * assignment, and submitted snapshots. Lists read only summary columns;
     * the longtext notebook columns are read one learner at a time.
     */
    private static function create_project_tables(): void {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $projects = self::projects_table();
        $work = self::work_table();
        $submissions = self::submissions_table();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$projects} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            uuid char(36) NOT NULL,
            kind varchar(16) NOT NULL,
            source_id bigint(20) unsigned NULL,
            sample_key varchar(64) NULL,
            owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            context_type varchar(16) NULL,
            context_id varchar(64) NULL,
            context_label varchar(191) NULL,
            visibility varchar(16) NOT NULL DEFAULT 'private',
            status varchar(16) NOT NULL,
            title varchar(191) NOT NULL,
            summary varchar(500) NOT NULL DEFAULT '',
            brief longtext NOT NULL,
            starter longtext NOT NULL,
            rubric longtext NOT NULL,
            solution longtext NOT NULL,
            settings longtext NOT NULL,
            teacher_report longtext NULL,
            report_revision bigint(20) unsigned NOT NULL DEFAULT 0,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            published_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uuid (uuid),
            KEY context_status (context_type, context_id, status),
            KEY owner_kind (owner_user_id, kind),
            KEY kind_visibility (kind, visibility),
            KEY sample_key (sample_key)
        ) {$charset_collate};");
        dbDelta("CREATE TABLE {$work} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            project_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            cells longtext NOT NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            state varchar(16) NOT NULL DEFAULT 'in_progress',
            checklist text NOT NULL,
            cell_count int(10) unsigned NOT NULL DEFAULT 0,
            has_error tinyint(1) NOT NULL DEFAULT 0,
            submission_count int(10) unsigned NOT NULL DEFAULT 0,
            score decimal(10,2) NULL,
            last_saved_at datetime NULL,
            last_submitted_at datetime NULL,
            participation_generation varchar(96) NULL,
            participation_state varchar(16) NULL,
            teacher_note text NULL,
            note_revision bigint(20) unsigned NOT NULL DEFAULT 0,
            note_included tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY project_user (project_id, user_id),
            KEY project_state (project_id, state),
            KEY user_id (user_id)
        ) {$charset_collate};");
        dbDelta("CREATE TABLE {$submissions} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            project_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            attempt_no int(10) unsigned NOT NULL,
            snapshot longtext NOT NULL,
            content_hash char(64) NOT NULL,
            checklist text NOT NULL,
            reflection text NOT NULL,
            submitted_at datetime NOT NULL,
            check_status varchar(16) NOT NULL DEFAULT 'off',
            check_result text NULL,
            ai_status varchar(16) NOT NULL DEFAULT 'off',
            ai_draft text NULL,
            grade text NULL,
            feedback text NULL,
            score decimal(10,2) NULL,
            graded_by bigint(20) unsigned NULL,
            graded_at datetime NULL,
            released_at datetime NULL,
            previous_public longtext NULL,
            grade_revision bigint(20) unsigned NOT NULL DEFAULT 0,
            participation_generation varchar(96) NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY project_user_attempt (project_id, user_id, attempt_no),
            KEY user_id (user_id),
            KEY graded_by (graded_by),
            KEY participation_generation (project_id,user_id,participation_generation)
        ) {$charset_collate};");
    }

    private static function create_notebooks_table(): void {
        global $wpdb;

        $table = self::notebooks_table();
        $charset_collate = $wpdb->get_charset_collate();

        // One row per learner: this addon gives each student a single
        // scratch notebook, not a multi-file project — isolation between
        // students comes from keying every row on their own user_id.
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            cells longtext NOT NULL,
            updated_at datetime NOT NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            cell_count int(10) unsigned NULL,
            has_error tinyint(1) NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_id (user_id)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function create_datasets_table(): void {
        global $wpdb;

        $table = self::datasets_table();
        $charset_collate = $wpdb->get_charset_collate();

        // Teacher-curated shortcuts (docs/README §데이터 불러오기): each row
        // is one dataset that shows up in every student's "추천 데이터"
        // list. `source` picks which of the other columns is meaningful —
        // 'kaggle' uses kaggle_owner/kaggle_slug (+ optional file_name),
        // 'url' uses source_url (공공데이터포털 direct links, GitHub raw
        // CSVs, or anything on the school's own server), and 'upload' uses
        // upload_key to find a file the teacher sent straight to this
        // plugin (see Datasets\Upload_Store). file_name is always the
        // display/download name shown to students. sample_key is NULL for
        // anything a teacher added themselves; for a bundled sample
        // (Datasets\Sample_Dataset_Seeder) it's that sample's stable id,
        // used to tell "never seeded" apart from "a teacher deleted it" so
        // restoring defaults never creates duplicates.
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            label varchar(191) NOT NULL,
            icon varchar(8) NOT NULL DEFAULT '',
            source varchar(20) NOT NULL DEFAULT 'kaggle',
            kaggle_owner varchar(191) NULL,
            kaggle_slug varchar(191) NULL,
            source_url varchar(500) NULL,
            upload_key varchar(64) NULL,
            file_name varchar(255) NULL,
            sample_key varchar(64) NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            sort_order int(10) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY sort_order (sort_order),
            KEY sample_key (sample_key)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function create_dataset_cache_table(): void {
        global $wpdb;

        $table = self::dataset_cache_table();
        $charset_collate = $wpdb->get_charset_collate();

        // Fetched dataset bytes, keyed by an opaque sha1 of whatever the
        // caller used to identify the source (a Kaggle "owner/slug/file"
        // triplet or a raw URL — see Datasets\Dataset_Cache). Kept in the
        // database rather than a private filesystem directory: there is no
        // extra folder/permission for an operator to provision, and a
        // handful of classroom-sized CSVs (see Support\Dataset_Limits) is a
        // trivial amount of row storage. Rows past the 24h TTL are reaped
        // by Jobs\Dataset_Cache_Cleanup, not left to grow unbounded.
        $sql = "CREATE TABLE {$table} (
            cache_key char(40) NOT NULL,
            content longblob NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (cache_key),
            KEY created_at (created_at)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function create_uploads_table(): void {
        global $wpdb;

        $table = self::uploads_table();
        $charset_collate = $wpdb->get_charset_collate();

        // Teacher-uploaded dataset files ("자체 서버 데이터" — see
        // Datasets\Upload_Store). Addressed only by an opaque UUID key;
        // Database\Dataset_Repository.file_name carries the display name
        // separately, so nothing here is ever used to build a path.
        $sql = "CREATE TABLE {$table} (
            upload_key char(36) NOT NULL,
            content longblob NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (upload_key)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function ready(): bool {
        return get_option('oj_code_lab_db_version') === self::SCHEMA_VERSION
            && ! get_option('oj_code_lab_install_error') && self::tables_exist();
    }

    /** Recheck install postconditions before dispatch or an explicit health report. */
    public static function storage_ready(): bool {
        return self::ready() && self::column_error() === null;
    }

    private static function column_error(): ?string {
        global $wpdb;
        $required = [
            self::notebooks_table() => ['revision', 'cell_count', 'has_error'],
            self::projects_table() => ['teacher_report', 'report_revision'],
            self::submissions_table() => ['previous_public', 'grade_revision','participation_generation'],
            self::work_table() => ['teacher_note', 'note_revision', 'note_included','participation_generation','participation_state'],
        ];
        $names = array_merge(...array_values($required));
        $in = implode(',', array_fill(0, count($names), '%s'));
        $sql = $wpdb->prepare("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s) AND COLUMN_NAME IN ($in)",
            ...array_merge(array_keys($required), $names));
        $rows = is_string($sql) && $sql !== '' ? $wpdb->get_results($sql, ARRAY_A) : null;
        $found = [];
        if (is_array($rows) && $wpdb->last_error === '') {
            foreach ($rows as $row) { $found[$row['TABLE_NAME']][] = $row['COLUMN_NAME']; }
        }
        foreach ($required as $table => $columns) {
            if (array_diff($columns, $found[$table] ?? [])) {
                return $table === self::notebooks_table() ? '노트북 스키마 변경에 실패했습니다.' : '교사 보고서 스키마 변경에 실패했습니다.';
            }
        }
        return null;
    }

    public static function tables_exist(): bool {
        global $wpdb;
        $expected = self::all_tables();
        $in = implode(',', array_fill(0, count($expected), '%s'));
        $sql = $wpdb->prepare("SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME IN ($in)", ...$expected);
        if (! is_string($sql) || $sql === '') { return false; }
        $found = $wpdb->get_col($sql);
        return $wpdb->last_error === '' && is_array($found) && count($found) === count($expected)
            && ! array_diff($expected, $found);
    }
}
