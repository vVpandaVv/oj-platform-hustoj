<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;

/**
 * Only for a proposed UPDATE; compare server-selected keys, not labels or mutable content.
 * Legacy rows with missing witnesses (e.g. anonymous game scores), and rows without a
 * documented logical key (e.g. arena round players), cannot be overwritten by numeric ID.
 * Inserts and identical rows need no update decision. Parent-keyed records assume the
 * parent is included and checked by the same restore transaction.
 */
final class ArchiveRowIdentity
{
    public static function assertUpdate(string $part, array $columns, array $pk, array $stored, array $live): void
    {
        $fail = static fn () => throw new DomainException('기존 행이 백업과 같은 원본인지 확인할 수 없어 복구를 중단했습니다: ' . $part);
        if (!array_is_list($columns) || !array_is_list($stored) || !array_is_list($live)
            || count($columns) !== count($stored) || count($columns) !== count($live)) {
            $fail();
        }
        $positions = array_flip($columns);
        if (count($positions) !== count($columns)) { $fail(); }

        [$expectedPk, $witnesses] = self::signature($part);
        if ($pk !== $expectedPk) { $fail(); }
        // Seeded CodeLab datasets have no human creator; sample_key distinguishes them.
        if ($part === 'oj-code-lab:oj_code_lab_datasets') {
            if (!isset($positions['sample_key'], $positions['created_by'])) { $fail(); }
            $pos = $positions['sample_key'];
            if ($stored[$pos] !== null || $live[$pos] !== null || $stored[$positions['created_by']] === base64_encode('0')) {
                $witnesses[] = 'sample_key';
            }
        }
        foreach ([...$pk, ...$witnesses] as $field) {
            $pos = $positions[$field] ?? null;
            $encoded = $pos === null ? null : $stored[$pos];
            if (!is_string($encoded) || $encoded !== $live[$pos]) { $fail(); }
            $value = base64_decode($encoded, true);
            if ($value === false || base64_encode($value) !== $encoded || !self::usable($part, $field, $value)) { $fail(); }
        }

        // A legacy activity may lack a request key. A present key must never be replaced or erased.
        if ($part === 'oj-primm:oj_primm_activities' && isset($positions['request_key_hash'])) {
            $pos = $positions['request_key_hash'];
            if ($stored[$pos] !== $live[$pos]) { $fail(); }
        }
    }

