<?php
// Synthetic users for the loopback workbar acceptance test; never load an existing installation.
$site=realpath((string)getenv('UX_SITE'));
if(PHP_SAPI!=='cli'||!$site||!str_starts_with(basename(dirname($site)),'oj-ux-a-'))exit(2);
$_SERVER+=['HTTP_HOST'=>getenv('UX_HOST'),'REQUEST_URI'=>'/','REQUEST_METHOD'=>'GET'];
require $site.'/wp-load.php';
if(DB_NAME!=='oj_ux_a'||!WP_HTTP_BLOCK_EXTERNAL||realpath($wpdb->get_var('SELECT @@datadir'))!==realpath(dirname($site).'/db'))exit(2);
wp_set_current_user(1);
$receipts=getenv('OCL_RECEIPTS_FIXTURE')==='1';
if(($argv[1]??'')==='activate'){
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    foreach($receipts?['oj-code-lab']:['oj-code-lab','oj-ml-playgrounds'] as $slug)if(is_wp_error(activate_plugin("$slug/$slug.php")))exit(3);
    exit;
}
foreach(['student','teacher'] as $role){
    $id=wp_insert_user(['user_login'=>'workbar_'.$role,'role'=>'subscriber','user_pass'=>wp_generate_password(42)]);if(is_wp_error($id))exit(4);
    $ids[$role]=$id;$u=new WP_User($id);$caps=['oj_code_lab_use','oj_ml_playgrounds_use','oj_ml_playgrounds_submit'];
    if($role==='teacher'){$u->add_cap('oj_access_console');$caps=array_merge($caps,['oj_code_lab_projects','oj_code_lab_review','oj_ml_playgrounds_manage','oj_ml_playgrounds_report','oj_ml_playgrounds_review']);}
    foreach($caps as $cap)$u->add_cap(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress($cap));
    $wpdb->replace('user_profiles',['user_id'=>$id,'birth_date'=>'2000-01-01','access_status'=>'active']);
    $actors[$role]=['name'=>LOGGED_IN_COOKIE,'value'=>rawurlencode(wp_generate_auth_cookie($id,time()+1800,'logged_in'))];
}
$teacher=$ids['teacher'];wp_set_current_user($teacher);
(new WP_User($teacher))->add_cap('oj_manage_own_groups');
if(!$wpdb->insert('learning_groups',['name'=>'Workbar group','slug'=>'workbar-test','description'=>'','owner_user_id'=>$teacher,'enabled'=>1,'evaluation_mode'=>'normal']))exit(5);
$group=(string)$wpdb->insert_id;
if(!$wpdb->insert('group_memberships',['group_id'=>(int)$group,'user_id'=>$ids['student'],'status'=>'active']))exit(6);
$groupId=(int)$group;
$group='group:'.$group;
if ($receipts) {
    $pending=wp_insert_user(['user_login'=>'receipt_pending','display_name'=>'제출 전 학생','role'=>'subscriber','user_pass'=>wp_generate_password(42)]);
    if(is_wp_error($pending))exit(9);
    (new WP_User($pending))->add_cap(\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_code_lab_use'));
    $wpdb->replace('user_profiles',['user_id'=>$pending,'birth_date'=>'2000-01-01','access_status'=>'active']);
    if(!$wpdb->insert('group_memberships',['group_id'=>$groupId,'user_id'=>$pending,'status'=>'active']))exit(9);
    \OjCodeLab\Database\Installer::install();
    $template=\OjCodeLab\Projects\Project_Repository::find_sample('quiz-app-v1');
    $q=new WP_REST_Request('POST');
    foreach(['id'=>$template['id'],'contextType'=>'group','contextId'=>$group,'templateRevision'=>$template['revision']] as $key=>$value)$q->set_param($key,$value);
    $created=\OjCodeLab\Rest\Controllers\Project_Teacher_Controller::assign($q);
    if(is_wp_error($created)){fwrite(STDERR,$created->get_error_code());exit(7);}
    $project=\OjCodeLab\Projects\Project_Repository::find($created->get_data()['id']);
    foreach(['EARLIER_ORIGINAL','UNGRADED_ORIGINAL'] as $i=>$tag){
        $sid=\OjCodeLab\Projects\Submission_Repository::insert($project['internalId'],$ids['student'],$i+1,[['id'=>'cell','type'=>'code','code'=>$tag,'outputs'=>[]]],hash('sha256',$tag),[],[],current_time('mysql',true));
        if(!$sid)exit(8);
        if($i===0)$wpdb->update(\OjCodeLab\Database\Installer::submissions_table(),['score'=>37,'feedback'=>'PRIVATE_FEEDBACK','graded_at'=>current_time('mysql',true)],['id'=>$sid]);
    }
    $actors['receiptProject']=$project['id'];$actors['receiptStudent']=$ids['student'];
    if(!$wpdb->insert('learning_groups',['name'=>'다른 실습반','slug'=>'workbar-second','description'=>'','owner_user_id'=>$teacher,'enabled'=>1,'evaluation_mode'=>'normal']))exit(9);
    $q->set_param('contextId','group:'.$wpdb->insert_id);
    $second=\OjCodeLab\Rest\Controllers\Project_Teacher_Controller::assign($q);
    if(is_wp_error($second))exit(9);
    $actors['archivedProject']=$second->get_data()['id'];$actors['template']=$template['id'];
    $q->set_param('id',$actors['archivedProject']);$q->set_param('archived',true);
    if(is_wp_error(\OjCodeLab\Rest\Controllers\Project_Teacher_Controller::status($q)))exit(9);
    echo json_encode($actors,JSON_THROW_ON_ERROR);return;
}
\OJML\Playgrounds\Database\Installer::install();
$repo=new \OJML\Playgrounds\Database\Repository($wpdb);
$draft=$repo->createAssignment(['title'=>'Workbar learning task','description'=>'','task_type'=>'classification','context_type'=>'group','context_id'=>$group,'context_revision'=>'1','roster_revision'=>'1','policy'=>[],'rubric'=>[],'opens_at'=>null,'due_at'=>null,'max_attempts'=>1,'created_by'=>$teacher,'targets'=>[['type'=>'group','key'=>$group]],'learners'=>[$ids['student']]]);
$repo->publishAssignment($draft['id'],1,$teacher);$actors['assignment']=(int)$draft['id'];
echo json_encode($actors,JSON_THROW_ON_ERROR);
