<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\AiDashboardBackupScope as Scope;
use OJAI\Dashboard\Database\Foundation\Schema_Catalog;

// Synthetic SQLite only. Run: php -d extension=sqlite3 tests/Unit/ai-dashboard-backup-scope.php
$platform = dirname(__DIR__, 2);
define('ABSPATH', __DIR__ . '/');
$pluginsRoot = is_file(dirname($platform, 2) . '/oj-ai-dashboard/src/Database/Foundation/Schema_Catalog.php')
    ? dirname($platform, 2) : dirname($platform);
foreach (['Schema_Profile', 'Table_Definition', 'Schema_Catalog'] as $class) {
    require $pluginsRoot . "/oj-ai-dashboard/src/Database/Foundation/$class.php";
}
require "$platform/modules/Migration/Infrastructure/WordPress/AiDashboardBackupScope.php";
if (!class_exists(SQLite3::class)) { throw new RuntimeException('Enable sqlite3 for this isolated fixture.'); }
$db = new SQLite3(':memory:');
$db->enableExceptions(true);
$definitions = [];
foreach ((new Schema_Catalog())->tables() as $definition) {
    $definitions[$definition->name()] = array_keys($definition->columns());
    $columns = array_map(static fn (string $name): string => "`$name` " . ($name === 'id' ? 'INTEGER PRIMARY KEY' : 'TEXT'),
        $definitions[$definition->name()]);
    $db->exec('CREATE TABLE `' . $definition->name() . '` (' . implode(',', $columns) . ')');
}
$count = 0;
$check = static function (bool $ok, string $why) use (&$count): void {
    ++$count;
    if (!$ok) { throw new RuntimeException($why); }
};
$denied = static function (callable $action, string $why) use ($check): void {
    try { $action(); } catch (DomainException) { $check(true, $why); return; }
    $check(false, $why);
};
$insert = static function (string $table, int $id, array $fields = []) use ($db): void {
    $row = ['id' => $id] + $fields;
    $statement = $db->prepare("INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')');
    foreach (array_values($row) as $i => $value) {
        $statement->bindValue($i + 1, $value, $value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT));
    }
    $statement->execute()->finalize();
};
$query = static function (string $sql, array $params) use ($db): array {
    $statement = $db->prepare($sql);
    foreach ($params as $i => $value) {
        $statement->bindValue($i + 1, $value, $value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT));
    }
    $result = $statement->execute();
    $rows = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) { $rows[] = $row; }
    $result->finalize();
    return $rows;
};
$ids = static function (array $plan, string $table) use ($query): array {
    $scope = $plan['tables']['oj_ai_' . $table];
    return array_map('intval', array_column($query('SELECT id FROM `' . $scope['table'] . '` WHERE ' . $scope['where']
        . ' ORDER BY id', $scope['params']), 'id'));
};
$violations = static function (array $plan) use ($query): array {
    $out = [];
    foreach ($plan['guards'] as $guard) {
        if ($query($guard['sql'], $guard['params'])) { $out[] = $guard['reason']; }
    }
    return $out;
};
$hash = hash('sha256', 'frozen evidence');
for ($i = 1; $i <= 5; ++$i) {
    $owner = 10 * $i;
    $insert('oj_ai_worksheets', $i, ['public_id' => "w$i", 'owner_user_id' => $owner,
        'current_revision_public_id' => "wr$i", 'latest_publication_public_id' => "wp$i"]);
    $insert('oj_ai_worksheet_revisions', $i, ['public_id' => "wr$i", 'worksheet_id' => $i, 'content_hash' => $hash, 'document_hash' => $hash,
        'teacher_document_json' => "private teacher $owner draft"]);
    $insert('oj_ai_worksheet_revision_questions', $i, ['public_id' => "q$i", 'worksheet_revision_id' => $i]);
    $insert('oj_ai_worksheet_publications', $i, ['public_id' => "wp$i", 'worksheet_id' => $i, 'worksheet_revision_id' => $i,
        'publication_hash' => $hash]);
    $insert('oj_ai_assessment_projects', $i, ['public_id' => "p$i", 'owner_user_id' => $owner,
        'current_revision_public_id' => "pr$i"]);
    $insert('oj_ai_assessment_project_revisions', $i, ['public_id' => "pr$i", 'project_id' => $i]);
    $insert('oj_ai_assessment_project_worksheets', $i, ['project_id' => $i, 'project_revision_id' => $i, 'worksheet_id' => $i]);
    foreach (['evaluation_policy_revisions' => 'policy', 'rubric_revisions' => 'rubric', 'review_rule_revisions' => 'rule'] as $table => $kind) {
        $insert('oj_ai_' . $table, $i, ['public_id' => "$kind$i", 'content_hash' => $hash]);
    }
}
// A101 reuses actor 10's worksheet in an unrelated class. A102 is co-taught,
// although its author and worksheet owner are actor 20 rather than actor 10.
foreach ([100 => [1, 10, 'class:1'], 101 => [1, 20, 'class:2'], 102 => [2, 20, 'class:3'],
    103 => [3, 30, 'class:4'], 104 => [4, 40, 'class:5']] as $a => [$w, $author, $context]) {
    $insert('oj_ai_assignments', $a, ['public_id' => "a$a", 'created_by_user_id' => $author,
        'context_type' => 'class', 'context_id' => $context, 'context_revision' => 'v1',
        'worksheet_publication_public_id' => "wp$w", 'publication_hash' => $hash]);
    $insert('oj_ai_assignment_targets', $a, ['public_id' => "target$a", 'assignment_id' => $a, 'learner_user_id' => 1000 + $a]);
    $insert('oj_ai_submissions', $a, ['public_id' => "s$a", 'assignment_id' => $a, 'learner_user_id' => 1000 + $a,
        'created_by_user_id' => 1000 + $a, 'current_revision_public_id' => "sr$a", 'official_revision_public_id' => "sr$a",
        'official_review_public_id' => "review$a", 'current_release_public_id' => "release$a"]);
    $insert('oj_ai_submission_revisions', $a, ['public_id' => "sr$a", 'submission_id' => $a,
        'created_by_user_id' => 1000 + $a, 'content_hash' => $hash, 'response_json' => "student $a answer"]);
    $insert('oj_ai_submission_receipts', $a, ['public_id' => "receipt$a", 'submission_id' => $a, 'submission_revision_id' => $a]);
    $insert('oj_ai_submission_evaluations', $a, ['public_id' => "se$a", 'submission_revision_public_id' => "sr$a",
        'submission_revision_hash' => $hash, 'worksheet_publication_public_id' => "wp$w", 'publication_hash' => $hash,
        'policy_revision_public_id' => "policy$w", 'policy_hash' => $hash, 'rubric_revision_public_id' => "rubric$w",
        'rubric_hash' => $hash, 'review_rule_revision_public_id' => "rule$w", 'review_rule_hash' => $hash,
        'state' => 'succeeded', 'authorization_envelope_json' => 'SECRET AUTHORIZATION']);
    $insert('oj_ai_evaluation_runs', $a, ['public_id' => "run$a", 'subject_type' => 'submission_evaluation',
        'evaluation_public_id' => "se$a", 'state' => 'succeeded', 'lease_token' => 'SECRET LEASE']);
    $insert('oj_ai_evaluation_attempts', $a, ['public_id' => "attempt$a", 'evaluation_run_id' => $a]);
    $insert('oj_ai_submission_evaluation_results', $a, ['public_id' => "result$a", 'submission_evaluation_id' => $a,
        'evaluation_run_id' => $a, 'candidate_score' => 27]);
    $insert('oj_ai_submission_evaluation_items', $a, ['submission_evaluation_result_id' => $a, 'candidate_points' => 9]);
    $insert('oj_ai_submission_evaluation_reviews', $a, ['public_id' => "review$a", 'submission_evaluation_id' => $a,
        'submission_evaluation_result_id' => $a, 'official_score' => 28]);
    $insert('oj_ai_submission_feedback_revisions', $a, ['public_id' => "feedback$a", 'submission_evaluation_id' => $a,
        'submission_review_id' => $a, 'feedback_json' => "feedback $a"]);
    $insert('oj_ai_submission_release_revisions', $a, ['public_id' => "release$a", 'submission_evaluation_id' => $a,
        'submission_review_id' => $a, 'feedback_revision_id' => $a]);
    $insert('oj_ai_student_note_revisions', $a, ['public_id' => "note$a", 'submission_evaluation_id' => $a, 'submission_review_id' => $a]);
    $insert('oj_ai_report_snapshots', $a, ['public_id' => "report$a", 'subject_type' => 'assignment',
        'subject_public_id' => "a$a", 'context_type' => 'class', 'context_id' => $context]);
    $insert('oj_ai_export_jobs', $a, ['public_id' => "export$a", 'source_type' => 'submission_revision',
        'source_public_id' => "sr$a", 'source_hash' => $hash, 'context_type' => 'class', 'context_id' => $context, 'state' => 'queued',
        'lease_token' => 'SECRET EXPORT LEASE', 'request_snapshot_json' => 'SECRET REQUEST AUTHORIZATION']);
    $insert('oj_ai_private_files', $a, ['public_id' => "file$a", 'owner_type' => 'submission', 'owner_public_id' => "s$a",
        'purpose' => 'submission_attachment', 'storage_key' => "submissions/$a/source.txt", 'sha256' => $hash,
        'byte_size' => 20, 'state' => 'ready', 'scan_state' => 'clean']);
    $insert('oj_ai_submission_attachments', $a, ['public_id' => "attachment$a", 'submission_id' => $a,
        'submission_revision_id' => $a, 'file_public_id' => "file$a", 'sha256' => $hash, 'byte_size' => 20]);
}
$insert('oj_ai_private_files', 999, ['public_id' => 'orphan', 'owner_type' => 'submission', 'owner_public_id' => 's100',
    'purpose' => 'submission_attachment', 'storage_key' => 'unreferenced/secret.txt', 'sha256' => $hash,
    'byte_size' => 20, 'state' => 'ready', 'scan_state' => 'clean']);
