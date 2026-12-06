<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ArchiveRowIdentity;

if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__, 2) . '/modules/Migration/Infrastructure/WordPress/ArchiveRowIdentity.php';

$checks = 0;
$check = static function (bool $allow, string $case, string $part, array $pk, array $original, array $changes) use (&$checks): void {
    $encode = static fn (array $row): array => array_values(array_map(
        static fn ($v) => $v === null ? null : base64_encode((string)$v), $row));
    try {
        ArchiveRowIdentity::assertUpdate($part, array_keys($original), $pk, $encode($original), $encode(array_replace($original, $changes)));
        $passed = true;
    } catch (DomainException $error) {
        if (!str_contains($error->getMessage(), $part) || str_contains($error->getMessage(), 'private-title')) {
            throw new RuntimeException('Report the scope but not row values: ' . $case);
        }
        $passed = false;
    }
    if ($passed !== $allow) { throw new RuntimeException('Incorrect identity decision: ' . $case); }
    ++$checks;
};

$activity = 'oj-primm:oj_primm_activities';
$id = ['id'];
$primm = ['id'=>7, 'title'=>'private-title', 'created_at'=>'2026-01-22 10:20:30', 'creator_user_id'=>15,
    'context_type'=>'group', 'context_id'=>'3', 'request_key_hash'=>null, 'revision'=>1, 'updated_at'=>'2026-01-22 10:20:30'];
$check(true, 'ordinary activity edit', $activity, $id, $primm, ['title'=>'new title','revision'=>3,'updated_at'=>'2026-04-10 11:20:30']);
$check(false, 'same id and creation time but different teacher', $activity, $id, $primm, ['creator_user_id'=>16]);
$check(false, 'same id and teacher but different creation time', $activity, $id, $primm, ['created_at'=>'2026-01-23 10:20:30']);
$check(false, 'both teacher and creation date differ', $activity, $id, $primm, ['creator_user_id'=>16, 'created_at'=>'2026-01-23 10:20:30']);
$check(false, 'same teacher and date but different group', $activity, $id, $primm, ['context_id'=>'4']);
$check(false, 'request identity cannot be introduced or replaced', $activity, $id, $primm, ['request_key_hash'=>str_repeat('a',64)]);
$check(false, 'same signature but different PK', $activity, $id, $primm, ['id'=>8]);
foreach ([null, '', '0000-00-00 00:00:00', '2026-02-30 12:00:00'] as $bad) {
    $check(false, 'no usable creation time', $activity, $id, array_replace($primm,['created_at'=>$bad]), ['title'=>'new']);
}
$check(false, 'projected legacy row has no creator', $activity, $id, array_diff_key($primm,['creator_user_id'=>1]), ['title'=>'new']);
$check(false, 'column names alone do not establish a legacy identity', 'other:legacy', $id, $primm, ['title'=>'new']);

$option = ['option_name'=>'oj_primm_class_settings','option_value'=>'before'];
$check(true, 'allowlisted options use the natural key', 'oj-primm:options', ['option_name'], $option, ['option_value'=>'after']);
$check(false, 'different option', 'oj-primm:options', ['option_name'], $option, ['option_name'=>'another_setting']);
$check(false, 'unknown settings table cannot claim options exception', 'other:settings', ['option_name'], $option, ['option_value'=>'after']);
$check(false, 'surrogate option id is not an option name', 'oj-primm:options', ['option_id'], ['option_id'=>1]+$option, ['option_value'=>'after']);
$settings = ['contest_id'=>3, 'problem_id'=>2, 'created_at'=>'2026-01-10 09:10:11', 'sort_order'=>1];
$check(true, 'known composite settings key', 'oj-platform:contest_problem_settings', ['contest_id','problem_id'], $settings, ['sort_order'=>8]);
$check(false, 'all composite key components must match', 'oj-platform:contest_problem_settings', ['contest_id','problem_id'], $settings, ['problem_id'=>8]);

$wp = ['ID'=>2, 'post_author'=>1, 'post_type'=>'oj_lab_design', 'guid'=>'https://example.test/?p=2',
    'post_date_gmt'=>'2026-01-10 01:10:11', 'post_title'=>'old'];
