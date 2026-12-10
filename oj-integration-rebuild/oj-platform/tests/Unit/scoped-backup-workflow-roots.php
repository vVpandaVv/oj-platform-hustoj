<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ScopedBackupWorkflowRoots as Resolver;
use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ScopedCoreBackupCatalog as Catalog;

$platform = dirname(__DIR__, 2);
require "$platform/modules/Migration/Infrastructure/WordPress/ScopedBackupWorkflowRoots.php";
require "$platform/modules/Migration/Infrastructure/WordPress/ScopedCoreBackupCatalog.php";
if (!class_exists(SQLite3::class)) { throw new RuntimeException('Enable sqlite3 for this isolated fixture.'); }
$db = new SQLite3(':memory:'); $db->enableExceptions(true);
$db->createFunction('JSON_UNQUOTE', static fn ($value): mixed => $value === null ? null : (string) $value, 1);
$columns = [];
foreach (glob($platform . '/config/*-schema.php') as $file) {
    foreach (require $file as $definition) {
        $columns[$definition['name']] = array_column($definition['columns'], 'name');
        $fields = array_map(static fn ($column): string => '`' . $column['name'] . '` ' . ($column['name'] === 'id' ? 'INTEGER' : 'TEXT'), $definition['columns']);
        $db->exec('CREATE TABLE `' . $definition['name'] . '` (' . implode(',', $fields) . ')');
    }
}
$read = static function (string $sql, array $params = []) use ($db): array {
    if (!preg_match('/^SELECT /', $sql)) { throw new RuntimeException('Resolver must be read only.'); }
    $statement = $db->prepare($sql);
    foreach ($params as $i => $value) { $statement->bindValue($i + 1, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT); }
    $result = $statement->execute(); $rows = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) { $rows[] = $row; } $result->finalize(); return $rows;
};
$insert = static function (string $table, array $row) use ($db): void {
    $statement = $db->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')');
    foreach (array_values($row) as $i => $value) { $statement->bindValue($i + 1, $value, $value === null ? SQLITE3_NULL : (is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT)); }
    $statement->execute()->finalize();
};
$count = 0;
$check = static function (bool $ok, string $why) use (&$count): void { ++$count; if (!$ok) { throw new RuntimeException($why); } };
$plans = ['tables' => []];
$table = static function (string $addon, string $part, array $columns, array $rows, string $where, array $params = []) use ($db, $insert, &$plans): void {
    $physical = str_starts_with($part, 'oj_ai_') || str_starts_with($part, 'oj_ml_') ? $part : 'wp_' . $part;
    $db->exec('CREATE TABLE `' . $physical . '` (`' . implode('` TEXT,`', $columns) . '` TEXT)');
    foreach ($rows as $row) { $insert($physical, $row); }
    $plans['tables'][$addon . ':' . $part] = ['addon' => $addon, 'part' => $part, 'table' => $physical,
        'columns' => $columns, 'projection' => $columns, 'where' => $where, 'params' => $params];
};
$wkey = static fn (string $source, string $evaluation, string $assignment, int $student): string => hash('sha256',
    json_encode(['source' => $source, 'evaluation' => $evaluation, 'assignment' => $assignment, 'student' => $student],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
$skey = static fn (string $source, int|string $assignment, int|string $deployment): string => hash('sha256',
    json_encode(['source' => $source, 'assignment' => $assignment, 'deployment' => $deployment], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
$common = [];
$workflow = static function (string $label, string $source, string $evaluation, string $assignment, int $student) use ($insert, $wkey, &$common): void {
    $key = $wkey($source, $evaluation, $assignment, $student); $common[$label] = $key;
    $insert('assessment_workflow_records', ['id' => count($common), 'context_key' => $key, 'source_id' => $source,
        'evaluation_id' => $evaluation, 'assignment_id' => $assignment, 'student_id' => $student, 'state_json' => '{}']);
};
$insert('classes', ['id' => 1, 'owner_user_id' => 10, 'school_id' => 1]);
$insert('classes', ['id' => 2, 'owner_user_id' => 20, 'school_id' => 2]);
$insert('learning_groups', ['id' => 1, 'owner_user_id' => 10, 'school_id' => 1]);
$insert('learning_groups', ['id' => 2, 'owner_user_id' => 20, 'school_id' => 2]);
$insert('group_memberships', ['id' => 1, 'group_id' => 1, 'user_id' => 101]);
$insert('group_memberships', ['id' => 2, 'group_id' => 2, 'user_id' => 102]);
$insert('class_enrollments', ['id' => 1, 'class_id' => 1, 'user_id' => 101]);

$table('edu-games', 'edu_games_typing_evaluations', ['id'], [['id' => 1]], '1=1');
$table('edu-games', 'edu_games_typing_targets', ['evaluation_id', 'user_id'], [
    ['evaluation_id' => 1, 'user_id' => 101], ['evaluation_id' => 1, 'user_id' => 102]], 'user_id=?', [101]);
$workflow('typing-own', 'edu-games', 'typing:1', 'typing:1', 101);
$workflow('typing-foreign-student', 'edu-games', 'typing:1', 'typing:1', 102);
$workflow('typing-partial-design', 'edu-games', 'typing:1', 'typing:1', 0);
$workflow('typing-other-deployment', 'edu-games', 'typing:2', 'typing:2', 101);

$table('oj-essay-interview', 'oj_essay_assignments', ['id'], [['id' => 1]], '1=1');
$table('oj-essay-interview', 'oj_essay_targets', ['id', 'assignment_id'], [
    ['id' => 11, 'assignment_id' => 1], ['id' => 12, 'assignment_id' => 1]], 'id=?', [11]);
$table('oj-essay-interview', 'oj_essay_sessions', ['assignment_id', 'target_id', 'student_id'], [
    ['assignment_id' => 1, 'target_id' => 11, 'student_id' => 101], ['assignment_id' => 1, 'target_id' => 12, 'student_id' => 102]], 'target_id=?', [11]);
$workflow('essay-own', 'oj-essay-interview', 'essay.target:11', 'essay.design:1', 101);
$workflow('essay-other-target', 'oj-essay-interview', 'essay.target:12', 'essay.design:1', 101);
$workflow('essay-other-student', 'oj-essay-interview', 'essay.target:11', 'essay.design:1', 102);
$workflow('essay-partial-design', 'oj-essay-interview', 'essay.design:1', 'essay.design:1', 0);

$table('oj-ml-playgrounds', 'oj_ml_assignments', ['id', 'status'], [['id' => 21, 'status' => 'published']], '1=1');
$table('oj-ml-playgrounds', 'oj_ml_assignment_learners', ['assignment_id', 'user_id'], [
    ['assignment_id' => 21, 'user_id' => 101], ['assignment_id' => 22, 'user_id' => 102]], 'assignment_id=?', [21]);
$db->exec('CREATE TABLE oj_ml_events (id INTEGER,assignment_id INTEGER,event_type TEXT,payload_json TEXT)');
$insert('oj_ml_events', ['id' => 1, 'assignment_id' => 21, 'event_type' => 'assignment.published', 'payload_json' => '{"sourceId":7}']);
$workflow('ml-own', 'oj-ml-playgrounds', '21', '21', 101);
$workflow('ml-other', 'oj-ml-playgrounds', '22', '22', 101);

$uuid = '11111111-1111-1111-1111-111111111111'; $sourceUuid = '00000000-0000-0000-0000-000000000030';
$table('oj-code-lab', 'oj_code_lab_projects', ['id', 'uuid', 'kind', 'source_id', 'owner_user_id', 'context_type', 'context_id'], [
    ['id' => 30, 'uuid' => $sourceUuid, 'kind' => 'template', 'source_id' => null, 'owner_user_id' => 20, 'context_type' => null, 'context_id' => null],
    ['id' => 31, 'uuid' => $uuid, 'kind' => 'assignment', 'source_id' => 30, 'owner_user_id' => 10, 'context_type' => 'group', 'context_id' => 'group:1']], 'id=?', [31]);
$table('oj-code-lab', 'oj_code_lab_project_submissions', ['project_id', 'user_id'], [['project_id' => 31, 'user_id' => 101]], '1=1');
$workflow('code-own', 'oj-code-lab', $uuid, $uuid, 101);
$workflow('code-foreign-user', 'oj-code-lab', $uuid, $uuid, 102);

$table('oj-primm', 'oj_primm_activities', ['id', 'context_type', 'context_id', 'status'], [
    ['id' => 41, 'context_type' => 'group', 'context_id' => 'group:1', 'status' => 'active']], '1=1');
$table('oj-primm', 'oj_primm_attempts', ['activity_id', 'user_id'], [['activity_id' => 41, 'user_id' => 101]], '1=1');
$workflow('primm-canonical', 'oj-primm', 'primm.activity:41', 'primm.activity:41', 101);
$workflow('primm-design-alias', 'oj-primm', '41', '41', 0);
$workflow('primm-other-activity', 'oj-primm', '42', '42', 101);

$table('oj-physical-computing', 'oj_physical_computing_pc_records', ['id', 'kind', 'parent_id', 'owner_id', 'class_id', 'group_id'], [
    ['id' => 51, 'kind' => 'sheet', 'parent_id' => 0, 'owner_id' => 10, 'class_id' => 0, 'group_id' => 0],
    ['id' => 52, 'kind' => 'deployment', 'parent_id' => 51, 'owner_id' => 10, 'class_id' => 0, 'group_id' => 1],
    ['id' => 53, 'kind' => 'submission', 'parent_id' => 52, 'owner_id' => 101, 'class_id' => 0, 'group_id' => 1]], '1=1');
$workflow('physical-own', 'oj-physical-computing', '52', '52', 101);
$workflow('physical-other-deployment', 'oj-physical-computing', '54', '54', 101);

$table('teaching-tools', 'teaching_tools_sessions', ['id', 'tool_type', 'context_type', 'context_id'], [
    ['id' => 61, 'tool_type' => 'quiz', 'context_type' => 'group', 'context_id' => 'group:1']], '1=1');
$table('teaching-tools', 'teaching_tools_session_participants', ['session_id', 'user_id'], [['session_id' => 61, 'user_id' => 101]], '1=1');
$db->exec('CREATE TABLE wp_options (option_name TEXT,option_value TEXT)');
$insert('wp_options', ['option_name' => 'teaching_tools_design_10_quiz_' . str_repeat('a', 32), 'option_value' => 'VALUE MUST NEVER BE READ']);
$insert('wp_options', ['option_name' => 'teaching_tools_design_20_quiz_' . str_repeat('b', 32), 'option_value' => 'FOREIGN VALUE']);
$workflow('teaching-own', 'teaching-tools', 'session:61:g:1', '61', 101);
$workflow('teaching-wrong-group', 'teaching-tools', 'session:61:g:2', '61', 101);
$workflow('teaching-own-design', 'teaching-tools', 'design:quiz:' . str_repeat('a', 32), 'design:quiz:' . str_repeat('a', 32), 0);
$workflow('teaching-foreign-design', 'teaching-tools', 'design:quiz:' . str_repeat('b', 32), 'design:quiz:' . str_repeat('b', 32), 0);

$aid = str_repeat('0', 25) . '1'; $wid = str_repeat('0', 25) . '2'; $pub = str_repeat('0', 25) . '3';
$table('oj-ai-dashboard', 'oj_ai_assignments', ['id', 'public_id', 'worksheet_publication_public_id'], [['id' => 71, 'public_id' => $aid, 'worksheet_publication_public_id' => $pub]], '1=1');
$table('oj-ai-dashboard', 'oj_ai_assignment_targets', ['assignment_id', 'learner_user_id'], [['assignment_id' => 71, 'learner_user_id' => 101]], '1=1');
$table('oj-ai-dashboard', 'oj_ai_worksheets', ['id', 'public_id'], [['id' => 72, 'public_id' => $wid]], '0=1');
$db->exec('CREATE TABLE oj_ai_worksheet_publications (id INTEGER,public_id TEXT,worksheet_id INTEGER)');
$insert('oj_ai_worksheet_publications', ['id' => 73, 'public_id' => $pub, 'worksheet_id' => 72]);
$workflow('worksheet-own', 'oj-ai-dashboard', 'worksheet:' . $aid, 'worksheet:' . $aid, 101);
$workflow('worksheet-other-student', 'oj-ai-dashboard', 'worksheet:' . $aid, 'worksheet:' . $aid, 102);
$workflow('worksheet-wrong-root', 'oj-ai-dashboard', 'worksheet:' . $wid, 'worksheet:' . $wid, 101);

$scope = ['source' => 'core-classes', 'assignment' => 1, 'deployment' => 3];
$insert('assessment_participation_policies', ['scope_key' => $skey(...array_values($scope)), 'source_id' => 'core-classes', 'state_json' => json_encode(['scope' => $scope])]);
$insert('quiz_attempt_summaries', ['id' => 81, 'problem_id' => 100, 'quiz_revision_id' => 9, 'user_id' => 101]);
$insert('quiz_attempt_summaries', ['id' => 82, 'problem_id' => 100, 'quiz_revision_id' => 9, 'user_id' => 101]);
foreach ([83 => 1, 84 => 2] as $attempt => $class) {
    $insert('quiz_attempt_summaries', ['id' => $attempt, 'problem_id' => 100, 'quiz_revision_id' => 9, 'user_id' => 101]);
    $context = ['source' => 'core-quiz', 'assignment' => 100, 'deployment' => 9, 'student' => 101, 'attempt' => $attempt];
    $contextKey = hash('sha256', json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    $insert('assessment_participation_native_runs', ['id' => $attempt, 'context_key' => $contextKey,
        'scope_key' => $skey('core-quiz', 100, 9), 'actor_id' => 101,
        'state_json' => json_encode(['context' => $context, 'metadata' => ['navigation' => ['classId' => $class, 'contestId' => null]]], JSON_THROW_ON_ERROR)]);
}
$root = ['mode' => 'own', 'actorId' => 10, 'classIds' => [1], 'groupIds' => [1], 'quizAttemptIds' => [81]];
$resolved = Resolver::resolve($root, [$plans], $read);
$check(in_array('83', $resolved['quizAttemptIds'], true) && !in_array('84', $resolved['quizAttemptIds'], true), 'Native quiz attempts are discovered from original class navigation, never current membership or shared student identity.');
foreach (['typing-own', 'essay-own', 'ml-own', 'code-own', 'primm-canonical', 'primm-design-alias', 'physical-own',
    'teaching-own', 'teaching-own-design', 'worksheet-own'] as $name) {
    $check(in_array($common[$name], $resolved['workflowContextKeys'], true), "Authorized $name common output key is retained.");
}
foreach (['typing-foreign-student', 'typing-partial-design', 'typing-other-deployment', 'essay-other-target',
    'essay-other-student', 'essay-partial-design', 'ml-other', 'code-foreign-user', 'primm-other-activity',
    'physical-other-deployment', 'teaching-wrong-group', 'teaching-foreign-design', 'worksheet-other-student', 'worksheet-wrong-root'] as $name) {
    $check(!in_array($common[$name], $resolved['workflowContextKeys'], true), "Unselected $name must not be dependency-expanded.");
}
foreach ([['oj-ml-playgrounds', '7', '21'], ['oj-code-lab', $sourceUuid . ':10', $uuid], ['oj-physical-computing', '51', '52'],
    ['oj-ai-dashboard', $wid, $aid], ['core-classes', 1, 3]] as $scope) {
    $check(in_array($skey(...$scope), $resolved['participationScopeKeys'], true), 'Native source/deployment types produce the exact participation hash.');
}
$check(!in_array($skey('oj-ml-playgrounds', '21', '21'), $resolved['participationScopeKeys'], true), 'ML published source ID is not guessed from the deployment ID.');
$check(!in_array($skey('oj-ai-dashboard', $wid, 'draft'), $resolved['participationScopeKeys'], true), 'A managed distribution does not grant the foreign worksheet draft policy.');

$typingScope = $skey('edu-games', 'typing:1', 'typing:1');
$quizScope = $skey('core-quiz', 100, 9);
$nativeKey = static fn (int $attempt): string => hash('sha256', json_encode(['source' => 'core-quiz', 'assignment' => 100,
    'deployment' => 9, 'student' => 101, 'attempt' => $attempt], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
foreach ([['typing101', $typingScope, 101, str_repeat('c', 64)], ['typing102', $typingScope, 102, str_repeat('d', 64)],
    ['quiz81', $quizScope, 101, $nativeKey(81)], ['quiz82', $quizScope, 101, $nativeKey(82)],
    ['quiz83', $quizScope, 101, $nativeKey(83)], ['quiz84', $quizScope, 101, $nativeKey(84)]] as [$id, $scopeKey, $actor, $contextKey]) {
    $insert('assessment_participation_leases', ['participation_id' => $id, 'scope_key' => $scopeKey, 'actor_id' => $actor,
        'context_key' => $contextKey, 'state_json' => '{}']);
    $insert('assessment_participation_events', ['id' => strlen($id) * 100 + $actor + ($id === 'quiz82' ? 1 : 0),
        'participation_id' => $id, 'state_json' => '{}']);
}
$core = Catalog::plan($resolved, Catalog::schemaColumnsSubset($columns));
$selected = $core['tables']['assessment_participation_leases'];
$rows = $read('SELECT participation_id FROM assessment_participation_leases WHERE ' . $selected['where'] . ' ORDER BY participation_id', $selected['params']);
$check(array_column($rows, 'participation_id') === ['quiz81', 'quiz83', 'typing101'], 'A shared evaluation scope cannot reintroduce foreign students, or another class attempt of the same student.');
$event = $core['tables']['assessment_participation_events'];
$rows = $read('SELECT participation_id FROM assessment_participation_events WHERE ' . $event['where'] . ' ORDER BY participation_id', $event['params']);
$check(array_column($rows, 'participation_id') === ['quiz81', 'quiz83', 'typing101'], 'Focus-event descendants inherit the exact native participation selection.');

$global = ['mode' => 'global', 'actorId' => 10];
$check(Resolver::resolve($global, [], static function (): never { throw new RuntimeException('Global should not discover subset roots.'); }) === $global, 'Global scope is not accidentally narrowed.');
$bad = $plans; unset($bad['tables']['oj-essay-interview:oj_essay_sessions']);
try { Resolver::resolve($root, [$bad], $read); $check(false, 'Missing descendant source must fail closed.'); }
catch (DomainException) { $check(true, 'Missing descendant source fails closed.'); }
$db->exec("UPDATE assessment_workflow_records SET context_key='" . str_repeat('f', 64) . "' WHERE context_key='" . $common['typing-own'] . "'");
try { Resolver::resolve($root, [$plans], $read); $check(false, 'Forged common context hash must fail.'); }
catch (DomainException) { $check(true, 'Forged common context hash fails closed.'); }
echo "Scoped workflow roots OK: $count assertions; eight native sources, publication identity anchors, partial deployment/student isolation, exact participation types and quiz attempts.\n";
