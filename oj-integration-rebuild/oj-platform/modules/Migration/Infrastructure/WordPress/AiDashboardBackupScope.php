<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use OJAI\Dashboard\Database\Foundation\Schema_Catalog;

/**
 * Pure, parameterized selection of AI-owned data. It grants no access by itself.
 * The caller must authorize every supplied root, verify the installation binding,
 * run every guard (zero rows), and read tables/files/anchors in one snapshot.
 */
final class AiDashboardBackupScope
{
    private const PREFIX = 'oj_ai_';
    private const ROOT_KEYS = ['ownedProjectIds', 'ownedWorksheetIds', 'managedAssignmentIds',
        'schoolSharedProjectIds', 'schoolSharedWorksheetIds'];
    private const SYSTEM = ['installations', 'schema_migrations', 'audit_events', 'outbox_events', 'purge_jobs',
        'import_runs', 'import_items'];
    private const ALL = ['installations', 'schema_migrations', 'audit_events', 'outbox_events', 'purge_jobs',
        'curriculums', 'achievement_standards', 'worksheets', 'worksheet_revisions', 'worksheet_revision_questions',
        'worksheet_achievement_links', 'question_achievement_links', 'worksheet_publications',
        'evaluation_policy_revisions', 'rubric_revisions', 'review_rule_revisions', 'assignments', 'assignment_targets',
        'submissions', 'submission_revisions', 'submission_receipts', 'submission_attachments', 'zip_uploads',
        'zip_upload_items', 'worksheet_evaluations', 'worksheet_evaluation_inputs', 'worksheet_evaluation_results',
        'worksheet_evaluation_items', 'worksheet_evaluation_reviews', 'submission_evaluations',
        'submission_evaluation_inputs', 'submission_evaluation_results', 'submission_evaluation_items',
        'submission_evaluation_reviews', 'submission_feedback_revisions', 'submission_release_revisions',
        'student_note_revisions', 'evaluation_runs', 'evaluation_attempts', 'private_files', 'report_snapshots',
        'export_jobs', 'pdf_artifacts', 'import_runs', 'import_items', 'assessment_projects',
        'assessment_project_revisions', 'assessment_project_worksheets'];

    /**
     * Roots are trusted authorization results, never request parameters.
     * Schema columns may be the live SHOW COLUMNS result, mapped to name lists.
     * projection excludes secrets BEFORE SELECT; sanitizeRow adds safe values.
     * Anchors describe referenced existing parents that are outside this archive.
     *
     * @return array{tables:array,guards:array,anchors:array,files:array,metadata:array}
     */
    public static function plan(array $rootSets, ?array $schemaColumns = null): array
    {
        $roots = self::roots($rootSets);
        if (!class_exists(Schema_Catalog::class)) {
            throw new DomainException('AI 데이터 스키마를 확인할 수 없습니다.');
        }
        $definitions = [];
        foreach ((new Schema_Catalog())->tables() as $definition) {
            $definitions[$definition->name()] = $definition;
        }
        $known = array_map(static fn (string $name): string => self::PREFIX . $name, self::ALL);
        if (array_diff(array_keys($definitions), $known) || array_diff($known, array_keys($definitions))) {
            throw new DomainException('AI 백업 범위와 설치 스키마의 표 목록이 다릅니다.');
        }
        if ($schemaColumns !== null && (array_diff(array_keys($definitions), array_keys($schemaColumns))
            || array_diff(array_keys($schemaColumns), array_keys($definitions)))) {
            throw new DomainException('AI 백업의 실제 표 목록을 확인하세요.');
        }
        foreach ($definitions as $name => $definition) {
            $expected = array_keys($definition->columns());
            if ($schemaColumns !== null && (!is_array($schemaColumns[$name])
                || !array_is_list($schemaColumns[$name]) || array_diff($expected, $schemaColumns[$name])
                || array_diff($schemaColumns[$name], $expected))) {
                throw new DomainException('AI 백업 열과 설치 스키마가 다릅니다: ' . $name);
            }
        }

        $where = self::conditions($roots);
        $tables = [];
        foreach ($definitions as $name => $definition) {
            $replacements = self::replacements($name);
            $columns = array_keys($definition->columns());
            if (array_diff(array_keys($replacements), $columns)) {
                throw new DomainException('AI 백업 비밀값 제거 규칙의 열을 확인하세요: ' . $name);
            }
            $tables[$name] = ['table' => $name, 'where' => $where[$name]['sql'], 'params' => $where[$name]['params'],
                'sanitizer' => 'ai',
                'projection' => array_values(array_diff($columns, array_keys($replacements))),
                'columns' => $columns, 'replacements' => $replacements,
                'suspendStates' => self::suspendStates($name)];
        }
        [$guards, $anchors] = self::relations($definitions, $where);
        $files = $where[self::PREFIX . 'private_files'];
        $files['sql'] = '(' . $files['sql'] . ") AND `oj_ai_private_files`.`state` = 'ready'"
            . " AND `oj_ai_private_files`.`scan_state` = 'clean' AND `oj_ai_private_files`.`purged_at_utc` IS NULL";
        return ['tables' => $tables, 'guards' => $guards, 'anchors' => $anchors,
            'files' => ['table' => 'oj_ai_private_files', 'where' => $files['sql'], 'params' => $files['params'],
                'projection' => ['public_id', 'storage_key', 'sha256', 'byte_size', 'mime_type', 'original_name',
                    'owner_type', 'owner_public_id', 'purpose', 'state', 'scan_state', 'expires_at_utc'],
                'id_column' => 'public_id', 'path_column' => 'storage_key', 'hash_column' => 'sha256',
                'size_column' => 'byte_size', 'path_kind' => 'private-root-relative',
                'schema' => 'oj_platform.ai_backup_files.v1'],
            'metadata' => ['version' => 1, 'mode' => $roots['mode'], 'resume_jobs' => false,
                'external_parents_require_same_installation' => true,
                'achievement_links_preserve_embedded_snapshots' => true,
                'nonReplayTables' => array_map(static fn (string $name): string => self::PREFIX . $name,
                    array_merge(self::SYSTEM, ['evaluation_runs', 'evaluation_attempts', 'export_jobs'])),
                'guards_required' => true, 'file_root_and_hash_validation_required' => true]];
    }

