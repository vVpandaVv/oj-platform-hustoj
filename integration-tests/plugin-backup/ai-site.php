<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\AiDashboardBackupBinding;

$site = realpath((string)getenv('OJ_BACKUP_TEST_SITE'));
if (PHP_SAPI !== 'cli' || !$site || basename($site) !== 'site' || !str_starts_with(basename(dirname($site)), 'oj-backup-test-')
    || !preg_match('/^[a-f0-9]{48}$/D', (string)getenv('OJ_BACKUP_TEST_SECRET'))) exit(2);
require $site.'/wp-load.php';
if (DB_NAME !== 'oj_backup_test' || !preg_match('/^127\.0\.0\.1:[0-9]+$/D', DB_HOST) || $wpdb->prefix !== 'wpf_') exit(2);
wp_set_current_user(1);

$id = 7101;
$time = '2026-01-03 04:05:06';
$payload = '{"text":"synthetic backup note"}';
$parent = [
    'id'=>$id, 'public_id'=>str_pad('1',26,'0',STR_PAD_LEFT),
    'created_by_user_id'=>1, 'created_at_utc'=>$time, 'updated_by_user_id'=>1, 'updated_at_utc'=>$time,
    'state'=>'complete', 'idempotency_key'=>'fixture-parent', 'requested_at_utc'=>$time,
    'prompt_contract_version'=>'v1', 'input_schema_version'=>'v1', 'output_schema_version'=>'v1',
    'authorization_envelope_version'=>'v1', 'authorization_envelope_json'=>'{}',
    'authorization_envelope_hash'=>hash('sha256','{}'), 'enqueue_correlation_id'=>'fixture-parent',
];
foreach (['submission_revision','worksheet_publication','policy_revision','rubric_revision','review_rule_revision'] as $key)
    $parent[$key.'_public_id']=$parent['public_id'];
foreach (['submission_revision','publication','policy','rubric','review_rule'] as $key)
    $parent[$key.'_hash']=hash('sha256',$key);
$note = [
    'id'=>8101, 'public_id'=>str_pad('2',26,'0',STR_PAD_LEFT), 'student_note_public_id'=>str_pad('3',26,'0',STR_PAD_LEFT),
    'created_by_user_id'=>1, 'created_at_utc'=>$time, 'content_hash'=>hash('sha256',$payload),
    'submission_evaluation_id'=>$id, 'revision_no'=>1, 'state'=>'draft', 'include_in_reports'=>0,
    'note_schema'=>'fixture', 'note_version'=>1, 'note_json'=>$payload, 'note_hash'=>hash('sha256',$payload),
];
$insert = static function (string $table, array $row) use ($wpdb): void {
    if ($wpdb->insert($table,$row)!==1) throw new RuntimeException('Synthetic insert failed: '.$table.' '.$wpdb->last_error);
};
$delete = static function (string $table, int $id) use ($wpdb): void {
    if ($wpdb->delete($table,['id'=>$id])!==1) throw new RuntimeException('Expected to remove one synthetic row: '.$table);
};
switch ($argv[1] ?? '') {
    case 'activate':
        require_once ABSPATH.'wp-admin/includes/plugin.php';
        $result=activate_plugin('oj-ai-dashboard/oj-ai-dashboard.php');
        if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
        if (!is_plugin_active('oj-ai-dashboard/oj-ai-dashboard.php')) throw new RuntimeException('Activation did not finish');
        break;
    case 'pin':
        $setting=get_option('oj_platform_installation_id');
        $installation=is_array($setting) ? $setting['value'] : $setting;
        echo 'PIN '.AiDashboardBackupBinding::pinForReview($wpdb->dbh,$installation,$wpdb->prefix).PHP_EOL;
        break;
    case 'seed':
        $insert('oj_ai_submission_evaluations',$parent);
        $insert('oj_ai_student_note_revisions',$note);
        update_option('backup_unrelated','before');
        break;
    case 'mutate':
        $delete('oj_ai_student_note_revisions',$note['id']);
        update_option('backup_unrelated','after');
        break;
    case 'drop-parent':
        $delete('oj_ai_submission_evaluations',$id);
        break;
    case 'return-parent':
        $parent['enqueue_correlation_id']='after-backup';
        $insert('oj_ai_submission_evaluations',$parent);
        break;
    case 'inspect':
        $row=$wpdb->get_row('SELECT * FROM oj_ai_student_note_revisions WHERE id=8101',ARRAY_A);
        $parentMarker=$wpdb->get_var('SELECT enqueue_correlation_id FROM oj_ai_submission_evaluations WHERE id=7101');
        echo 'STATE '.json_encode([$row,$parentMarker,get_option('backup_unrelated')],JSON_THROW_ON_ERROR).PHP_EOL;
        break;
    case 'seed-grades':
    case 'edit-grades':
    case 'read-grades':
    case 'change-parent-id':
    case 'reset-parent-id':
        require __DIR__.'/ai-grades.php';
        break;
    default: exit(2);
}
echo 'DONE'.PHP_EOL;