$check(true, 'WordPress design retitled', 'oj-concept-lab:posts', ['ID'], $wp, ['post_title'=>'new']);
$check(false, 'recycled WordPress ID and URL', 'oj-concept-lab:posts', ['ID'], $wp, ['post_author'=>12]);
$material = ['id'=>2,'created_at'=>'2026-01-10 09:10:11','uploaded_by_user_id'=>43,'title'=>'old'];
$check(true, 'projected material needs no private URL', 'learning-materials:learning_materials', $id, $material, ['title'=>'new']);
$ai = ['id'=>11,'public_id'=>'01ARZ3NDEKTSV4RRFFQ69G5FAV','created_at_utc'=>'2026-02-10 09:10:11','title'=>'old'];
$check(true, 'same public identity', 'oj-ai-dashboard:oj_ai_worksheets', $id, $ai, ['title'=>'new']);
$check(false, 'different public identity at same id/time', 'oj-ai-dashboard:oj_ai_worksheets', $id, $ai, ['public_id'=>'01ARZ3NDEKTSV4RRFFQ69G5FAW']);
$check(false, 'empty public identity cannot fall back to timestamp', 'oj-ai-dashboard:oj_ai_worksheets', $id,
    array_replace($ai,['public_id'=>null]), ['title'=>'new']);
$check(false, 'missing identity policy even with public-looking id', 'unknown:items', $id, $ai, ['title'=>'new']);

$attempt = ['id'=>13, 'uuid'=>'f81d4fae-7dec-41d0-a765-00a0c91e6bf6', 'assignment_id'=>4, 'user_id'=>27,
    'created_at'=>'2026-01-10 09:10:11', 'progress_json'=>'{}'];
$check(true, 'matching attempt UUID', 'oj-ml-playgrounds:oj_ml_attempts', $id, $attempt, ['progress_json'=>'{"step":3}']);
$check(false, 'attempt UUID replaced', 'oj-ml-playgrounds:oj_ml_attempts', $id, $attempt, ['uuid'=>'1722876b-a4e6-496a-bc52-38daebb5dce3']);
try {
    ArchiveRowIdentity::assertUpdate('oj-primm:options', ['option_name','option_value'], ['option_name'],
        ['%%%=',base64_encode('old')], ['%%%=',base64_encode('new')]);
    throw new RuntimeException('Invalid archive encoding is not identity evidence.');
} catch (DomainException) { ++$checks; }