    /** These are logical catalog parts, never SQL table names or rules supplied by a file. */
    private static function signature(string $part): array
    {
        return match ($part) {
            'oj-platform:contest_settings' => [['contest_id'], ['owner_user_id', 'created_at']],
            'oj-platform:contest_problem_settings' => [['contest_id', 'problem_id'], ['created_at']],
            'oj-platform:problem_metadata' => [['problem_id'], ['created_at']],
            'oj-platform:problem_topic_links' => [['problem_id', 'topic_key'], ['created_at']],
            'oj-platform:classes', 'oj-platform:learning_groups',
            'teaching-tools:teaching_tools_seating_layouts', 'teaching-tools:teaching_tools_lesson_templates',
            'focus-tracker:focus_tracker_activities' => [['id'], ['owner_user_id', 'created_at']],
            'teaching-tools:teaching_tools_seating_history' => [['id'], ['owner_user_id', 'confirmation_key', 'created_at']],
            'learning-materials:learning_materials' => [['id'], ['uploaded_by_user_id', 'created_at']],
            'learning-materials:learning_material_groups' => [['id'], ['material_id', 'group_id']],
            'readcontents-library:postmeta' => [['meta_id'], ['post_id', 'meta_key']],
            'oj-primm:oj_primm_activities' => [['id'], ['creator_user_id', 'created_at', 'context_type', 'context_id']],
            'oj-primm:oj_primm_attempts' => [['id'], ['activity_id', 'user_id', 'created_at']],
            'oj-primm:oj_primm_events' => [['id'], ['attempt_id', 'user_id', 'event_type', 'created_at']],
            'oj-primm:oj_primm_reports' => [['id'], ['activity_id', 'teacher_id', 'student_id', 'revision', 'saved_at']],
            'oj-ml-playgrounds:oj_ml_assignments' => [['id'], ['created_by', 'created_at']],
            'oj-ml-playgrounds:oj_ml_assignment_targets' => [['id'], ['assignment_id', 'target_type', 'target_key', 'created_at']],
            'oj-ml-playgrounds:oj_ml_assignment_learners' => [['id'], ['assignment_id', 'user_id', 'enrolled_at']],
            'oj-ml-playgrounds:oj_ml_attempts' => [['id'], ['uuid', 'assignment_id', 'user_id', 'created_at']],
            'oj-ml-playgrounds:oj_ml_artifacts' => [['id'], ['uuid', 'attempt_id', 'created_at']],
            'oj-ml-playgrounds:oj_ml_evaluations' => [['id'], ['attempt_id', 'evaluator', 'created_at']],
            'oj-ml-playgrounds:oj_ml_reviews' => [['id'], ['attempt_id', 'reviewer_id', 'version', 'created_at']],
            'oj-ml-playgrounds:oj_ml_learner_reviews' => [['id'], ['assignment_id', 'user_id', 'reviewer_id', 'version', 'created_at']],
            'oj-ml-playgrounds:oj_ml_learner_notes' => [['id'], ['assignment_id', 'user_id', 'created_at']],
            // One report per deployment: id is the parent assignment PK, author_id is the last editor.
            'oj-ml-playgrounds:oj_ml_deployment_reports' => [['id'], []],
            'oj-code-lab:oj_code_lab_projects' => [['id'], ['uuid', 'owner_user_id', 'created_at']],
            'oj-code-lab:oj_code_lab_project_work' => [['id'], ['project_id', 'user_id']],
            'oj-code-lab:oj_code_lab_project_submissions' => [['id'], ['project_id', 'user_id', 'attempt_no', 'submitted_at', 'content_hash']],
            'oj-code-lab:oj_code_lab_notebooks' => [['id'], ['user_id']],
            'oj-code-lab:oj_code_lab_datasets' => [['id'], ['created_by', 'created_at']],
            'oj-code-lab:oj_code_lab_uploads' => [['upload_key'], ['created_at']],
            'focus-tracker:focus_tracker_scores' => [['id'], ['activity_id', 'user_id']],
            'focus-tracker:focus_tracker_daily_statistics' => [['id'], ['user_id', 'scope_key', 'local_day', 'time_zone']],
            'focus-tracker:focus_tracker_teacher_journal' => [['activity_id', 'user_id'], []],
            'oj-essay-interview:oj_essay_assignments' => [['id'], ['teacher_id', 'created_at']],
            'oj-essay-interview:oj_essay_targets' => [['id'], ['assignment_id', 'created_by', 'context_type', 'context_id', 'created_at']],
            'oj-essay-interview:oj_essay_library', 'edu-games:edu_games_typing_evaluations',
            'oj-physical-computing:oj_physical_computing_exercises' => [['id'], ['owner_id', 'created_at']],
            'oj-essay-interview:oj_essay_figures' => [['id'], ['assignment_id', 'kind', 'created_at']],
            'oj-physical-computing:oj_physical_computing_exercise_classes' => [['exercise_id', 'class_id'], []],
            'oj-physical-computing:oj_physical_computing_exercise_groups' => [['exercise_id', 'group_id'], []],
            'oj-physical-computing:oj_physical_computing_projects' => [['exercise_id', 'user_id'], []],
            'oj-physical-computing:oj_physical_computing_attempts' => [['id'], ['exercise_id', 'user_id', 'created_at']],
            'oj-physical-computing:oj_physical_computing_assignments' => [['id'], ['class_id', 'exercise_id', 'owner_id', 'created_at']],
            'oj-physical-computing:oj_physical_computing_lesson_projects',
            'oj-physical-computing:oj_physical_computing_lesson_results' => [['assignment_id', 'user_id'], []],
            'edu-games:edu_games_scores' => [['id'], ['user_id', 'game_slug', 'created_at']],
            'edu-games:edu_games_progress' => [['user_id', 'game_slug', 'record_key'], []],
            'edu-games:edu_games_ai_model_lab_attempts' => [['id'], ['user_id', 'activity_key', 'started_at']],
            'edu-games:edu_games_typing_targets' => [['evaluation_id', 'user_id'], []],
            'edu-games:edu_games_team_members' => [['id'], ['user_id', 'team_id', 'joined_at']],
            'oj-os-lab:oj_os_lab_projects' => [['id'], ['user_id', 'client_id']],
            'oj-code-arena:oj_code_arena_rounds' => [['id'], ['dedupe', 'created_at']],
            'oj-ai-dashboard:oj_ai_assessment_project_worksheets' => [['id'], ['project_id', 'worksheet_id', 'created_at_utc']],
            'oj-ai-dashboard:oj_ai_worksheet_achievement_links' => [['id'], ['worksheet_revision_id', 'standard_public_id', 'alignment_type', 'created_at_utc']],
            'oj-ai-dashboard:oj_ai_question_achievement_links' => [['id'], ['question_id', 'standard_public_id', 'alignment_type', 'created_at_utc']],
            default => match (true) {
                str_ends_with($part, ':options') => [['option_name'], []],
                str_ends_with($part, ':posts') => [['ID'], ['post_type', 'guid', 'post_author', 'post_date_gmt']],
                str_starts_with($part, 'oj-ai-dashboard:oj_ai_') => [['id'], ['public_id', 'created_at_utc']],
                default => [null, []],
            },
        };
    }