    public static function select(array $rootSets, ?array $schemaColumns = null): array
    {
        return self::plan($rootSets, $schemaColumns)['tables'];
    }

    /** Safe associative SELECT row -> complete, ordered archive row. Never feed SELECT *. */
    public static function sanitizeRow(array $scope, array $row): array
    {
        if (array_diff(array_keys($row), $scope['projection']) || array_diff($scope['projection'], array_keys($row))) {
            throw new DomainException('AI 백업의 안전한 조회 열과 결과가 다릅니다.');
        }
        $row = array_replace($row, $scope['replacements']);
        if (isset($row['state']) && in_array($row['state'], $scope['suspendStates'], true)) {
            $row['state'] = 'failed';
        }
        $ordered = [];
        foreach ($scope['columns'] as $column) {
            $ordered[$column] = $row[$column];
        }
        return $ordered;
    }

    private static function roots(array $input): array
    {
        if (array_diff(array_keys($input), array_merge(self::ROOT_KEYS, ['mode', 'global']))) {
            throw new DomainException('지원하지 않는 AI 백업 범위 입력입니다.');
        }
        $mode = $input['mode'] ?? (($input['global'] ?? false) ? 'global' : 'own');
        if (!in_array($mode, ['own', 'school', 'global'], true)
            || (isset($input['global']) && (!is_bool($input['global']) || $input['global'] !== ($mode === 'global')))) {
            throw new DomainException('AI 백업 범위 종류를 확인하세요.');
        }
        $out = ['mode' => $mode];
        foreach (self::ROOT_KEYS as $key) {
            $ids = $input[$key] ?? [];
            if (!is_array($ids) || !array_is_list($ids) || count($ids) > 10000) {
                throw new DomainException('AI 백업 루트 목록을 확인하세요.');
            }
            $valid = [];
            foreach ($ids as $id) {
                if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,19}$/D', (string) $id)
                    || (strlen((string) $id) === 20 && strcmp((string) $id, '18446744073709551615') > 0)) {
                    throw new DomainException('AI 백업 루트 식별자가 올바르지 않습니다.');
                }
                $valid[(string) $id] = (string) $id;
            }
            $out[$key] = array_values($valid);
        }
        if (($mode === 'school' && ($out['ownedProjectIds'] || $out['ownedWorksheetIds']))
            || ($mode === 'own' && ($out['schoolSharedProjectIds'] || $out['schoolSharedWorksheetIds']))
            || ($mode === 'global' && array_filter(array_intersect_key($out, array_flip(self::ROOT_KEYS))))) {
            throw new DomainException('서로 다른 AI 백업 범위의 소유권 목록을 섞을 수 없습니다.');
        }
        return $out;
    }

    /** Conditions use only physical names from the catalog and bound decimal IDs. */
    private static function conditions(array $roots): array
    {
        $conditions = [];
        foreach (self::ALL as $name) {
            $conditions[self::PREFIX . $name] = self::literal($roots['mode'] === 'global' ? '1=1' : '0=1');
        }
        if ($roots['mode'] === 'global') {
            return $conditions;
        }
        $own = $roots['mode'] === 'own';
        $conditions['oj_ai_assessment_projects'] = self::ids('assessment_projects', 'id',
            $roots[$own ? 'ownedProjectIds' : 'schoolSharedProjectIds']);
        $conditions['oj_ai_worksheets'] = self::ids('worksheets', 'id',
            $roots[$own ? 'ownedWorksheetIds' : 'schoolSharedWorksheetIds']);
        $conditions['oj_ai_assignments'] = self::ids('assignments', 'id', $roots['managedAssignmentIds']);
        foreach ([['assessment_project_revisions', 'project_id', 'assessment_projects'],
            ['assessment_project_worksheets', 'project_id', 'assessment_projects'],
            ['worksheet_revisions', 'worksheet_id', 'worksheets'],
            ['worksheet_revision_questions', 'worksheet_revision_id', 'worksheet_revisions'],
            ['worksheet_achievement_links', 'worksheet_revision_id', 'worksheet_revisions'],
            ['question_achievement_links', 'question_id', 'worksheet_revision_questions'],
            ['assignment_targets', 'assignment_id', 'assignments'], ['submissions', 'assignment_id', 'assignments'],
            ['submission_revisions', 'submission_id', 'submissions'], ['submission_receipts', 'submission_id', 'submissions'],
            ['submission_attachments', 'submission_id', 'submissions'], ['zip_uploads', 'assignment_id', 'assignments'],
            ['zip_upload_items', 'zip_upload_id', 'zip_uploads']] as [$table, $column, $parent]) {
            $conditions[self::PREFIX . $table] = self::inParent($table, $column, $parent, 'id', $conditions);
        }
        $conditions['oj_ai_worksheet_publications'] = self::either(
            self::inParent('worksheet_publications', 'worksheet_id', 'worksheets', 'id', $conditions),
            self::inParent('worksheet_publications', 'public_id', 'assignments', 'worksheet_publication_public_id', $conditions));
        $conditions['oj_ai_worksheet_evaluations'] = self::inParent('worksheet_evaluations',
            'worksheet_revision_public_id', 'worksheet_revisions', 'public_id', $conditions);
        $conditions['oj_ai_submission_evaluations'] = self::inParent('submission_evaluations',
            'submission_revision_public_id', 'submission_revisions', 'public_id', $conditions);
        foreach (['worksheet', 'submission'] as $kind) {
            $evaluation = $kind . '_evaluations';
            $foreign = $kind . '_evaluation_id';
            foreach (['inputs', 'results', 'reviews'] as $child) {
                $table = $kind . '_evaluation_' . $child;
                $conditions[self::PREFIX . $table] = self::inParent($table, $foreign, $evaluation, 'id', $conditions);
            }
            $table = $kind . '_evaluation_items';
            $conditions[self::PREFIX . $table] = self::inParent($table, $kind . '_evaluation_result_id',
                $kind . '_evaluation_results', 'id', $conditions);
        }
        foreach (['submission_feedback_revisions', 'submission_release_revisions', 'student_note_revisions'] as $table) {
            $conditions[self::PREFIX . $table] = self::inParent($table, 'submission_evaluation_id',
                'submission_evaluations', 'id', $conditions);
        }
        $conditions['oj_ai_evaluation_runs'] = self::either(
            self::both(self::literal("`oj_ai_evaluation_runs`.`subject_type` = 'worksheet_evaluation'"),
                self::inParent('evaluation_runs', 'evaluation_public_id', 'worksheet_evaluations', 'public_id', $conditions)),
            self::both(self::literal("`oj_ai_evaluation_runs`.`subject_type` = 'submission_evaluation'"),
                self::inParent('evaluation_runs', 'evaluation_public_id', 'submission_evaluations', 'public_id', $conditions)));
        $conditions['oj_ai_evaluation_attempts'] = self::inParent('evaluation_attempts', 'evaluation_run_id',
            'evaluation_runs', 'id', $conditions);
        foreach (['evaluation_policy_revisions' => 'policy_revision_public_id', 'rubric_revisions' => 'rubric_revision_public_id',
            'review_rule_revisions' => 'review_rule_revision_public_id'] as $table => $column) {
            $conditions[self::PREFIX . $table] = self::either(
                self::inParent($table, 'public_id', 'worksheet_evaluations', $column, $conditions),
                self::inParent($table, 'public_id', 'submission_evaluations', $column, $conditions));
        }
        $standards = [];
        foreach (['worksheet_achievement_links', 'question_achievement_links'] as $links) {
            $selected = self::alias($conditions[self::PREFIX . $links]['sql'], self::PREFIX . $links, 'l');
            $standards[] = ['sql' => 'EXISTS (SELECT 1 FROM `' . self::PREFIX . $links . '` l JOIN `oj_ai_curriculums` x'
                . ' ON x.source_version=l.standard_source_version WHERE l.standard_public_id=`oj_ai_achievement_standards`.`public_id`'
                . ' AND x.id=`oj_ai_achievement_standards`.`curriculum_id` AND (' . $selected . '))',
                'params' => $conditions[self::PREFIX . $links]['params']];
        }
        // Copied packages may intentionally retain only the embedded standard
        // code/label/version snapshot without registering a destination catalog.
        $conditions['oj_ai_achievement_standards'] = self::either(...$standards);
        $conditions['oj_ai_curriculums'] = self::inParent('curriculums', 'id', 'achievement_standards', 'curriculum_id', $conditions);
        $assignmentReport = self::both(self::literal("`oj_ai_report_snapshots`.`subject_type` = 'assignment'"),
            self::inParent('report_snapshots', 'subject_public_id', 'assignments', 'public_id', $conditions));
        $a = $conditions['oj_ai_assignments'];
        $contextMatch = '`oj_ai_assignments`.`context_type` = `oj_ai_report_snapshots`.`context_type`'
            . ' AND `oj_ai_assignments`.`context_id` = `oj_ai_report_snapshots`.`context_id`';
        $contextReport = ['sql' => "`oj_ai_report_snapshots`.`subject_type` = 'context' AND EXISTS (SELECT 1 FROM `oj_ai_assignments` WHERE "
            . $contextMatch . ' AND (' . $a['sql'] . ')) AND NOT EXISTS (SELECT 1 FROM `oj_ai_assignments` WHERE '
            . $contextMatch . ' AND NOT (' . $a['sql'] . '))', 'params' => array_merge($a['params'], $a['params'])];
        $conditions['oj_ai_report_snapshots'] = self::either($assignmentReport, $contextReport);
        $jobs = [];
        foreach (['worksheet_revision' => ['worksheet_revisions', 'public_id'],
            'worksheet_publication' => ['worksheet_publications', 'public_id'], 'assignment' => ['assignments', 'public_id'],
            'submission_revision' => ['submission_revisions', 'public_id'], 'submission_release' => ['submission_release_revisions', 'public_id'],
            'report_snapshot' => ['report_snapshots', 'public_id']] as $type => [$parent, $column]) {
            $jobs[] = self::both(self::literal("`oj_ai_export_jobs`.`source_type` = '$type'"),
                self::inParent('export_jobs', 'source_public_id', $parent, $column, $conditions));
        }
        $conditions['oj_ai_export_jobs'] = self::either(...$jobs);
        $conditions['oj_ai_pdf_artifacts'] = self::inParent('pdf_artifacts', 'export_job_id', 'export_jobs', 'id', $conditions);
        $fileKinds = [];
        foreach (['worksheet' => ['worksheets', 'public_id', 'worksheet_asset'],
            'submission' => ['submissions', 'public_id', 'submission_attachment'],
            'assignment' => ['assignments', 'public_id', 'submission_zip_source'],
            'submission_zip' => ['zip_uploads', 'public_id', 'submission_zip_item'],
            'export_job' => ['export_jobs', 'public_id', null], 'pdf_artifact' => ['pdf_artifacts', 'public_id', 'generated_pdf']]
            as $kind => [$parent, $column, $purpose]) {
            $identity = "`oj_ai_private_files`.`owner_type` = '$kind'";
            if ($purpose !== null) {
                $identity .= " AND `oj_ai_private_files`.`purpose` = '$purpose'";
            }
            $fileKinds[] = self::both(self::literal($identity),
                self::inParent('private_files', 'owner_public_id', $parent, $column, $conditions));
        }
        // A matching owner is insufficient for student/archive/artifact files:
        // also require an explicit selected domain reference to this file ID.
        foreach ([1 => ['submission_attachments', 'file_public_id'], 2 => ['zip_uploads', 'file_public_id'],
            3 => ['zip_upload_items', 'file_public_id'], 4 => ['export_jobs', 'result_file_public_id'],
            5 => ['pdf_artifacts', 'file_public_id']] as $position => [$source, $column]) {
            $fileKinds[$position] = self::both($fileKinds[$position],
                self::inParent('private_files', 'public_id', $source, $column, $conditions));
        }
        $conditions['oj_ai_private_files'] = self::either(...$fileKinds);
        return $conditions;
    }

    private static function relations(array $definitions, array $where): array
    {
        $guards = $anchors = [];
        foreach ($definitions as $table => $definition) {
            foreach ($definition->foreign_keys() as $foreign) {
                self::relation($guards, $anchors, $where, $table, $foreign['column'], $foreign['table'],
                    $foreign['reference'], '', $foreign['name']);
            }
        }
        foreach ([['assessment_project_worksheets', 'worksheet_id', 'worksheets', 'id', ''],
            ['assignments', 'worksheet_publication_public_id', 'worksheet_publications', 'public_id',
                '`p`.`publication_hash` = `c`.`publication_hash`'],
            ['worksheets', 'current_revision_public_id', 'worksheet_revisions', 'public_id', '`p`.`worksheet_id` = `c`.`id`'],
            ['worksheets', 'latest_publication_public_id', 'worksheet_publications', 'public_id', '`p`.`worksheet_id` = `c`.`id`'],
            ['assessment_projects', 'current_revision_public_id', 'assessment_project_revisions', 'public_id', '`p`.`project_id` = `c`.`id`'],
            ['submissions', 'current_revision_public_id', 'submission_revisions', 'public_id', '`p`.`submission_id` = `c`.`id`'],
            ['submissions', 'official_revision_public_id', 'submission_revisions', 'public_id', '`p`.`submission_id` = `c`.`id`'],
            ['submissions', 'official_review_public_id', 'submission_evaluation_reviews', 'public_id',
                'EXISTS (SELECT 1 FROM `oj_ai_submission_evaluations` e JOIN `oj_ai_submission_revisions` r ON r.public_id=e.submission_revision_public_id WHERE e.id=`p`.`submission_evaluation_id` AND r.submission_id=`c`.`id`)'],
            ['submissions', 'current_release_public_id', 'submission_release_revisions', 'public_id',
                'EXISTS (SELECT 1 FROM `oj_ai_submission_evaluations` e JOIN `oj_ai_submission_revisions` r ON r.public_id=e.submission_revision_public_id WHERE e.id=`p`.`submission_evaluation_id` AND r.submission_id=`c`.`id`)'],
            ['worksheet_evaluations', 'worksheet_revision_public_id', 'worksheet_revisions', 'public_id',
                '`p`.`document_hash` = `c`.`worksheet_revision_hash`'],
            ['submission_evaluations', 'submission_revision_public_id', 'submission_revisions', 'public_id',
                '`p`.`content_hash` = `c`.`submission_revision_hash`'],
            ['submission_evaluations', 'worksheet_publication_public_id', 'worksheet_publications', 'public_id',
                '`p`.`publication_hash` = `c`.`publication_hash` AND EXISTS (SELECT 1 FROM `oj_ai_submission_revisions` r JOIN `oj_ai_submissions` s ON s.id=r.submission_id JOIN `oj_ai_assignments` a ON a.id=s.assignment_id WHERE r.public_id=`c`.`submission_revision_public_id` AND a.worksheet_publication_public_id=`p`.`public_id`)'],
            ['submission_attachments', 'file_public_id', 'private_files', 'public_id',
                "`p`.`owner_type`='submission' AND `p`.`purpose`='submission_attachment' AND `p`.`sha256`=`c`.`sha256` AND `p`.`byte_size`=`c`.`byte_size` AND EXISTS (SELECT 1 FROM `oj_ai_submissions` s WHERE s.id=`c`.`submission_id` AND s.public_id=`p`.`owner_public_id`)"],
            ['zip_uploads', 'file_public_id', 'private_files', 'public_id',
                "`p`.`owner_type`='assignment' AND `p`.`purpose`='submission_zip_source' AND EXISTS (SELECT 1 FROM `oj_ai_assignments` a WHERE a.id=`c`.`assignment_id` AND a.public_id=`p`.`owner_public_id`)"],
            ['zip_upload_items', 'file_public_id', 'private_files', 'public_id',
                "`p`.`owner_type`='submission_zip' AND `p`.`purpose`='submission_zip_item' AND EXISTS (SELECT 1 FROM `oj_ai_zip_uploads` u WHERE u.id=`c`.`zip_upload_id` AND u.public_id=`p`.`owner_public_id`)"],
            ['zip_upload_items', 'result_submission_public_id', 'submissions', 'public_id',
                'EXISTS (SELECT 1 FROM `oj_ai_zip_uploads` u WHERE u.id=`c`.`zip_upload_id` AND u.assignment_id=`p`.`assignment_id`)'],
            ['pdf_artifacts', 'file_public_id', 'private_files', 'public_id',
                "`p`.`owner_type`='pdf_artifact' AND `p`.`owner_public_id`=`c`.`public_id`"],
            ['export_jobs', 'result_file_public_id', 'private_files', 'public_id',
                "(`p`.`owner_type`='export_job' AND `p`.`owner_public_id`=`c`.`public_id`) OR (`p`.`owner_type`='pdf_artifact' AND EXISTS (SELECT 1 FROM `oj_ai_pdf_artifacts` x WHERE x.export_job_id=`c`.`id` AND x.public_id=`p`.`owner_public_id` AND x.file_public_id=`p`.`public_id`))"]]
            as [$child, $column, $parent, $key, $extra]) {
            self::relation($guards, $anchors, $where, self::PREFIX . $child, $column, self::PREFIX . $parent, $key, $extra,
                'logical_' . $child . '_' . $column);
        }
        foreach (['worksheet', 'submission'] as $kind) {
            foreach (['evaluation_policy_revisions' => ['policy_revision_public_id', 'policy_hash'],
                'rubric_revisions' => ['rubric_revision_public_id', 'rubric_hash'],
                'review_rule_revisions' => ['review_rule_revision_public_id', 'review_rule_hash']] as $parent => [$column, $hash]) {
                self::relation($guards, $anchors, $where, self::PREFIX . $kind . '_evaluations', $column,
                    self::PREFIX . $parent, 'public_id', '`p`.`content_hash` = `c`.`' . $hash . '`', 'logical_' . $kind . '_' . $column);
            }
            $evaluations = self::PREFIX . $kind . '_evaluations';
            $results = self::PREFIX . $kind . '_evaluation_results';
            self::relation($guards, $anchors, $where, $results, 'evaluation_run_id', 'oj_ai_evaluation_runs', 'id',
                "`p`.`subject_type`='$kind" . "_evaluation' AND EXISTS (SELECT 1 FROM `$evaluations` e WHERE e.id=`c`.`$kind"
                    . '_evaluation_id` AND e.public_id=`p`.`evaluation_public_id`)', 'same_evaluation_result_run_' . $kind);
            $selectedRuns = self::alias($where['oj_ai_evaluation_runs']['sql'], 'oj_ai_evaluation_runs', 'c');
            $guards[] = ['sql' => 'SELECT 1 FROM `oj_ai_evaluation_runs` c WHERE (' . $selectedRuns
                . ") AND c.subject_type='$kind" . "_evaluation' AND NOT EXISTS (SELECT 1 FROM `$evaluations` p WHERE p.public_id=c.evaluation_public_id) LIMIT 1",
                'params' => $where['oj_ai_evaluation_runs']['params'], 'reason' => 'logical_evaluation_run_' . $kind];
        }
        $selectedRuns = self::alias($where['oj_ai_evaluation_runs']['sql'], 'oj_ai_evaluation_runs', 'c');
        $guards[] = ['sql' => 'SELECT 1 FROM `oj_ai_evaluation_runs` c WHERE (' . $selectedRuns
            . ") AND (c.subject_type IS NULL OR c.subject_type NOT IN ('worksheet_evaluation','submission_evaluation')) LIMIT 1",
            'params' => $where['oj_ai_evaluation_runs']['params'], 'reason' => 'unknown_evaluation_run_subject'];
        foreach ([['worksheet_publications', 'worksheet_revision_id', 'worksheet_revisions', 'worksheet_id'],
            ['submission_receipts', 'submission_revision_id', 'submission_revisions', 'submission_id'],
            ['submission_attachments', 'submission_revision_id', 'submission_revisions', 'submission_id'],
            ['assessment_project_worksheets', 'project_revision_id', 'assessment_project_revisions', 'project_id']]
            as [$child, $column, $parent, $aggregate]) {
            self::relation($guards, $anchors, $where, self::PREFIX . $child, $column, self::PREFIX . $parent, 'id',
                '`p`.`' . $aggregate . '` = `c`.`' . $aggregate . '`', 'same_aggregate_' . $child);
        }
        foreach (['worksheet', 'submission'] as $kind) {
            $evaluation = $kind . '_evaluation_id';
            self::relation($guards, $anchors, $where, self::PREFIX . $kind . '_evaluation_reviews',
                $kind . '_evaluation_result_id', self::PREFIX . $kind . '_evaluation_results', 'id',
                '`p`.`' . $evaluation . '` = `c`.`' . $evaluation . '`', 'same_evaluation_review_result_' . $kind);
            self::relation($guards, $anchors, $where, self::PREFIX . $kind . '_evaluation_reviews',
                'previous_review_id', self::PREFIX . $kind . '_evaluation_reviews', 'id',
                '`p`.`' . $evaluation . '` = `c`.`' . $evaluation . '`', 'same_evaluation_previous_review_' . $kind);
        }
        foreach (['submission_feedback_revisions' => 'previous_revision_id', 'submission_release_revisions' => 'previous_release_id',
            'student_note_revisions' => 'previous_revision_id'] as $table => $previous) {
            foreach (['submission_review_id' => 'submission_evaluation_reviews', $previous => $table] as $column => $parent) {
                self::relation($guards, $anchors, $where, self::PREFIX . $table, $column, self::PREFIX . $parent, 'id',
                    '`p`.`submission_evaluation_id` = `c`.`submission_evaluation_id`', 'same_evaluation_' . $table . '_' . $column);
            }
        }
        self::relation($guards, $anchors, $where, 'oj_ai_submission_release_revisions', 'feedback_revision_id',
            'oj_ai_submission_feedback_revisions', 'id', '`p`.`submission_evaluation_id` = `c`.`submission_evaluation_id`',
            'same_evaluation_release_feedback');
        foreach (['submission_feedback_revisions', 'student_note_revisions'] as $table) {
            self::relation($guards, $anchors, $where, self::PREFIX . $table, 'source_evaluation_run_public_id',
                'oj_ai_evaluation_runs', 'public_id', "`p`.`subject_type`='submission_evaluation' AND EXISTS (SELECT 1 FROM `oj_ai_submission_evaluations` e WHERE e.id=`c`.`submission_evaluation_id` AND e.public_id=`p`.`evaluation_public_id`)",
                'same_evaluation_' . $table . '_source_run');
        }
        foreach (['worksheet_revision' => 'worksheet_revisions', 'worksheet_publication' => 'worksheet_publications',
            'assignment' => 'assignments', 'submission_revision' => 'submission_revisions',
            'submission_release' => 'submission_release_revisions', 'report_snapshot' => 'report_snapshots'] as $type => $parent) {
            $selected = self::alias($where['oj_ai_export_jobs']['sql'], 'oj_ai_export_jobs', 'c');
            $guards[] = ['sql' => "SELECT 1 FROM `oj_ai_export_jobs` c WHERE ($selected) AND c.source_type='$type'"
                . ' AND NOT EXISTS (SELECT 1 FROM `' . self::PREFIX . $parent . '` p WHERE p.public_id=c.source_public_id) LIMIT 1',
                'params' => $where['oj_ai_export_jobs']['params'], 'reason' => 'logical_export_source_' . $type];
        }
        self::relation($guards, $anchors, $where, 'oj_ai_export_jobs', 'report_snapshot_id', 'oj_ai_report_snapshots', 'id',
            "`c`.`source_type`='report_snapshot' AND `c`.`source_public_id`=`p`.`public_id` AND `c`.`context_type`=`p`.`context_type` AND `c`.`context_id`=`p`.`context_id`",
            'same_report_export_job');
        self::relation($guards, $anchors, $where, 'oj_ai_pdf_artifacts', 'export_job_id', 'oj_ai_export_jobs', 'id',
            '`p`.`source_type`=`c`.`source_type` AND `p`.`source_public_id`=`c`.`source_public_id` AND `p`.`source_hash`=`c`.`source_hash`',
            'same_source_pdf_export_job');
        $projects = self::alias($where['oj_ai_assessment_project_worksheets']['sql'], 'oj_ai_assessment_project_worksheets', 'c');
        $worksheets = self::alias($where['oj_ai_worksheets']['sql'], 'oj_ai_worksheets', 'p');
        $guards[] = ['sql' => 'SELECT 1 FROM `oj_ai_assessment_project_worksheets` c WHERE (' . $projects
            . ') AND NOT EXISTS (SELECT 1 FROM `oj_ai_worksheets` p WHERE p.id=c.worksheet_id AND (' . $worksheets . ')) LIMIT 1',
            'params' => array_merge($where['oj_ai_assessment_project_worksheets']['params'], $where['oj_ai_worksheets']['params']),
            'reason' => 'project_worksheet_outside_authorized_roots'];
        return [$guards, $anchors];
    }

    /** Guard missing/cross-aggregate parents; archive only identity anchors for external parents. */
    private static function relation(array &$guards, array &$anchors, array $where, string $child, string $column,
        string $parent, string $key, string $extra, string $reason): void
    {
        $selected = self::alias($where[$child]['sql'], $child, 'c');
        $present = '`c`.`' . $column . '` IS NOT NULL';
        // Numeric zero must be tested, not compared to '' (MySQL coerces '' to 0).
        if ($key !== 'id' && in_array($column, ['latest_publication_public_id', 'official_revision_public_id',
            'official_review_public_id', 'current_release_public_id', 'result_submission_public_id',
            'result_file_public_id', 'source_evaluation_run_public_id'], true)) {
            $present .= ' AND `c`.`' . $column . "` <> ''";
        }
        $join = '`p`.`' . $key . '` = `c`.`' . $column . '`';
        $match = $join . ($extra !== '' ? ' AND (' . $extra . ')' : '');
        $guards[] = ['sql' => "SELECT 1 FROM `$child` c WHERE ($selected) AND $present AND NOT EXISTS (SELECT 1 FROM `$parent` p WHERE $match) LIMIT 1",
            'params' => $where[$child]['params'], 'reason' => $reason];
        $parentSelected = self::alias($where[$parent]['sql'], $parent, 'p');
        $anchors[] = ['sql' => "SELECT DISTINCT `p`.`id`, `p`.`public_id` FROM `$child` c JOIN `$parent` p ON $join WHERE ($selected) AND $present AND NOT ($parentSelected)",
            'params' => array_merge($where[$child]['params'], $where[$parent]['params']),
            'table' => $parent, 'reason' => $reason, 'identity_columns' => ['id', 'public_id']];
    }

    private static function replacements(string $table): array
    {
        $empty = hash('sha256', '{}');
        return match ($table) {
            'oj_ai_worksheet_evaluations', 'oj_ai_submission_evaluations' => [
                'authorization_envelope_version' => 'backup-redacted', 'authorization_envelope_json' => '{}',
                'authorization_envelope_hash' => $empty],
            'oj_ai_evaluation_runs' => ['lease_token' => null, 'lease_expires_at_utc' => null],
            'oj_ai_export_jobs' => ['lease_token' => null, 'lease_expires_at_utc' => null,
                'request_snapshot_json' => '{}', 'request_snapshot_hash' => $empty],
            'oj_ai_outbox_events' => ['lease_token' => null, 'lease_expires_at_utc' => null,
                'payload_json' => '{}', 'payload_hash' => $empty, 'published_at_utc' => '1970-01-01 00:00:00'],
            'oj_ai_audit_events' => ['metadata_json' => '{}', 'metadata_hash' => $empty],
            'oj_ai_purge_jobs' => ['approval_token_hash' => null, 'approved_by_user_id' => null, 'approved_at_utc' => null,
                'preview_json' => '{}', 'preview_hash' => $empty, 'checkpoint_json' => '{}', 'checkpoint_hash' => $empty],
            'oj_ai_import_runs' => ['approved_by_user_id' => null, 'approved_at_utc' => null,
                'preview_json' => '{}', 'preview_hash' => $empty, 'checkpoint_json' => '{}', 'checkpoint_hash' => $empty],
            'oj_ai_import_items' => ['payload_json' => '{}', 'payload_hash' => $empty],
            'oj_ai_schema_migrations' => ['checkpoint_json' => '{}', 'checkpoint_hash' => $empty],
            default => [],
        };
    }

    private static function suspendStates(string $table): array
    {
        return in_array($table, ['oj_ai_worksheet_evaluations', 'oj_ai_submission_evaluations', 'oj_ai_evaluation_runs',
            'oj_ai_export_jobs', 'oj_ai_purge_jobs', 'oj_ai_import_runs', 'oj_ai_import_items', 'oj_ai_schema_migrations'], true)
            ? ['queued', 'running', 'leased', 'pending', 'requested', 'approved', 'previewed', 'applying', 'processing', 'retry_wait'] : [];
    }

    private static function ids(string $table, string $column, array $ids): array
    {
        return $ids ? ['sql' => self::column($table, $column) . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            'params' => $ids] : self::literal('0=1');
    }

    private static function inParent(string $table, string $column, string $parent, string $parentColumn, array $where): array
    {
        $condition = $where[self::PREFIX . $parent];
        return ['sql' => self::column($table, $column) . ' IN (SELECT ' . self::column($parent, $parentColumn)
            . ' FROM `' . self::PREFIX . $parent . '` WHERE ' . $condition['sql'] . ')', 'params' => $condition['params']];
    }

    private static function literal(string $sql): array { return ['sql' => $sql, 'params' => []]; }
    private static function both(array ...$conditions): array { return self::combine(' AND ', $conditions); }
    private static function either(array ...$conditions): array { return self::combine(' OR ', $conditions); }
    private static function combine(string $operator, array $conditions): array
    {
        return ['sql' => '(' . implode($operator, array_map(static fn (array $c): string => '(' . $c['sql'] . ')', $conditions)) . ')',
            'params' => array_merge(...array_column($conditions, 'params'))];
    }
    private static function column(string $table, string $column): string { return '`' . self::PREFIX . $table . '`.`' . $column . '`'; }
    private static function alias(string $sql, string $table, string $alias): string { return str_replace('`' . $table . '`.', '`' . $alias . '`.', $sql); }
}