$insert('oj_ai_private_files', 1, ['public_id' => 'asset1', 'owner_type' => 'worksheet', 'owner_public_id' => 'w1',
    'purpose' => 'worksheet_asset', 'storage_key' => 'worksheets/1/image.png', 'sha256' => $hash,
    'byte_size' => 20, 'state' => 'ready', 'scan_state' => 'clean']);
$insert('oj_ai_private_files', 2, ['public_id' => 'asset2', 'owner_type' => 'worksheet', 'owner_public_id' => 'w2',
    'purpose' => 'worksheet_asset', 'storage_key' => 'worksheets/2/private.png', 'sha256' => $hash,
    'byte_size' => 20, 'state' => 'ready', 'scan_state' => 'clean']);
$insert('oj_ai_report_snapshots', 900, ['public_id' => 'context-report-1', 'subject_type' => 'context',
    'context_type' => 'class', 'context_id' => 'class:1']);
$insert('oj_ai_audit_events', 1, ['public_id' => 'seed', 'metadata_json' => 'SECRET AUDIT TOKEN']);
$insert('oj_ai_outbox_events', 1, ['public_id' => 'pending-event', 'lease_token' => 'SECRET OUTBOX', 'payload_json' => 'SECRET PAYLOAD']);
$insert('oj_ai_purge_jobs', 1, ['public_id' => 'purge1', 'state' => 'approved', 'approval_token_hash' => 'SECRET APPROVAL']);
$insert('oj_ai_curriculums', 1, ['public_id' => 'curriculum1', 'source_version' => 'v1']);
$insert('oj_ai_achievement_standards', 1, ['public_id' => 'standard1', 'curriculum_id' => 1]);
$insert('oj_ai_worksheet_achievement_links', 1, ['worksheet_revision_id' => 1, 'standard_public_id' => 'standard1', 'standard_source_version' => 'v1']);
$insert('oj_ai_question_achievement_links', 1, ['question_id' => 1, 'standard_public_id' => 'copied-unregistered-standard',
    'standard_source_version' => 'external-v1', 'standard_label_snapshot' => 'Preserved copied standard']);