    private static function usable(string $part, string $field, string $value): bool
    {
        if ($value === '0' && match ($part) {
            'oj-primm:oj_primm_reports' => in_array($field, ['teacher_id','student_id'], true),
            'focus-tracker:focus_tracker_teacher_journal' => $field === 'user_id',
            'oj-code-lab:oj_code_lab_projects' => $field === 'owner_user_id',
            'oj-code-lab:oj_code_lab_datasets' => $field === 'created_by',
            default => false,
        }) { return true; }
        if (in_array($field, ['created_at', 'created_at_utc', 'post_date_gmt', 'joined_at', 'enrolled_at', 'started_at', 'saved_at', 'submitted_at'], true)) {
            return preg_match('/^([1-9][0-9]{3})-(\d\d)-(\d\d) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?$/D', $value, $date) === 1
                && checkdate((int)$date[2], (int)$date[3], (int)$date[1]);
        }
        return match ($field) {
            'public_id', 'standard_public_id' => preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $value) === 1 && $value !== str_repeat('0', 26),
            'uuid', 'upload_key' => preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $value) === 1,
            'content_hash' => preg_match('/^[a-f0-9]{64}$/D', $value) === 1,
            'dedupe' => preg_match('/^[a-f0-9]{40}$/D', $value) === 1,
            'local_day' => preg_match('/^([1-9][0-9]{3})-(\d\d)-(\d\d)$/D', $value, $day) === 1
                && checkdate((int)$day[2], (int)$day[3], (int)$day[1]),
            'group_id' => $part === 'learning-materials:learning_material_groups' ? trim($value) !== '' : preg_match('/^[1-9][0-9]*$/D', $value) === 1,
            'context_type', 'context_id', 'topic_key', 'option_name', 'post_type', 'guid', 'meta_key', 'target_type',
            'target_key', 'kind', 'sample_key', 'scope_key', 'time_zone', 'client_id', 'event_type', 'evaluator',
            'confirmation_key', 'game_slug', 'record_key', 'activity_key', 'alignment_type' => trim($value) !== '',
            default => preg_match('/^[1-9][0-9]*$/D', $value) === 1,
        };
    }
}
