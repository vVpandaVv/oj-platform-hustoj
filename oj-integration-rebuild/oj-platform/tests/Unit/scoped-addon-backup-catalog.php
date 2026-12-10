<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ScopedAddonBackupCatalog;

if (PHP_SAPI!=='cli') { exit; }
require dirname(__DIR__,2).'/modules/Migration/Infrastructure/WordPress/ScopedAddonBackupCatalog.php';
$checks=0;
$check=static function (bool $ok,string $label) use (&$checks): void { if (!$ok) { throw new RuntimeException($label); } ++$checks; };
$deny=static function (Closure $run,string $label) use ($check): void {
    try { $run(); } catch (DomainException) { $check(true,$label); return; }
    throw new RuntimeException('Expected rejection: '.$label);
};
$prefix='wp_test_'; $schema=[];
$declare=static function (string $name,string $fields,bool $absolute=false) use (&$schema,$prefix): void { $schema[($absolute?'':$prefix).$name]=explode(' ',$fields); };
$declare('edu_games_scores','id user_id game_slug score');
$declare('edu_games_progress','user_id game_slug record_key best_value');
$declare('edu_games_ai_model_lab_attempts','id user_id activity_key total_score');
$declare('edu_games_teams','id created_by name invite_code'); $declare('edu_games_team_members','id team_id user_id');
$declare('edu_games_typing_evaluations','id owner_id title config_json'); $declare('edu_games_typing_targets','evaluation_id user_id groups_json');
$declare('edu_games_typing_runs','id evaluation_id user_id token last_request state_json metrics_json effective_cpm input_accuracy status participation_reservation');
$declare('edu_games_typing_seeds','run_id samples_json'); $declare('edu_games_typing_batches','run_id revision request_id events_json');
$declare('edu_games_typing_reviews','evaluation_id user_id feedback note score_json');
$declare('focus_tracker_activities','id owner_user_id context_type context_id'); $declare('focus_tracker_scores','id activity_id user_id score_total');
$declare('focus_tracker_teacher_journal','activity_id user_id document'); $declare('focus_tracker_daily_statistics','id user_id scope_type scope_id metrics_json');
$declare('learning_materials','id uploaded_by_user_id storage_filename file_size source_url'); $declare('learning_material_groups','id material_id group_id');
$declare('oj_code_arena_sessions','id owner_id context_type context_id settings'); $declare('oj_code_arena_problems','id created_by code');
$declare('oj_code_arena_rounds','id session_id result dedupe'); $declare('oj_code_arena_round_players','id round_id user_id score');
$declare('oj_code_lab_projects','id owner_user_id context_type context_id teacher_report state');
$declare('oj_code_lab_project_work','id project_id user_id cells state'); $declare('oj_code_lab_project_submissions','id project_id user_id snapshot feedback');
$declare('oj_code_lab_notebooks','id user_id cells'); $declare('oj_code_lab_datasets','id created_by upload_key source_url'); $declare('oj_code_lab_uploads','upload_key content');
$declare('oj_essay_assignments','id teacher_id rubric'); $declare('oj_essay_targets','id assignment_id context_type context_id created_by');
$declare('oj_essay_sessions','id assignment_id student_id target_id transcript teacher_grade note_record lease_token lease_until status participation_reservation_id');
$declare('oj_essay_events','id session_id event_name'); $declare('oj_essay_help','id session_id request_key question reply lease_token lease_until');
$declare('oj_essay_figures','id assignment_id data'); $declare('oj_essay_library','id owner_id payload');
$declare('oj_os_lab_projects','id user_id project_json'); $declare('oj_network_lab_projects','id user_id project_json');
$declare('oj_primm_activities','id creator_user_id context_type context_id data_json request_key_hash');
$declare('oj_primm_attempts','id activity_id user_id state_json last_request_hash'); $declare('oj_primm_events','id attempt_id user_id payload_json'); $declare('oj_primm_reports','id activity_id body');
$declare('oj_physical_computing_exercises','id owner_id data_json'); $declare('oj_physical_computing_exercise_classes','exercise_id class_id'); $declare('oj_physical_computing_exercise_groups','exercise_id group_id');
$declare('oj_physical_computing_assignments','id class_id exercise_id owner_id'); $declare('oj_physical_computing_projects','exercise_id user_id data_json');
$declare('oj_physical_computing_attempts','id exercise_id assignment_id user_id result_json'); $declare('oj_physical_computing_lesson_projects','assignment_id user_id data_json'); $declare('oj_physical_computing_lesson_results','assignment_id user_id result_score');
$declare('oj_physical_computing_pc_records','id kind teacher_id owner_id parent_id class_id group_id data_json token state');
$declare('teaching_tools_sessions','id owner_user_id context_type context_id state status join_code'); $declare('teaching_tools_session_participants','id session_id user_id data participation_reservation');
$declare('teaching_tools_session_hosts','id session_id user_id role');
foreach (['teaching_tools_seating_layouts','teaching_tools_seating_history','teaching_tools_lesson_templates'] as $table) { $declare($table,'id owner_user_id'); }
$declare('posts','ID post_author post_parent post_type post_status post_password post_content post_excerpt'); $declare('postmeta','meta_id post_id meta_key meta_value');
foreach ([
    'oj_ml_assignments'=>'id created_by context_type context_id policy_json',
    'oj_ml_assignment_targets'=>'id assignment_id', 'oj_ml_assignment_learners'=>'id assignment_id user_id',
    'oj_ml_attempts'=>'id assignment_id user_id idempotency_key progress_json status',
    'oj_ml_artifacts'=>'id attempt_id storage_key sha256 bytes', 'oj_ml_evaluations'=>'id attempt_id findings_json',
    'oj_ml_reviews'=>'id attempt_id feedback', 'oj_ml_learner_reviews'=>'id assignment_id user_id feedback',
    'oj_ml_learner_notes'=>'id assignment_id user_id note_text', 'oj_ml_deployment_reports'=>'id observation',
] as $table=>$fields) { $declare($table,$fields,true); }
$registered=array_keys(require dirname(__DIR__,2).'/config/backup-addons.php');
$base=['actor'=>15,'classes'=>[101],'groups'=>[301],'schoolKeys'=>[1],'sharedItems'=>[
    'learning-materials'=>['material'=>[701]], 'oj-code-arena'=>['bank_problem'=>[710]],
    'oj-code-lab'=>['dataset'=>[720],'template'=>[721]], 'oj-essay-interview'=>['library_item'=>[730]],
    'readcontents-library'=>['topic'=>[801]], 'oj-logic-lab'=>['design'=>[820]],
]];
$global=ScopedAddonBackupCatalog::plan($prefix,['mode'=>'global']+$base,$registered,$schema);
$own=ScopedAddonBackupCatalog::plan($prefix,['mode'=>'own']+$base,$registered,$schema);
$school=ScopedAddonBackupCatalog::plan($prefix,['mode'=>'school']+$base,$registered,$schema);
$check(count($global['tables'])>=60,'Every registered persisted add-on maps to data or explicit exclusion');
$check(count($global['files'])===5,'Materials, ML, whiteboard and reading attachments declare bounded getters');
$check(count(array_filter($global['metadata']['exclusions'],static fn($x)=>$x['addon']==='oj-ai-dashboard'))===1,'AI explicitly delegated');
$check(isset($global['tables']['edu-games:edu_games_typing_runs'],$global['tables']['edu-games:edu_games_typing_reviews'],
    $global['tables']['oj-essay-interview:oj_essay_sessions'],$global['tables']['oj-physical-computing:oj_physical_computing_pc_records']), 'Previously missing metrics, feedback, dialogues and physical assessments included');