$insert('oj_ai_worksheet_evaluations', 1, ['public_id' => 'we1', 'worksheet_revision_public_id' => 'wr1', 'worksheet_revision_hash' => $hash,
    'policy_revision_public_id' => 'policy1', 'policy_hash' => $hash, 'rubric_revision_public_id' => 'rubric1', 'rubric_hash' => $hash,
    'review_rule_revision_public_id' => 'rule1', 'review_rule_hash' => $hash, 'authorization_envelope_json' => 'SECRET WORKSHEET ENVELOPE', 'state' => 'queued']);
$insert('oj_ai_worksheet_evaluation_inputs', 1, ['public_id' => 'wi1', 'worksheet_evaluation_id' => 1]);
$insert('oj_ai_evaluation_runs', 1, ['public_id' => 'we-run1', 'subject_type' => 'worksheet_evaluation', 'evaluation_public_id' => 'we1',
    'state' => 'running', 'lease_token' => 'SECRET ACTIVE LEASE']);
$insert('oj_ai_worksheet_evaluation_results', 1, ['public_id' => 'we-result1', 'worksheet_evaluation_id' => 1, 'evaluation_run_id' => 1]);
$insert('oj_ai_worksheet_evaluation_items', 1, ['worksheet_evaluation_result_id' => 1]);
$insert('oj_ai_worksheet_evaluation_reviews', 1, ['public_id' => 'we-review1', 'worksheet_evaluation_id' => 1, 'worksheet_evaluation_result_id' => 1]);
$insert('oj_ai_private_files', 300, ['public_id' => 'zip-source100', 'owner_type' => 'assignment', 'owner_public_id' => 'a100',
    'purpose' => 'submission_zip_source', 'storage_key' => 'zip/100/source.zip', 'sha256' => $hash, 'byte_size' => 20,
    'state' => 'ready', 'scan_state' => 'clean']);
