<?php
declare(strict_types=1);
$site = realpath((string)getenv('F_WP'));
if (PHP_SAPI !== 'cli' || !$site || !is_file(dirname($site, 2).'/.f-audit')) { exit(2); }
require $site.'/wp-load.php';
if (DB_NAME !== 'f_audit' || !WP_HTTP_BLOCK_EXTERNAL || !str_starts_with(DB_HOST, '127.0.0.1:')
    || realpath($wpdb->get_var('SELECT @@datadir')) !== realpath(dirname($site, 2).'/db')) { exit(2); }
function workbarInsert(string $table, array $row): int {
    global $wpdb;
    if (!$wpdb->insert($table, $row)) { throw new RuntimeException($table.': '.$wpdb->last_error); }
    return (int)$wpdb->insert_id;
}
foreach (['teacher', 'outside'] as $role) {
    $uid = wp_insert_user(['user_login'=>'fixture_'.$role, 'role'=>'subscriber', 'user_pass'=>wp_generate_password(32)]);
    if (is_wp_error($uid)) { throw new RuntimeException($uid->get_error_message()); }
    $wpdb->replace('user_profiles', ['user_id'=>$uid, 'birth_date'=>'2000-01-01', 'access_status'=>'active']);
    if ($role === 'teacher') {
        $teacher = new WP_User($uid);
        foreach (['oj_access_console','oj_create_classes','oj_manage_own_classes','oj_manage_own_groups','oj_create_groups'] as $cap) { $teacher->add_cap($cap); }
    }
}
$normal = ($argv[1] ?? '') === 'normal';
if ($normal && is_file(WP_PLUGIN_DIR.'/oj-primm/oj-primm.php')) {
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    wp_set_current_user(1);
    $activation = activate_plugin('oj-primm/oj-primm.php');
    if (is_wp_error($activation)) { throw new RuntimeException($activation->get_error_message()); }
    $teacher->add_cap('oj_addon_oj_primm_teach');
    $teacher->add_cap('oj_addon_oj_primm_settings');
    $limited = new WP_User((int)username_exists('fixture_outside'));
    $limited->add_cap('oj_access_console');
    $limited->add_cap('oj_addon_oj_primm_teach');
    $limited->add_cap('oj_manage_own_groups');
    $limited->add_cap('oj_create_groups');
    workbarInsert('learning_groups', ['name'=>'별도 교사 그룹','slug'=>'workbar-independent','description'=>'','owner_user_id'=>$limited->ID]);
}
$student = (int)username_exists('fixture_student');
if (!$student || $teacher->has_cap('manage_options')) { exit(2); }
$cid = workbarInsert('classes', ['name'=>'작업줄 수업', 'slug'=>'workbar-private', 'visibility'=>'private',
    'owner_user_id'=>$teacher->ID, 'description'=>'수업 소개 원문', 'enabled'=>1, 'progress_visibility'=>'private']
    + ($normal ? ['workspace_revision'=>1, 'workspace_sections'=>wp_json_encode([
        ['type'=>'unit','title'=>'합성 첫 차시','items'=>[]],
        ['type'=>'problems','title'=>'합성 문제 활동','items'=>[['problem'=>101]]]])] : []));
workbarInsert('class_enrollments', ['class_id'=>$cid,'user_id'=>$student,'status'=>'active','approved_at'=>'2026-01-01 09:00:00']);
workbarInsert('class_problem_links', ['class_id'=>$cid,'problem_id'=>$normal ? 101 : 701,'sort_order'=>1,'is_visible'=>1,'created_by_user_id'=>$teacher->ID]);
$gid = workbarInsert('learning_groups', ['name'=>'작업줄 그룹','slug'=>'workbar-group','description'=>'그룹 원문','owner_user_id'=>$teacher->ID]);
workbarInsert('group_memberships', ['group_id'=>$gid,'user_id'=>$student,'status'=>'active']);
echo wp_json_encode(['cid'=>$cid,'gid'=>$gid,'version'=>get_bloginfo('version'),'db'=>$wpdb->get_var('SELECT VERSION()')]);