$date = '2026-11-28 11:00:00';
$uuid = '1722876b-a4e6-496a-bc52-38daebb5dce3';
$cases = [
    ['readcontents-library:postmeta', ['meta_id'], ['meta_id'=>98,'post_id'=>53,'meta_key'=>'_rcis_lesson_document','meta_value'=>'lesson'],
        ['meta_value'=>'revision'], ['post_id'=>54], ['meta_key'=>'_rcis_metadata'], ['meta_id'=>99]],
    ['oj-ml-playgrounds:oj_ml_learner_reviews', $id, ['id'=>7,'assignment_id'=>90,'user_id'=>12,'version'=>2,'reviewer_id'=>11,'created_at'=>$date,'feedback'=>'draft'],
        ['feedback'=>'final'], ['user_id'=>13], ['version'=>3]],
    ['oj-ml-playgrounds:oj_ml_learner_notes', $id, ['id'=>7,'assignment_id'=>90,'user_id'=>12,'created_at'=>$date,'note_text'=>'draft','author_id'=>2],
        ['note_text'=>'final','author_id'=>11], ['assignment_id'=>91], ['user_id'=>10]],
    ['oj-ml-playgrounds:oj_ml_deployment_reports', $id, ['id'=>90,'author_id'=>1,'version'=>2,'observation'=>'old'],
        ['author_id'=>8,'version'=>3,'observation'=>'new'], ['id'=>91]],
    ['oj-code-lab:oj_code_lab_projects', $id, ['id'=>3,'uuid'=>$uuid,'owner_user_id'=>0,'created_at'=>$date,'teacher_report'=>'old'],
        ['teacher_report'=>'new'], ['owner_user_id'=>4], ['uuid'=>null]],
    ['oj-code-lab:oj_code_lab_project_work', $id, ['id'=>5,'project_id'=>3,'user_id'=>12,'cells'=>'[]'],
        ['cells'=>'[1]'], ['project_id'=>4], ['user_id'=>13]],
    ['oj-code-lab:oj_code_lab_project_submissions', $id, ['id'=>8,'project_id'=>3,'user_id'=>12,'attempt_no'=>2,'submitted_at'=>$date,'content_hash'=>str_repeat('a',64),'feedback'=>'old'],
        ['feedback'=>'new'], ['attempt_no'=>1], ['user_id'=>13], ['content_hash'=>str_repeat('b',64)]],
    ['oj-code-lab:oj_code_lab_notebooks', $id, ['id'=>8,'user_id'=>12,'cells'=>'[]'], ['cells'=>'[1]'], ['user_id'=>13]],
    ['oj-code-lab:oj_code_lab_uploads', ['upload_key'], ['upload_key'=>$uuid,'created_at'=>$date,'content'=>"bin\x00"],
        ['content'=>"bin\xff"], ['upload_key'=>'invalid'], ['created_at'=>'2026-11-28 11:01:00']],
    ['oj-code-lab:oj_code_lab_datasets', $id, ['id'=>3,'created_by'=>0,'created_at'=>$date,'sample_key'=>'penguins','label'=>'sample'],
        ['label'=>'renamed'], ['sample_key'=>'iris'], ['sample_key'=>null]],
    ['focus-tracker:focus_tracker_teacher_journal', ['activity_id','user_id'], ['activity_id'=>8,'user_id'=>0,'document'=>'old'],
        ['document'=>'new'], ['user_id'=>13], ['activity_id'=>9]],
    ['oj-primm:oj_primm_reports', $id, ['id'=>3,'activity_id'=>8,'teacher_id'=>0,'student_id'=>0,'revision'=>1,'saved_at'=>$date,'body'=>'old'],
        ['body'=>'new'], ['student_id'=>12], ['teacher_id'=>11], ['revision'=>2]],
    ['oj-essay-interview:oj_essay_targets', $id, ['id'=>3,'created_by'=>11,'assignment_id'=>85,'context_type'=>'group','context_id'=>'3','created_at'=>$date,'report_body'=>'old'],
        ['report_body'=>'new'], ['context_id'=>'4']],
    ['oj-physical-computing:oj_physical_computing_projects', ['exercise_id','user_id'], ['exercise_id'=>9,'user_id'=>12,'data_json'=>'{}'],
        ['data_json'=>'{"code":3}'], ['user_id'=>13]],
    ['edu-games:edu_games_progress', ['user_id','game_slug','record_key'], ['user_id'=>12,'game_slug'=>'typing','record_key'=>'best','best_value'=>8],
        ['best_value'=>10], ['user_id'=>13], ['record_key'=>'other']],
    ['teaching-tools:teaching_tools_lesson_templates', $id, ['id'=>12,'owner_user_id'=>4,'created_at'=>$date,'steps'=>'before'],
        ['steps'=>'after'], ['owner_user_id'=>3]],
    ['oj-os-lab:oj_os_lab_projects', $id, ['id'=>2,'user_id'=>3,'client_id'=>'client-a','title'=>'old'],
        ['title'=>'new'], ['client_id'=>'client-b']],
];
foreach ($cases as $case) {
    [$part,$key,$row,$edit] = $case;
    $check(true, $part . ' ordinary edit', $part, $key, $row, $edit);
    foreach (array_slice($case,4) as $collision) {
        $check(false, $part . ' changed ' . array_key_first($collision), $part, $key, $row, $collision);
    }
}
$check(false, 'anonymous score lacks stable learner', 'edu-games:edu_games_scores', $id,
    ['id'=>2,'user_id'=>0,'game_slug'=>'typing','created_at'=>$date,'score'=>20], ['score'=>21]);
$check(false, 'seeded dataset missing sample identity', 'oj-code-lab:oj_code_lab_datasets', $id,
    ['id'=>2,'created_by'=>0,'created_at'=>$date,'sample_key'=>null,'label'=>'old'], ['label'=>'new']);
$check(true, 'teacher-created dataset has no sample key', 'oj-code-lab:oj_code_lab_datasets', $id,
    ['id'=>2,'created_by'=>18,'created_at'=>$date,'sample_key'=>null,'label'=>'old'], ['label'=>'new']);
$check(false, 'unrecognized postmeta scope', 'unknown:postmeta', ['meta_id'],
    ['meta_id'=>98,'post_id'=>53,'meta_key'=>'_rcis_lesson_document','meta_value'=>'lesson'], ['meta_value'=>'new']);

echo "Archive row identity: $checks checks passed.\n";
