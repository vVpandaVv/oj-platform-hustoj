<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ScopedCoreBackupCatalog as Catalog;

// No WordPress or live database: real declared columns, synthetic SQLite rows.
$platform = dirname(__DIR__, 2);
require "$platform/modules/Migration/Infrastructure/WordPress/ScopedCoreBackupCatalog.php";
if (!class_exists(SQLite3::class)) { throw new RuntimeException('Enable sqlite3 for this isolated fixture.'); }
$db = new SQLite3(':memory:'); $db->enableExceptions(true);
$columns = [];
foreach (glob($platform . '/config/*-schema.php') as $file) {
    foreach (require $file as $definition) {
        $name = $definition['name'];
        $columns[$name] = array_column($definition['columns'], 'name');
        $fields = [];
        foreach ($columns[$name] as $column) { $fields[] = "`$column` " . ($column === 'id' ? 'INTEGER' : 'TEXT'); }
        foreach ($definition['indexes'] as $index) {
            if (!empty($index['primary'])) { $fields[] = 'PRIMARY KEY (`' . implode('`,`', $index['columns']) . '`)'; }
        }
        $db->exec("CREATE TABLE `$name` (" . implode(',', $fields) . ')');
    }
}
$count = 0;
$check = static function (bool $ok, string $why) use (&$count): void {
    ++$count; if (!$ok) { throw new RuntimeException($why); }
};
$denied = static function (callable $operation, string $why) use ($check): void {
    try { $operation(); } catch (DomainException) { $check(true, $why); return; }
    $check(false, $why);
};
$query = static function (string $sql, array $params = []) use ($db): array {
    $statement = $db->prepare($sql);
    foreach ($params as $i => $value) { $statement->bindValue($i + 1, $value, $value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT)); }
    $result = $statement->execute(); $out = [];
    if (!$statement->readOnly()) { $result->finalize(); return []; }
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) { $out[] = $row; }
    $result->finalize(); return $out;
};
$insert = static function (string $table, array $row) use ($query): void {
    $query("INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
};
$selected = static function (array $plan, string $table, string $column = 'id') use ($query): array {
    $scope = $plan['tables'][$table];
    return array_column($query("SELECT `$column` FROM `$table` WHERE " . $scope['where'] . " ORDER BY `$column`", $scope['params']), $column);
};
$ints = static fn (array $plan, string $table, string $column = 'id'): array => array_map('intval', $selected($plan, $table, $column));
$violations = static function (array $plan) use ($query): array {
    $out = [];
    foreach ($plan['guards'] as $guard) { if ($query($guard['sql'], $guard['params'])) { $out[] = $guard['reason']; } }
    return $out;
};
foreach ([1 => 'School A', 2 => 'School B', 99 => 'Default'] as $id => $name) {
    $insert('schools', ['id' => $id, 'name' => $name, 'is_default' => $id === 99 ? 1 : 0]);
}
foreach ([1 => [10, 1, null, 1], 2 => [20, 1, null, 1], 3 => [30, 2, null, 1], 4 => [10, 1, null, 0],
    5 => [10, 1, '2026-01-01', 0], 6 => [60, null, null, 1], 7 => [70, 99, null, 1]] as $id => [$owner, $school, $deleted, $enabled]) {
    $insert('classes', ['id' => $id, 'owner_user_id' => $owner, 'school_id' => $school, 'deleted_at' => $deleted,
        'enabled' => $enabled, 'password_hash' => 'SECRET CLASS PASSWORD']);
    $insert('class_enrollments', ['id' => $id, 'class_id' => $id, 'user_id' => 100 + $id, 'status' => 'active']);
    $insert('class_assessment_results', ['id' => $id, 'class_id' => $id, 'user_id' => 100 + $id,
        'teacher_grade' => '{"score":20}', 'feedback' => '{"approved":"Kept teacher feedback"}']);
    $insert('class_assessment_history', ['id' => $id, 'class_id' => $id, 'user_id' => 100 + $id, 'payload' => '{"report":"Preserved"}']);
}
foreach ([1 => [10, 1], 2 => [20, 1], 3 => [30, 2], 4 => [40, 0]] as $id => [$owner, $school]) {
    $insert('learning_groups', ['id' => $id, 'owner_user_id' => $owner, 'school_id' => $school, 'join_code_hash' => 'SECRET GROUP CODE']);
    $insert('group_memberships', ['id' => $id, 'group_id' => $id, 'user_id' => 100 + $id]);
    $insert('group_assessment_manual', ['id' => $id, 'group_id' => $id, 'created_by' => $owner, 'definition' => '{"rubric":[10,5,0]}']);
    $insert('group_assessment_marks', ['id' => $id, 'group_id' => $id, 'assessment_id' => $id, 'user_id' => 100 + $id, 'payload' => '{"officialScore":10}']);
    $insert('group_assessment_reports', ['id' => $id, 'group_id' => $id, 'user_id' => 100 + $id, 'payload' => '{"body":"School report"}']);
}
foreach ([1 => [1, 1], 2 => [2, 2], 3 => [3, 3], 4 => [6, 4], 5 => [7, 4]] as $id => [$class, $group]) {
    $insert('class_group_links', ['id' => $id, 'class_id' => $class, 'group_id' => $group]);
}
$insert('class_instructors', ['id' => 2, 'class_id' => 2, 'user_id' => 10, 'status' => 'active']);
$insert('group_managers', ['id' => 2, 'group_id' => 2, 'user_id' => 10]);
foreach ([100 => [10, 1], 200 => [20, 1], 300 => [30, 2], 400 => [10, 2]] as $id => [$owner, $school]) {
    $insert('problem_ownerships', ['problem_id' => $id, 'owner_user_id' => $owner, 'school_id' => $school]);
    $insert('problem_metadata', ['problem_id' => $id, 'admin_notes' => "Teacher $owner private notes"]);
    $insert('quiz_revisions', ['id' => $id, 'problem_id' => $id, 'config' => '{"duration":40}', 'created_by_user_id' => $owner]);
    $insert('quiz_questions', ['id' => $id, 'revision_id' => $id, 'body' => "Frozen question $id"]);
    $insert('quiz_choices', ['id' => $id, 'question_id' => $id, 'body' => "Choice $id"]);
}
foreach ([100 => [100, 101], 101 => [100, 103], 200 => [200, 102], 300 => [300, 103]] as $id => [$problem, $user]) {
    $insert('quiz_attempt_summaries', ['id' => $id, 'problem_id' => $problem, 'quiz_revision_id' => $problem,
        'user_id' => $user, 'score' => 8]);
    $insert('quiz_attempt_items', ['id' => $id, 'attempt_id' => $id, 'question_id' => $problem, 'choice_id' => $problem,
        'answer_text' => "Student $user answer"]);
    $insert('quiz_attempt_item_choices', ['id' => $id, 'attempt_item_id' => $id, 'choice_id' => $problem]);
}
foreach ([1 => [10, 1], 2 => [20, 1], 3 => [30, 2]] as $id => [$owner, $school]) {
    $insert('contest_settings', ['contest_id' => $id, 'owner_user_id' => $owner, 'school_id' => $school, 'group_id' => $id]);
    $insert('contest_participants', ['id' => $id, 'contest_id' => $id, 'user_id' => 100 + $id]);
    $insert('contest_problem_settings', ['contest_id' => $id, 'problem_id' => $id * 100]);
}
foreach ([10, 101, 102, 103, 104, 106, 107] as $id) {
    $insert('user_profiles', ['user_id' => $id, 'affiliation' => "Class user $id", 'birth_date' => 'SECRET BIRTHDATE',
        'registration_requirements' => '{"secret":"SECRET PROFILE"}']);
    $insert('learner_level_profiles', ['user_id' => $id, 'level' => 3]);
}
foreach ([1 => [1, 101], 2 => [1, 102], 3 => [2, 103]] as $id => [$school, $user]) {
    $insert('school_members', ['id' => $id, 'school_id' => $school, 'user_id' => $user, 'school_role' => 'student']);
}
foreach ([1000 => [1, 1], 2000 => [2, 2], 3000 => [3, 3]] as $id => [$class, $group]) {
    $insert('submission_contexts', ['submission_id' => $id, 'class_id' => $class, 'group_id' => $group]);
    $insert('submission_events', ['id' => $id, 'submission_id' => $id, 'metadata' => '{"attempt":1}']);
    $insert('submission_ai_feedback', ['submission_id' => $id, 'content' => "Feedback $id", 'metadata' => '{"score":9}']);
}
foreach ([1, 2, 3] as $id) {
    $insert('assessment_workflow_records', ['id' => $id, 'context_key' => str_repeat((string) $id, 64),
        'source_id' => 'core-classes', 'evaluation_id' => (string) $id, 'assignment_id' => 'v1', 'student_id' => 100 + $id,
        'state_json' => '{"outputs":{"feedback":{"approved":"Preserved"}}}']);
    $insert('assessment_workflow_history', ['id' => $id, 'context_key' => str_repeat((string) $id, 64), 'state_json' => '{"revision":1}', 'event_json' => '{"action":"approve"}']);
    $insert('assessment_workflow_commands', ['id' => $id, 'context_key' => str_repeat((string) $id, 64), 'status' => 'reserved',
        'lease_until' => '2099-01-01', 'result_json' => '{"token":"SECRET COMMAND"}']);
}
$insert('assessment_workflow_records', ['id' => 4, 'context_key' => str_repeat('a', 64), 'source_id' => 'oj-code-lab',
    'evaluation_id' => 'project7', 'assignment_id' => 'deployment4', 'student_id' => 101, 'state_json' => '{"report":"Assigned project report"}']);
$insert('assessment_workflow_records', ['id' => 5, 'context_key' => str_repeat('b', 64), 'source_id' => 'oj-code-lab',
    'evaluation_id' => 'other-project', 'assignment_id' => 'deployment4', 'student_id' => 101, 'state_json' => '{"report":"Another class report"}']);
foreach (['a' => 101, 'b' => 102, 'c' => 103] as $key => $student) {
    $insert('assessment_participation_policies', ['record_key' => str_repeat($key, 64), 'scope_key' => str_repeat($key, 64),
        'state_json' => '{"monitoring":true}']);
    $insert('assessment_participation_leases', ['participation_id' => "lease-$key", 'actor_id' => $student,
        'scope_key' => str_repeat($key, 64), 'context_key' => str_repeat($key, 64), 'status' => 'active', 'expires_epoch' => 9999999999,
        'state_json' => '{"status":"active","handoffs":["SECRET HANDOFF"],"token":"SECRET PARTICIPATION"}']);
    $insert('assessment_participation_events', ['id' => $student, 'participation_id' => "lease-$key", 'state_json' => '{"type":"blur","duration":15}']);
    $insert('assessment_participation_native_runs', ['id' => $student, 'scope_key' => str_repeat($key, 64), 'actor_id' => $student,
        'status' => 'active', 'state_json' => '{"status":"active","reservationId":"frozen-reference"}']);
}
$insert('assessment_participation_handoffs', ['token_hash' => 'SECRET HANDOFF PRIMARY', 'participation_id' => 'lease-a', 'state_json' => '{"token":"SECRET"}']);
$insert('assessment_participation_locks', ['actor_id' => 101, 'participation_id' => 'lease-a']);
$insert('assessment_participation_quiz_access_grants', ['scope_key' => str_repeat('a', 64), 'actor_id' => 101, 'state_json' => '{"token":"SECRET"}']);
foreach ([1 => 10, 2 => 20] as $id => $owner) {
    $insert('quiz_question_bank', ['id' => $id, 'created_by_user_id' => $owner, 'body' => "Question bank $owner"]);
    $insert('quiz_question_bank_choices', ['id' => $id, 'bank_question_id' => $id]);
    $insert('background_jobs', ['id' => $id, 'created_by_user_id' => $owner, 'status' => 'queued',
        'coordinator_lease_token' => 'SECRET COORDINATOR', 'input_contract_summary' => '{"apiKey":"SECRET"}',
        'ai_contract_summary' => '{"password":"SECRET"}']);
    $insert('background_job_items', ['id' => $id, 'job_id' => $id, 'status' => 'running', 'lease_token' => 'SECRET LEASE',
        'claimed_by' => 'SECRET CLAIM', 'payload_ref' => 'SECRET PAYLOAD REFERENCE', 'safe_result' => '{"score":10}']);
    $insert('background_job_events', ['id' => $id, 'job_id' => $id, 'item_id' => $id, 'safe_metadata' => '{"retry":1}']);
    $insert('background_job_steps', ['id' => $id, 'job_id' => $id, 'item_id' => $id, 'status' => 'running',
        'checkpoint' => '{"access_token":"SECRET CHECKPOINT","answer":"Preserved","emptyObject":{}}']);
}
$insert('guardian_verifications', ['id' => 1, 'user_id' => 101, 'token_hash' => 'SECRET GUARDIAN TOKEN', 'code_hash' => 'SECRET CODE']);
$insert('deleted_users', ['id' => 1, 'user_id' => 999, 'snapshot' => '{"user_pass":"SECRET HASH","capabilities":"SECRET CAPS"}']);
$insert('change_log', ['id' => 1, 'school_id' => 1, 'actor_user_id' => 10, 'is_sensitive' => 1,
    'before_value' => '{"apiKey":"SECRET OLD"}', 'after_value' => '{"apiKey":"SECRET NEW"}']);
$insert('teacher_variants', ['id' => 1, 'user_id' => 10, 'school_key' => 1, 'value' => '{"apiKey":"SECRET VARIANT"}']);
$insert('school_defaults', ['id' => 1, 'school_key' => 1, 'value' => '{"credential":"SECRET SCHOOL"}']);
$insert('messages', ['id' => 1, 'sender_user_id' => 10, 'recipient_user_id' => 101, 'body' => 'My message']);
$insert('messages', ['id' => 2, 'sender_user_id' => 20, 'recipient_user_id' => 102, 'body' => 'Another teacher message']);
// Public submissions may legitimately have no class/group context. Their
// source existence is checked by the separate Judge adapter, not invented here.
$insert('submission_ai_feedback', ['submission_id' => 9000, 'content' => 'Public problem feedback']);

$own = Catalog::plan(['mode' => 'own', 'actorId' => 10, 'classIds' => [2], 'groupIds' => [2], 'contestIds' => [2],
    'quizAttemptIds' => [100, 200], 'mediaIds' => [7, 8], 'defaultSchoolId' => 99,
    'workflowScopes' => [['source' => 'oj-code-lab', 'evaluation' => 'project7', 'assignment' => 'deployment4']],
    'participationScopeKeys' => [str_repeat('a', 64), str_repeat('b', 64)]], $columns);
$school = Catalog::plan(['mode' => 'school', 'actorId' => 10, 'schoolKeys' => [1], 'defaultSchoolId' => 99,
    'quizAttemptIds' => [100, 200], 'sharedItems' => ['quiz_question_bank' => [2]],
    'participationScopeKeys' => [str_repeat('a', 64), str_repeat('b', 64)]], $columns);
$global = Catalog::plan(['mode' => 'global', 'global' => true, 'actorId' => 10, 'defaultSchoolId' => 99], $columns);
$default = Catalog::plan(['mode' => 'school', 'actorId' => 10, 'schoolKeys' => [0], 'defaultSchoolId' => 99], $columns);
$check(count($own['tables']) === 78, 'Every declared native table has an explicit scope.');
$check($ints($own, 'classes') === [1, 2, 4], 'Owned and co-taught classes include archived, exclude soft-deleted and other schools.');
$check($ints($school, 'classes') === [1, 2, 4], 'School uses stored school_id, including other teachers.');
$check($ints($global, 'classes') === [1, 2, 3, 4, 5, 6, 7], 'Global includes retained deleted source data.');
$check($ints($default, 'classes') === [6, 7], 'NULL, zero and legacy default school row IDs normalize consistently.');
$check($ints($own, 'learning_groups') === [1, 2] && $ints($school, 'learning_groups') === [1, 2], 'Own co-manager and explicit school groups are isolated.');
foreach (['class_enrollments', 'class_assessment_results', 'class_assessment_history'] as $table) {
    $check($ints($own, $table) === [1, 2, 4] && $ints($school, $table) === [1, 2, 4], "$table preserves authorized students and official/manual grades.");
}
foreach (['group_assessment_manual', 'group_assessment_marks', 'group_assessment_reports'] as $table) {
    $check($ints($own, $table) === [1, 2] && $ints($school, $table) === [1, 2], "$table includes other authorized teachers and excludes foreign school.");
}
$check($ints($own, 'problem_ownerships', 'problem_id') === [100, 400], 'Own authoring can span schools; it never selects other authors by membership alone.');
$check($ints($school, 'problem_ownerships', 'problem_id') === [100, 200], 'School data never follows actor home or authorship into school B.');
$check($ints($own, 'problem_metadata', 'problem_id') === [100, 400], 'Assigned foreign frozen quiz does not reveal its author private admin notes.');
$check($ints($own, 'quiz_revisions') === [100, 200, 400], 'Selected student attempt adds only its frozen foreign revision.');
foreach (['quiz_attempt_summaries', 'quiz_attempt_items', 'quiz_attempt_item_choices'] as $table) {
    $check($ints($own, $table) === [100, 200], "Owning problem 100 must not expose unrelated class attempt 101 in $table.");
}
$check($ints($school, 'quiz_question_bank') === [2], 'School bank roots require explicit ownership evidence, not author current school.');
$check($ints($own, 'submission_contexts', 'submission_id') === [1000, 2000], 'Source submissions follow managed class/group contexts.');
$check($ints($own, 'submission_ai_feedback', 'submission_id') === [1000, 2000], 'Source submission feedback follows the same exact students.');
$check($ints($global, 'submission_ai_feedback', 'submission_id') === [1000, 2000, 3000, 9000], 'Global retains legitimate context-free public submission feedback.');
$check($ints($own, 'assessment_workflow_records') === [1, 2, 4], 'Native class and explicitly authorized addon workflow tuples are selected.');
$check($ints($school, 'assessment_workflow_records') === [1, 2], 'A shared student identity alone grants no unrelated addon or school workflow.');
$check($ints($own, 'assessment_participation_events') === [101, 102], 'Participation focus observations follow authorized deployment scopes.');
$check($ints($own, 'background_jobs') === [1], 'Own asynchronous jobs cannot reveal other teacher jobs.');
$check($ints($school, 'background_jobs') === [], 'School-unbound operational jobs require explicit authorization roots.');
$check($ints($own, 'messages') === [1] && $ints($school, 'messages') === [], 'Personal correspondence does not become school data by user membership.');
$check($ints($own, 'user_profiles', 'user_id') === [10, 101, 102, 104], 'Minimal identities include only actor and assigned current/historical students.');
$check($ints($school, 'learner_level_profiles', 'user_id') === [], 'Cross-school aggregate skill profiles are not attributed by current school.');
$check($own['files']['attachment_ids'] === ['7', '8'] && $own['files']['source_references_must_be_authorized'], 'Media descriptors keep exact authorized IDs and require source proof.');
$identity = $query($own['identities']['sql'], $own['identities']['params']);
$check(!in_array(103, array_map('intval', array_column($identity, 'user_id')), true), 'WordPress identity adapter cannot accidentally load a foreign student.');
foreach ([$own, $school, $global, $default] as $plan) {
    $found = $violations($plan);
    $check($found === [], 'Valid native graph passes all guard SQL (' . $plan['metadata']['mode'] . '): ' . implode(',', $found));
    foreach ($plan['tables'] as $scope) {
        $rows = $query('SELECT `' . implode('`,`', $scope['projection']) . '` FROM `' . $scope['table'] . '` WHERE ' . $scope['where'], $scope['params']);
        foreach ($rows as $row) {
            $row = Catalog::sanitizeRow($scope, $row);
            $check(!str_contains(json_encode($row, JSON_THROW_ON_ERROR), 'SECRET'), 'Credentials, private birth dates, active grants and nested tokens never enter the archive.');
            if ($scope['table'] === 'user_profiles') { $check(array_keys($row) === ['user_id', 'affiliation', 'created_at', 'updated_at'], 'Identity projection never restores account status or profile secrets.'); }
            if ($scope['table'] === 'assessment_participation_leases') {
                $check($row['status'] === 'finished' && json_decode($row['state_json'], true)['status'] === 'finished', 'Participation cannot resume from duplicated JSON status.');
            }
            if ($scope['table'] === 'assessment_participation_native_runs') {
                $check($row['status'] === 'finished' && json_decode($row['state_json'], true)['status'] === 'finished', 'Native runs cannot resume from JSON state.');
            }
            if ($scope['table'] === 'background_jobs' || $scope['table'] === 'background_job_items') { $check($row['status'] === 'failed', 'Pending job execution is suspended.'); }
            if ($scope['table'] === 'background_job_steps') { $check(json_decode($row['checkpoint'])->emptyObject instanceof stdClass, 'Sanitizing credentials preserves JSON object/array identity.'); }
        }
    }
    foreach (['assessment_participation_locks', 'assessment_participation_handoffs', 'assessment_participation_quiz_access_grants'] as $table) {
        $scope = $plan['tables'][$table];
        $check(!$query('SELECT * FROM `' . $table . '` WHERE ' . $scope['where'], $scope['params']), 'Bearer/lock tables are excluded even from global data backup.');
    }
}
$query('UPDATE group_assessment_marks SET assessment_id=3 WHERE id=1');
$check(in_array('group_assessment_marks.assessment_id', $violations($school), true), 'Manual score cannot point into another school assessment.');
$query('UPDATE group_assessment_marks SET assessment_id=1 WHERE id=1');
$query('UPDATE class_group_links SET group_id=3 WHERE id=1');
$check(in_array('class_group_links.group_id', $violations($own), true), 'Class/group cross-school contamination is rejected.');
$query('UPDATE class_group_links SET group_id=1 WHERE id=1');
$query('UPDATE submission_contexts SET group_id=3 WHERE submission_id=1000');
$check(in_array('submission_contexts.cross_school', $violations($school), true), 'Submission links cannot bridge authorized and unauthorized schools.');
$query('UPDATE submission_contexts SET group_id=1 WHERE submission_id=1000');
$query('UPDATE quiz_attempt_items SET question_id=300 WHERE id=100');
$check(in_array('quiz_attempt_items.question_id', $violations($own), true), 'A valid question FK still must belong to the attempt frozen revision.');
$query('UPDATE quiz_attempt_items SET question_id=100 WHERE id=100');
$query('UPDATE background_job_events SET item_id=2 WHERE id=1');
$check(in_array('background_job_events.item_id', $violations($own), true), 'Operational job item cannot leak or attach to another teacher job.');
$query('UPDATE background_job_events SET item_id=1 WHERE id=1');
$check($violations($own) === [], 'Valid graph is restored after adversarial checks.');
$denied(static fn () => Catalog::plan(['mode' => 'school', 'actorId' => 10], $columns), 'School scope cannot be inferred from actor membership.');
$denied(static fn () => Catalog::plan(['actorId' => 10, 'classIds' => ['1 OR 1=1']], $columns), 'Injected root IDs are rejected.');
$denied(static fn () => Catalog::plan(['actorId' => 10, 'workflowContextKeys' => ['bad']], $columns), 'Opaque context keys must be exact hashes.');
$denied(static fn () => Catalog::plan(['actorId' => 10, 'sharedItems' => ['user_profiles' => [103]]], $columns), 'Arbitrary shared table selectors are rejected.');
$bad = $columns; $bad['unknown_owned_data'] = ['id', 'owner_user_id'];
$denied(static fn () => Catalog::plan(['actorId' => 10], $bad), 'New owned tables fail closed until scope review.');
$bad = $columns; $bad['classes'][] = 'future_secret';
$denied(static fn () => Catalog::plan(['actorId' => 10], $bad), 'Unreviewed schema columns cannot silently enter a backup.');
$bad = $columns; $bad['class_assessment_results'] = array_values(array_diff($bad['class_assessment_results'], ['class_id']));
$denied(static fn () => Catalog::plan(['actorId' => 10], $bad), 'Missing scope relation fields fail closed.');
echo "Scoped core backup OK: $count assertions; 78 declared tables, school/default/author/co-teacher isolation, source dependencies, minimal identities and secret-free suspended state.\n";
