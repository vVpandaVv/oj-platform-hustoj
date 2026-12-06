<?php

declare(strict_types=1);

// Standalone workspace contract. No connection, WordPress bootstrap or installed plugin required.
$platform = dirname(__DIR__, 2);
$workspace = dirname($platform, 2);
$inventory = require $platform . '/config/backup-addons.php';
$registry = json_decode(file_get_contents($workspace . '/_release-kit/plugins.json'), true, 512, JSON_THROW_ON_ERROR);
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$sameSet = static function (array $a, array $b, string $label) use ($check): void {
    sort($a);
    sort($b);
    $check($a === $b, "$label: " . json_encode([$a, $b], JSON_UNESCAPED_UNICODE));
};
$addons = array_diff_key(array_column($registry['plugins'], null, 'id'), array_flip([
    'oj-platform', 'oj-platform-judge0', 'oj-platform-standalone',
]));
$sameSet(array_keys($inventory), array_keys($addons), 'Release registry coverage');
$designs = ['edu-games', 'oj-concept-lab', 'oj-logic-lab', 'oj-os-lab'];
$posts = ['oj-research' => ['ojr_share_design'], 'readcontents-library' => ['rcis_content_node', 'rc_reading_check']];
$readerMeta = ['_rcis_node_type', '_rcis_node_status', '_rcis_content_type', '_rcis_schema_version',
    '_rcis_metadata', '_rcis_lesson_document', '_rc_assessment_scope'];
