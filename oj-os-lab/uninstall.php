<?php
declare(strict_types=1);
defined('WP_UNINSTALL_PLUGIN') || exit;
if (!get_option('oj_os_lab_delete_on_uninstall', false)) { return; }
global $wpdb;
$networkTable = $wpdb->prefix . 'oj_os_lab_projects';
$wpdb->query('DROP TABLE IF EXISTS `' . str_replace('`', '``', $networkTable) . '`');
foreach (['oj_os_lab_schema', 'oj_os_lab_install_retry', 'oj_os_lab_retention_days', 'oj_os_lab_delete_on_uninstall', 'oj_os_lab_project_limit', 'oj_os_lab_project_bytes'] as $networkOption) { delete_option($networkOption); }
wp_clear_scheduled_hook('oj_os_lab_cleanup');
