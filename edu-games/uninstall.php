<?php
declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

$tables = array(
    $wpdb->prefix . 'edu_games_scores',
    $wpdb->prefix . 'edu_games_sessions',
    $wpdb->prefix . 'edu_games_team_members',
    $wpdb->prefix . 'edu_games_teams',
    $wpdb->prefix . 'edu_games_ai_model_lab_attempts',
    $wpdb->prefix . 'edu_games_binary_rooms',
    $wpdb->prefix . 'edu_games_binary_results',
    $wpdb->prefix . 'edu_games_typing_reviews',
    $wpdb->prefix . 'edu_games_typing_batches',
    $wpdb->prefix . 'edu_games_typing_seeds',
    $wpdb->prefix . 'edu_games_typing_runs',
    $wpdb->prefix . 'edu_games_typing_targets',
    $wpdb->prefix . 'edu_games_typing_evaluations',
    $wpdb->prefix . 'edu_games_arcade_runs',
    $wpdb->prefix . 'edu_games_learning_runs',
    $wpdb->prefix . 'edu_games_progress',
);

// The AI model lab installer renamed an incompatible prototype table to
// `<ai attempts table, 40 chars>_legacy_<12 hex>` and recorded the name. Drop
// it only when the stored name has exactly that shape.
$legacy_ai_backup = (string) get_option('edu_games_legacy_ai_backup', '');
$legacy_ai_prefix = substr($wpdb->prefix . 'edu_games_ai_model_lab_attempts', 0, 40) . '_legacy_';
if (str_starts_with($legacy_ai_backup, $legacy_ai_prefix)
    && preg_match('/\A[a-f0-9]{12}\z/D', substr($legacy_ai_backup, strlen($legacy_ai_prefix)))) {
    $tables[] = $legacy_ai_backup;
}

foreach ($tables as $table) {
    $wpdb->query('DROP TABLE IF EXISTS `' . $table . '`');
}

$ranking_page_id = (int) get_option('edu_games_ranking_page_id');
if ($ranking_page_id > 0) {
    wp_delete_post($ranking_page_id, true);
}

delete_option('edu_games_db_version');
delete_option('edu_games_learning_schema');
delete_option('edu_games_progress_schema');
delete_option('edu_games_legacy_ai_backup');
delete_option('edu_games_binary_team_secret');
delete_option('edu_games_realtime');
wp_clear_scheduled_hook('edu_games_binary_team_maintenance');
delete_option('edu_games_closed_games');
delete_option('edu_games_visibility_per_school');
delete_option('edu_games_ranking_page_id');
delete_option('edu_games_ranking_page_cleanup_done');
delete_option('edu_games_ranking_page_removed');