// Whole-table snapshots cannot remove a secret column, including secrets in JSON or a linked URL.
$prefixTables = [
    'edu-games' => ['edu_games_', ['scores', 'progress', 'ai_model_lab_attempts', 'typing_evaluations', 'typing_targets', 'team_members']],
    'focus-tracker' => ['focus_tracker_', ['activities', 'scores', 'daily_statistics', 'teacher_journal']],
    'learning-materials' => ['learning_material_', ['groups']],
    'oj-code-arena' => ['oj_code_arena_', ['problems', 'rounds', 'round_players']],
    'oj-code-lab' => ['oj_code_lab_', ['notebooks', 'projects', 'project_work', 'project_submissions', 'uploads']],
    'oj-essay-interview' => ['oj_essay_', ['assignments', 'targets', 'library', 'figures']],
    'oj-os-lab' => ['oj_os_lab_', ['projects']],
    'oj-physical-computing' => ['oj_physical_computing_', ['exercises', 'exercise_classes', 'exercise_groups', 'projects',
        'attempts', 'assignments', 'lesson_projects', 'lesson_results']],
    'oj-primm' => ['oj_primm_', ['activities', 'attempts', 'events', 'reports']],
    'teaching-tools' => ['teaching_tools_', ['seating_layouts', 'seating_history', 'lesson_templates']],
];
$optionNames = [
    'edu-games' => ['edu_games_closed_games', 'edu_games_visibility_per_school', 'edu_games_realtime'],
    'focus-tracker' => ['focus_tracker_settings', 'focus_tracker_statistics_coverage_since'],
    'oj-code-arena' => ['oj_code_arena_bank_version', 'oj_code_arena_bank_shares'],
    'oj-concept-lab' => ['oj_concept_lab_closed'],
    'oj-ml-playgrounds' => ['oj_ml_playgrounds_settings', 'oj_ml_teaching_datasets_v1'],
    'oj-network-lab' => ['oj_network_lab_retention_days', 'oj_network_lab_delete_on_uninstall'],
    'oj-os-lab' => ['oj_os_lab_retention_days', 'oj_os_lab_delete_on_uninstall', 'oj_os_lab_project_limit', 'oj_os_lab_project_bytes'],
    'oj-physical-computing' => ['oj_physical_computing_samples', 'oj_physical_computing_shared_since', 'oj_physical_computing_shared_legacy'],
    'oj-primm' => ['oj_primm_class_settings', 'oj_primm_generation_policy', 'oj_primm_retention_days', 'oj_primm_delete_on_uninstall'],
    'readcontents-library' => ['rcis_lesson_overrides'],
    'teaching-tools' => ['teaching_tools_retention_days', 'teaching_tools_active_session_hours'],
];
foreach ($inventory as $slug => $item) {
    $sameSet(array_keys($item), ['label', 'entry', 'tables', 'table_columns', 'absolute_tables', 'options', 'post_types', 'meta_keys', 'design_kind', 'limits'], $slug);
    $plugin = $addons[$slug];
    $header = file_get_contents("$workspace/{$plugin['source']}/{$plugin['mainFile']}");
    $check($item['entry'] === "$slug/{$plugin['mainFile']}", "$slug activation basename");
    $check(preg_match('/^\s*\* Plugin Name: (.+)$/m', $header, $match) === 1 && trim($match[1]) === $item['label'], "$slug label");
    $check(is_string($item['limits']) && trim($item['limits']) !== '', "$slug missing limits");
    foreach (['tables', 'absolute_tables', 'options', 'post_types', 'meta_keys'] as $field) {
        $list = $item[$field];
        $check(array_is_list($list) && count(array_unique($list)) === count($list), "$slug.$field not a unique list");
        foreach ($list as $value) {
            $check(is_string($value) && preg_match('/^[a-z_][a-z0-9_]*$/D', $value) === 1, "$slug.$field not an exact identifier");
        }
    }
    [$base, $names] = $prefixTables[$slug] ?? ['', []];
    $sameSet($item['tables'], array_map(fn ($name) => $base . $name, $names), "$slug prefixed tables");
    $projectedTable = ['oj-code-lab' => 'oj_code_lab_datasets', 'learning-materials' => 'learning_materials'][$slug] ?? null;
    $sameSet(array_keys($item['table_columns']), $projectedTable === null ? [] : [$projectedTable], "$slug projection scope");
    if ($projectedTable !== null) {
        $columns = $item['table_columns'][$projectedTable];
        $check(!in_array($projectedTable, $item['tables'], true) && array_is_list($columns), "$slug projection must never select whole rows");
        // The installer must permit inserts without source_url; a new mandatory column requires review.
        $expected = $slug === 'oj-code-lab'
            ? ['id', 'label', 'icon', 'source', 'kaggle_owner', 'kaggle_slug', 'upload_key', 'file_name', 'sample_key', 'created_by', 'created_at', 'sort_order']
            : ['id', 'title', 'description', 'category', 'tags_json', 'is_pinned', 'publication_status', 'publish_from', 'publish_until', 'storage_filename',
                'original_filename', 'extension', 'mime_type', 'file_size', 'uploaded_by_user_id', 'created_at', 'updated_at'];
        $sameSet($columns, $expected, "$slug safe projection");
        $installer = file_get_contents("$workspace/{$plugin['source']}/src/Database/Installer.php");
        $check(preg_match_all('/CREATE TABLE [^\n]+\(([^;]+?)PRIMARY KEY\s+\(id\)/s', $installer, $blocks) > 0, "$slug CREATE TABLE");
        $matching = array_values(array_filter($blocks[1], static fn ($ddl) => preg_match('/^\s*source_url\s+(?:text|varchar\(500\)) NULL,/m', $ddl)));
        $check(count($matching) === 1, "$slug nullable source URL");
        preg_match_all('/^\s*([a-z_]+)\s+(?:bigint|varchar|longtext|text|tinyint|int|datetime)\b/m', $matching[0], $declared);
        $sameSet($declared[1], [...$expected, 'source_url'], "$slug review catalog schema drift");
    }
    $sameSet($item['options'], $optionNames[$slug] ?? [], "$slug site options");
    $sameSet($item['post_types'], $posts[$slug] ?? [], "$slug dedicated post types");
    $sameSet($item['meta_keys'], $slug === 'readcontents-library' ? $readerMeta : [], "$slug postmeta");
    $check($item['design_kind'] === (in_array($slug, $designs, true) ? $slug : null), "$slug shared designs");
    if (!in_array($slug, ['oj-ai-dashboard', 'oj-ml-playgrounds'], true)) {
        $check($item['absolute_tables'] === [], "$slug unexpected absolute table");
    }
}

// Audit the entire active Foundation catalog: a new physical table requires an explicit decision.
define('ABSPATH', __DIR__ . '/');
$foundation = "$workspace/oj-ai-dashboard/src/Database/Foundation";
foreach (['Schema_Profile', 'Table_Definition', 'Schema_Catalog'] as $class) {
    require "$foundation/$class.php";
}
$catalog = new OJAI\Dashboard\Database\Foundation\Schema_Catalog();
require "$foundation/Schema_Preflight.php";
require "$foundation/Schema_Preflight_Result.php";