$insert('oj_ai_zip_uploads', 100, ['public_id' => 'upload100', 'assignment_id' => 100, 'file_public_id' => 'zip-source100']);
$insert('oj_ai_private_files', 400, ['public_id' => 'zip-item100', 'owner_type' => 'submission_zip', 'owner_public_id' => 'upload100',
    'purpose' => 'submission_zip_item', 'storage_key' => 'zip/100/item.txt', 'sha256' => $hash, 'byte_size' => 20,
    'state' => 'ready', 'scan_state' => 'clean']);
$insert('oj_ai_zip_upload_items', 100, ['zip_upload_id' => 100, 'file_public_id' => 'zip-item100', 'result_submission_public_id' => 's100']);
$insert('oj_ai_pdf_artifacts', 100, ['public_id' => 'pdf100', 'export_job_id' => 100, 'file_public_id' => 'pdf-file100',
    'source_type' => 'submission_revision', 'source_public_id' => 'sr100', 'source_hash' => $hash]);
$insert('oj_ai_private_files', 500, ['public_id' => 'pdf-file100', 'owner_type' => 'pdf_artifact', 'owner_public_id' => 'pdf100',
    'purpose' => 'generated_pdf', 'storage_key' => 'exports/100/student.pdf', 'sha256' => $hash, 'byte_size' => 20,
    'state' => 'ready', 'scan_state' => 'clean']);
$db->exec("UPDATE oj_ai_export_jobs SET result_file_public_id='pdf-file100' WHERE id=100");
$insert('oj_ai_import_runs', 1, ['public_id' => 'import1', 'state' => 'approved', 'preview_json' => 'SECRET IMPORT PREVIEW']);
$insert('oj_ai_import_items', 1, ['import_run_id' => 1, 'payload_json' => 'SECRET IMPORT PAYLOAD']);
$insert('oj_ai_schema_migrations', 1, ['migration_id' => 'pending-migration', 'state' => 'running', 'checkpoint_json' => 'SECRET CHECKPOINT']);

$own = Scope::plan(['mode' => 'own', 'ownedProjectIds' => [1], 'ownedWorksheetIds' => [1], 'managedAssignmentIds' => [100, 102]], $definitions);
$school = Scope::plan(['mode' => 'school', 'schoolSharedProjectIds' => [1, 3], 'schoolSharedWorksheetIds' => [1, 3],
    'managedAssignmentIds' => [100, 103]], $definitions);