foreach ($global['tables'] as $scope) {
    $check(substr_count($scope['where'],'?')===count($scope['params']),'Parameter count '.$scope['part']);
    $check(!array_intersect(['token','lease_token','join_code','invite_code','source_url','idempotency_key'],$scope['projection']),'Secrets excluded before SELECT '.$scope['part']);
    $check($scope['restore_requires_parent_and_row_authority']===true,'Restore never trusts exported scope '.$scope['part']);
}
foreach ($school['tables'] as $scope) { $check(!str_contains($scope['where'],'homeSchool') && !str_contains($scope['where'],'usermeta'),'No author school inference '.$scope['part']); }
$db=new PDO('sqlite::memory:'); $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('JSON_TYPE',static function (string $text): string { $v=json_decode($text); return is_object($v)?'OBJECT':(is_array($v)?'ARRAY':'NULL'); },1);
$db->sqliteCreateFunction('JSON_CONTAINS_PATH',static function (string $text,string $mode,string $path): int { $o=json_decode($text); return is_object($o) && preg_match('/^\$\."([^\"]+)"$/D',$path,$m) && property_exists($o,$m[1])?1:0; },3);
foreach ($schema as $name=>$columns) { $db->exec('CREATE TABLE `'.$name.'` ('.implode(',',array_map(static fn($c)=>'`'.$c.'`', $columns)).')'); }
$insert=static function (string $table,array $row) use ($db,$prefix): void {
    $table=str_starts_with($table,'oj_ml_')?$table:$prefix.$table;
    $sql='INSERT INTO `'.$table.'` ('.implode(',',array_map(static fn($c)=>'`'.$c.'`',array_keys($row))).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')';
    $db->prepare($sql)->execute(array_values($row));
};
$selected=static function (array $plan,string $key,string $column='id') use ($db): array {
    $s=$plan['tables'][$key]; $statement=$db->prepare('SELECT `'.$column.'` FROM `'.$s['table'].'` WHERE '.$s['where'].' ORDER BY `'.$column.'`'); $statement->execute($s['params']);
    return array_map('strval',$statement->fetchAll(PDO::FETCH_COLUMN));
};
// Same teacher, two schools; unrelated personal rows must not follow the teacher's current school.
foreach ([[1,15,'group','group:999'],[2,66,'group','group:301'],[3,15,'group','group:999'],[4,66,'class','class:101']] as [$id,$owner,$type,$context]) {
    $insert('oj_code_lab_projects',['id'=>$id,'owner_user_id'=>$owner,'context_type'=>$type,'context_id'=>$context,'state'=>'draft']);
    $insert('oj_code_lab_project_submissions',['id'=>$id,'project_id'=>$id,'user_id'=>900+$id,'snapshot'=>'{}','feedback'=>'teacher feedback']);
}
$check($selected($own,'oj-code-lab:oj_code_lab_projects')===['1','2','3','4'],'Own author and managed class roots');
$check($selected($school,'oj-code-lab:oj_code_lab_projects')===['2','4'],'School context excludes author other-school records');
$check($selected($school,'oj-code-lab:oj_code_lab_project_submissions')===['2','4'],'Student submissions follow selected project roots');
foreach ([[1,15],[2,66]] as [$id,$owner]) { $insert('oj_essay_assignments',['id'=>$id,'teacher_id'=>$owner,'rubric'=>'[]']); }
foreach ([[11,1,'group:301'],[12,1,'group:999'],[21,2,'group:301'],[22,2,'group:999']] as [$id,$assignment,$group]) { $insert('oj_essay_targets',['id'=>$id,'assignment_id'=>$assignment,'context_type'=>'group','context_id'=>$group]); }
foreach ([[1,1,11],[2,1,12],[3,2,21],[4,2,22],[5,1,null],[6,2,null],[7,2,11]] as [$id,$assignment,$target]) {
    $insert('oj_essay_sessions',['id'=>$id,'assignment_id'=>$assignment,'target_id'=>$target,'student_id'=>900+$id,'transcript'=>'[]','lease_token'=>'SECRET','status'=>'processing']);
    $insert('oj_essay_events',['id'=>$id,'session_id'=>$id,'event_name'=>'hidden']);
}
$check($selected($school,'oj-essay-interview:oj_essay_targets')===['11','21'],'School sees only own target contexts in multi-school assessment');
$check($selected($school,'oj-essay-interview:oj_essay_sessions')===['1','3'],'School excludes other-school, legacy-unbound and mismatched-target transcript');
$check($selected($own,'oj-essay-interview:oj_essay_sessions')===['1','2','3','5'],'Teacher owns full authored assessment plus managed target only');
$check($selected($school,'oj-essay-interview:oj_essay_events')===['1','3'],'Dialogue events remain scoped');
foreach ([[1,15],[2,66]] as [$id,$owner]) { $insert('edu_games_typing_evaluations',['id'=>$id,'owner_id'=>$owner]); }
foreach ([[1,901,'{"group:301":"우리반"}'],[1,902,'{"group:999":"다른학교"}'],[2,903,'{"group:301":"우리반"}'],[2,904,'["우리반"]']] as [$evaluation,$student,$groups]) {
    $insert('edu_games_typing_targets',['evaluation_id'=>$evaluation,'user_id'=>$student,'groups_json'=>$groups]);
    $insert('edu_games_typing_runs',['id'=>$student,'evaluation_id'=>$evaluation,'user_id'=>$student,'token'=>'SECRET','effective_cpm'=>201,'input_accuracy'=>98.5,'state_json'=>'{}','status'=>'running']);
    $insert('edu_games_typing_reviews',['evaluation_id'=>$evaluation,'user_id'=>$student,'feedback'=>'feedback']);
}
$check($selected($school,'edu-games:edu_games_typing_runs')===['901','903'],'Typing metrics constrained by recorded group IDs');
$check($selected($own,'edu-games:edu_games_typing_runs')===['901','902','903'],'Own teacher keeps own whole typing roster');
$check($selected($school,'edu-games:edu_games_typing_reviews','user_id')===['901','903'],'Typing feedback shares result scope');
foreach ([[701,66],[702,15],[703,15]] as [$id,$owner]) { $insert('learning_materials',['id'=>$id,'uploaded_by_user_id'=>$owner,'storage_filename'=>'safe.pdf']); }
$insert('learning_material_groups',['id'=>1,'material_id'=>702,'group_id'=>'group:301']);
$check($selected($school,'learning-materials:learning_materials')===['701','702'],'School fixed shares and group-bound materials only');
$check($selected($own,'learning-materials:learning_materials')===['701','702','703'],'Own materials and authorized shared roots');
foreach ([[801,0,'rcis_content_node',66],[802,801,'rcis_content_node',66],[803,802,'rcis_content_node',66],[804,803,'rcis_content_node',66],[805,0,'rcis_content_node',15],[806,801,'post',66]] as [$id,$parent,$type,$author]) {
    $insert('posts',['ID'=>$id,'post_parent'=>$parent,'post_type'=>$type,'post_author'=>$author,'post_status'=>'publish','post_password'=>'','post_content'=>'{}','post_excerpt'=>'']);
}
$check($selected($school,'readcontents-library:posts','ID')===['801','802','803','804'],'Reading hierarchy stays within selected topic and registered types');
foreach ([[1,'deployment',66,301,0],[2,'submission',66,301,1],[3,'submission',66,999,1],[4,'participation',66,301,1],[5,'sheet',66,0,0]] as [$id,$kind,$teacher,$group,$parent]) {
    if ($id===1) { $parent=5; }
    $insert('oj_physical_computing_pc_records',['id'=>$id,'kind'=>$kind,'teacher_id'=>$teacher,'owner_id'=>901,'parent_id'=>$parent,'class_id'=>0,'group_id'=>$group,'data_json'=>'{}','state'=>'draft','token'=>'SECRET']);
}
$check($selected($school,'oj-physical-computing:oj_physical_computing_pc_records')===['1','2','5'],'Physical scoped rows plus original sheet; no foreign child or live participation');
$insert('oj_code_lab_projects',['id'=>5,'owner_user_id'=>66,'context_type'=>'group','context_id'=>'301','state'=>'draft']);
$check($selected($school,'oj-code-lab:oj_code_lab_projects')===['2','4'],'Unsupported bare context ID never claims a canonical platform group');
foreach ([[1,'group:301'],[2,'301'],[3,'group:999']] as [$id,$contextId]) { $insert('focus_tracker_activities',['id'=>$id,'owner_user_id'=>66,'context_type'=>'group','context_id'=>$contextId]); }
$check($selected($school,'focus-tracker:focus_tracker_activities')===['1','2'],'Focus source explicitly supports prefixed and bare legacy contexts');
$scope=$global['tables']['edu-games:edu_games_typing_runs'];
$row=array_fill_keys($scope['projection'],null); $row=array_replace($row,['id'=>1,'evaluation_id'=>1,'user_id'=>901,'state_json'=>'{"token":"HIDDEN","nested":{"apiKey":"HIDDEN","code":"print(1)"},"empty":{}}','effective_cpm'=>201,'input_accuracy'=>98.5,'status'=>'running']);
$safe=ScopedAddonBackupCatalog::sanitizeRow($scope,$row);
$check($safe['effective_cpm']===201 && $safe['input_accuracy']===98.5,'Original typing measurements preserved');
$check(!str_contains($safe['state_json'],'HIDDEN') && str_contains($safe['state_json'],'print(1)') && str_contains($safe['state_json'],'"empty":{}'),'Nested credentials removed, student code and JSON shape preserved');
$check(str_starts_with($safe['token'],'!backup-') && strlen($safe['token'])===64 && $safe['participation_reservation']===null && $safe['status']==='interrupted','Runtime tokens cannot resume');
$other=ScopedAddonBackupCatalog::sanitizeRow($scope,array_replace($row,['id'=>2])); $check($safe['token']!==$other['token'],'Unique run-token column remains unique');
$deny(fn()=>ScopedAddonBackupCatalog::sanitizeRow($scope,$row+['token'=>'SECRET']),'Secret columns may not enter sanitizer');
$project=$global['tables']['oj-code-lab:oj_code_lab_project_work'];
$plain=array_fill_keys($project['projection'],null); $plain['state']='draft';
$check(ScopedAddonBackupCatalog::sanitizeRow($project,$plain)['state']==='draft','Plain status is not mistaken for JSON');
$meta=$global['tables']['readcontents-library:postmeta']; $plain=array_fill_keys($meta['projection'],null);
$plain['meta_value']=serialize(['nodes'=>[['src'=>'https://fixture.invalid/x?token=SECRET&file=keep']], 'apiKey'=>'SECRET']);
$clean=ScopedAddonBackupCatalog::sanitizeRow($meta,$plain);
$check(!str_contains($clean['meta_value'],'SECRET') && str_contains($clean['meta_value'],'file=keep'),'Real serialized WordPress document removes nested credentials');
$room=$global['tables']['teaching-tools:teaching_tools_sessions']; $plain=array_fill_keys($room['projection'],null); $plain['id']=31;
$plain['state']='{"url":"/?action=teaching_tools_whiteboard_image&code=SECRET&file=image.png"}';
$clean=ScopedAddonBackupCatalog::sanitizeRow($room,$plain);
$check(!str_contains($clean['state'],'SECRET') && str_contains($clean['state'],'file=image.png'),'Whiteboard URL join code removed while preserving file reference');
$alias=ScopedAddonBackupCatalog::plan($prefix,['mode'=>'own','actorId'=>15,'classIds'=>[101],'groupIds'=>[301],'schoolKeys'=>[1]],['oj-code-lab'],$schema);
$check($selected($alias,'oj-code-lab:oj_code_lab_projects')===['1','2','3','4'],'Canonical platform root aliases accepted');
$missing=ScopedAddonBackupCatalog::plan($prefix,['mode'=>'global']+$base,['oj-essay-interview'],[]);
$check(!$missing['tables'] && $missing['metadata']['partial'] && count($missing['metadata']['exclusions'])>=7,'Missing tables never claim complete backup');
$withoutSchool=ScopedAddonBackupCatalog::plan($prefix,['mode'=>'school','actor'=>15,'schoolKeys'=>[1]],['oj-code-lab'],$schema);
$check($selected($withoutSchool,'oj-code-lab:oj_code_lab_projects')===[],'School membership never inferred from teacher actor');
foreach ([
    ['mode'=>'school','actor'=>15], ['mode'=>'global','global'=>false,'actor'=>15], ['mode'=>'own','actor'=>0],
    ['actor'=>15,'groups'=>["301') OR 1=1 --"]], ['actor'=>15,'sharedItems'=>['oj-code-lab'=>['template'=>['1 OR 1=1']]]],
    ['actor'=>15,'actorId'=>16], ['actor'=>15,'arbitraryTable'=>'wp_users'],
] as $invalid) { $deny(fn()=>ScopedAddonBackupCatalog::plan($prefix,$invalid,['oj-code-lab'],$schema),'Invalid authority roots'); }
$deny(fn()=>ScopedAddonBackupCatalog::plan('wp`; DROP TABLE users;', $base,['oj-code-lab'],$schema),'SQL identifier injection');
$deny(fn()=>ScopedAddonBackupCatalog::plan($prefix,$base,['oj-code-lab','oj-code-lab'],$schema),'Duplicate registered addon');
$deny(fn()=>ScopedAddonBackupCatalog::plan($prefix,$base,['unknown'],$schema),'Unknown addon');
echo 'Scoped add-on backup catalog: '.$checks." checks passed.\n";