// Even a ledger copied intact from an old installation passes the real add-on preflight.
$oldLedger = [
    'addon_id' => 'oj-ai-dashboard',
    'owner_marker' => hash('sha256', 'oj-ai-dashboard|literal-oj-ai-schema-owner|v1'),
    'schema_version' => $catalog::SCHEMA_VERSION,
    'schema_fingerprint' => $catalog->fingerprint(),
    'state' => 'runtime_ready',
];
$preflight = new OJAI\Dashboard\Database\Foundation\Schema_Preflight($catalog);
$check($preflight->inspect($catalog->table_names(), $oldLedger)->is_ready(), 'Valid foreign ledger is not site binding');
$oldLedger['owner_marker'] = str_repeat('0', 64);
$check(!$preflight->inspect($catalog->table_names(), $oldLedger)->is_ready(), 'Invalid schema owner accepted');
$ai = $inventory['oj-ai-dashboard']['absolute_tables'];
$omitted = ['installations', 'schema_migrations', 'audit_events', 'outbox_events', 'purge_jobs',
    'submission_receipts', 'zip_uploads', 'zip_upload_items', 'worksheet_evaluations', 'worksheet_evaluation_inputs',
    'submission_evaluations', 'submission_evaluation_inputs', 'evaluation_runs', 'evaluation_attempts',
    'private_files', 'export_jobs', 'pdf_artifacts', 'import_runs', 'import_items'];
$sameSet($catalog->table_names(), array_merge($ai, array_map(fn ($name) => 'oj_ai_' . $name, $omitted)), 'Foundation inventory');
$preceding = [];
$external = [];
foreach ($ai as $name) {
    foreach ($catalog->table($name)->foreign_keys() as $fk) {
        $parent = $fk['table'];
        if (in_array($parent, $ai, true)) {
            $check($parent === $name || isset($preceding[$parent]), "$name.{$fk['column']} requires $parent earlier in the archive");
        } else {
            $check($fk['reference'] === 'id' && in_array($parent, ['oj_ai_worksheet_evaluations', 'oj_ai_submission_evaluations', 'oj_ai_evaluation_runs'], true), "$name unexpected external parent");
            $external[$name][$fk['column']] = $parent;
        }
    }
    $preceding[$name] = true;
    foreach (array_keys($catalog->table($name)->columns()) as $column) {
        $check(!preg_match('/token|nonce|password|secret|credential|authorization_envelope/i', $column), "$name.$column requires projection");
    }
}
require "$platform/modules/Migration/Infrastructure/WordPress/AiDashboardGradeParents.php";
$check($external == CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\AiDashboardGradeParents::REFERENCES,
    'Every external grade FK must have exactly one identity check');
$links = CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\AiDashboardGradeParents::GRADE_LINKS;
$grades = $external + $links;
$internal = [];
foreach (array_keys($grades) as $name) {
    foreach ($catalog->table($name)->foreign_keys() as $fk) {
        if (isset($grades[$fk['table']])) {
            $check($fk['reference'] === 'id', "$name grade ancestor must be indexed by id");
            $internal[$name][$fk['column']] = $fk['table'];
        }
    }
}
$check(count($grades) === 9 && $internal == $links, 'Every included grade ancestor must lead to its external identity check');
foreach (array_unique(array_merge(...array_values(array_map('array_values', $external)))) as $parent) {
    $definition = $catalog->table($parent);
    $check($definition->columns()['public_id'] === 'CHAR(26) NOT NULL'
        && array_filter($definition->indexes(), static fn ($index) => $index['unique'] && $index['columns'] === ['public_id']),
        "$parent must have its own unique public_id anchor");
}

// A non-default WP prefix must not change the physical ML names.
class wpdb { public string $prefix = 'school_27_'; }
require "$workspace/oj-ml-playgrounds/src/Database/Tables.php";
$ml = get_object_vars(new OJML\Playgrounds\Database\Tables(new wpdb()));
$sameSet(array_values($ml), array_merge($inventory['oj-ml-playgrounds']['absolute_tables'], ['oj_ml_events']), 'ML physical inventory');
$research = require "$workspace/oj-integration-rebuild/oj-research/config/schema.php";
$researchTables = array_column($research, 'name');
$sameSet($researchTables, ['research_studies', 'research_participants', 'research_records'], 'Review new Research storage for consent/withdrawal');
foreach ($inventory as $slug => $item) {
    $selected = [...$item['tables'], ...$item['absolute_tables'], ...array_keys($item['table_columns'])];
    $check(!array_intersect($researchTables, $selected), "$slug could restore withdrawn Research participation");
}
echo 'Backup inventory OK: ' . count($inventory) . ' add-ons, ' . count($ai) . ' AI and ' . (count($ml) - 1) . " ML fixed tables.\n";