$global = Scope::plan(['mode' => 'global', 'global' => true], $definitions);
$empty = Scope::plan([], $definitions);
$check(count($own['tables']) === 48 && count($global['tables']) === 48, 'Every physical table has an explicit selection.');
$check($ids($own, 'assignments') === [100, 102], 'Shared worksheet must not grant access to another teacher class; co-teaching is included.');
$check($ids($own, 'worksheets') === [1] && $ids($own, 'worksheet_revisions') === [1], 'Foreign authored drafts are not dependency-expanded.');
$check($ids($own, 'worksheet_publications') === [1, 2], 'Only the assigned frozen publication is a foreign dependency.');
foreach (['submissions', 'submission_revisions', 'submission_receipts', 'submission_attachments', 'submission_evaluations',
    'submission_evaluation_results', 'submission_evaluation_items', 'submission_evaluation_reviews', 'submission_feedback_revisions',
    'submission_release_revisions', 'student_note_revisions', 'evaluation_attempts', 'export_jobs'] as $table) {
    $check($ids($own, $table) === [100, 102], "Own scope includes all authorized student $table and no other students.");
    $check($ids($school, $table) === [100, 103], "School roots isolate $table despite different teacher authors.");
}
$check($ids($own, 'report_snapshots') === [100, 102, 900], 'Assignment and fully authorized context reports are included.');
$check($ids($own, 'private_files') === [1, 100, 102, 300, 400, 500], 'Attachments require selected references; unrelated authored and orphan files are excluded.');
$check($ids($school, 'private_files') === [1, 100, 103, 300, 400, 500], 'School file set does not follow current user home school.');
$check($ids($own, 'evaluation_runs') === [1, 100, 102], 'Runs remain tied to selected worksheet or student evaluations.');
$check($ids($school, 'evaluation_runs') === [1, 100, 103], 'School run selection follows both evaluation kinds.');
foreach (['worksheet_evaluations', 'worksheet_evaluation_inputs', 'worksheet_evaluation_results', 'worksheet_evaluation_items',
    'worksheet_evaluation_reviews', 'curriculums', 'achievement_standards', 'zip_uploads', 'zip_upload_items', 'pdf_artifacts'] as $table) {
    $check($ids($own, $table) === (in_array($table, ['zip_uploads', 'zip_upload_items', 'pdf_artifacts'], true) ? [100] : [1]),
        "Own scope preserves selected $table dependencies.");
}
$check($ids($own, 'rubric_revisions') === [1, 2], 'Only rubrics used by authorized evaluations are dependencies.');
$check($ids($own, 'audit_events') === [], 'Personal backups do not include installation audit logs.');
foreach ($empty['tables'] as $scope) {
    $check($query('SELECT id FROM `' . $scope['table'] . '` WHERE ' . $scope['where'], $scope['params']) === [], 'Empty root sets never imply global data.');
}
foreach ([$own, $school, $global] as $plan) {
    $check($violations($plan) === [], 'Valid selected graph must pass all physical/logical guards.');
    foreach ($plan['anchors'] as $anchor) { $query($anchor['sql'], $anchor['params']); }
    foreach ($plan['tables'] as $scope) {
        $safe = $query('SELECT `' . implode('`,`', $scope['projection']) . '` FROM `' . $scope['table'] . '` WHERE ' . $scope['where'], $scope['params']);
        foreach ($safe as $row) {
            $row = Scope::sanitizeRow($scope, $row);
            $check(!str_contains(json_encode($row, JSON_THROW_ON_ERROR), 'SECRET'), 'Secret bytes are never selected or archived.');
            if ($scope['table'] === 'oj_ai_submission_evaluations') { $check($row['state'] === 'succeeded', 'Completed evaluations remain displayable.'); }
            if ($scope['table'] === 'oj_ai_export_jobs') { $check($row['state'] === 'failed' && $row['lease_token'] === null, 'Restored pending exports cannot auto-resume.'); }
            if ($scope['table'] === 'oj_ai_purge_jobs') { $check($row['state'] === 'failed' && $row['approval_token_hash'] === null, 'Backup cannot restore a destructive approval.'); }
        }
    }
}
$anchorRows = [];
foreach ($own['anchors'] as $anchor) {
    if ($anchor['table'] === 'oj_ai_worksheet_revisions') {
        $anchorRows = array_merge($anchorRows, $query($anchor['sql'], $anchor['params']));
    }
}
$check(in_array(2, array_map('intval', array_column($anchorRows, 'id')), true), 'Foreign publication parent is an identity anchor, not a private draft export.');
$fileScope = $own['files'];
$files = $query('SELECT public_id,storage_key FROM `' . $fileScope['table'] . '` WHERE ' . $fileScope['where'] . ' ORDER BY id', $fileScope['params']);
$check(array_column($files, 'public_id') === ['asset1', 'file100', 'file102', 'zip-source100', 'zip-item100', 'pdf-file100'], 'File manifest IDs and private-relative storage keys are exact.');
$db->exec("UPDATE oj_ai_private_files SET scan_state='rejected' WHERE id=100");
$check(count($query('SELECT public_id FROM oj_ai_private_files WHERE ' . $fileScope['where'], $fileScope['params'])) === 5, 'Rejected content cannot be emitted in the file manifest.');
$db->exec("UPDATE oj_ai_private_files SET scan_state='clean' WHERE id=100");

$db->exec('UPDATE oj_ai_submission_evaluation_reviews SET submission_evaluation_result_id=104 WHERE id=100');
$check(in_array('same_evaluation_review_result_submission', $violations($own), true), 'A score cannot point to a different school result.');
$db->exec('UPDATE oj_ai_submission_evaluation_reviews SET submission_evaluation_result_id=100 WHERE id=100');
$db->exec("UPDATE oj_ai_submission_attachments SET file_public_id='file104' WHERE id=100");
$check(in_array('logical_submission_attachments_file_public_id', $violations($own), true), 'A selected submission cannot steal another student private file.');
$db->exec("UPDATE oj_ai_submission_attachments SET file_public_id='file100' WHERE id=100");
$db->exec('UPDATE oj_ai_assessment_project_worksheets SET worksheet_id=4 WHERE id=1');
$check(in_array('project_worksheet_outside_authorized_roots', $violations($school), true), 'Explicit school roots cannot import a foreign worksheet through a project link.');
$db->exec('UPDATE oj_ai_assessment_project_worksheets SET worksheet_id=1 WHERE id=1');
$db->exec('UPDATE oj_ai_submission_attachments SET submission_revision_id=104 WHERE id=100');
$check(in_array('same_aggregate_submission_attachments', $violations($own), true), 'Two independently valid FKs must still identify the same submission.');
$db->exec('UPDATE oj_ai_submission_attachments SET submission_revision_id=100 WHERE id=100');
$db->exec('UPDATE oj_ai_submission_evaluation_results SET evaluation_run_id=104 WHERE id=100');
$check(in_array('same_evaluation_result_run_submission', $violations($own), true), 'A result run cannot cross evaluations.');
$db->exec('UPDATE oj_ai_submission_evaluation_results SET evaluation_run_id=100 WHERE id=100');
$db->exec("UPDATE oj_ai_submission_evaluations SET submission_revision_hash='changed' WHERE id=100");
$check(in_array('logical_submission_evaluations_submission_revision_public_id', $violations($own), true), 'Frozen logical revision hashes must match.');
$db->exec("UPDATE oj_ai_submission_evaluations SET submission_revision_hash='$hash' WHERE id=100");
$db->exec("INSERT INTO oj_ai_assignments (id,public_id,context_type,context_id,worksheet_publication_public_id,publication_hash) VALUES (105,'a105','class','class:1','wp1','$hash')");
$check(!in_array(900, $ids($own, 'report_snapshots'), true), 'A partial-context subset cannot leak a context-wide report.');
$db->exec('DELETE FROM oj_ai_assignments WHERE id=105');
$check($violations($own) === [], 'Restoring the valid fixture clears all violations.');
$denied(static fn () => Scope::plan(['ownedWorksheetIds' => ['1) OR 1=1 --']]), 'SQL injection is rejected before query construction.');
$denied(static fn () => Scope::plan(['ownedWorksheetIds' => [0]]), 'Zero is not an entity root.');
$denied(static fn () => Scope::plan(['ownedWorksheetIds' => [1.0]]), 'Float IDs cannot lose identity precision.');
$denied(static fn () => Scope::plan(['mode' => 'school', 'ownedWorksheetIds' => [1]]), 'Owner roots cannot masquerade as school-bound roots.');
$denied(static fn () => Scope::plan(['mode' => 'own', 'global' => true]), 'Conflicting scope flags fail closed.');
$denied(static fn () => Scope::plan(['where' => '1=1']), 'No caller-supplied predicate is accepted.');
$badColumns = $definitions;
$badColumns['oj_ai_private_files'][] = 'future_secret_key';
$denied(static fn () => Scope::plan([], $badColumns), 'Schema drift including unreviewed secret columns fails closed.');
$badColumns = $definitions;
$badColumns['oj_ai_submissions'] = array_values(array_diff($badColumns['oj_ai_submissions'], ['assignment_id']));
$denied(static fn () => Scope::plan([], $badColumns), 'Missing ownership relation column fails closed.');
$scope = $own['tables']['oj_ai_submission_evaluations'];
$denied(static fn () => Scope::sanitizeRow($scope, ['authorization_envelope_json' => 'not projected']), 'sanitizeRow rejects SELECT * or unreviewed fields.');
echo "AI backup scope OK: $count assertions; 48-table schema, own/co-teacher/school isolation, logical anchors, secret-free rows and file manifest.\n";
