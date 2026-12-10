<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
use DomainException;

final class AiManagerTaskMap
{
    // Kept for one-time import of legacy settings, not new task authorization.
    public const TASKS = ['code_feedback', 'worksheet_review', 'grading', 'feedback', 'special_note', 'chatbot'];
    public const DEFAULTS = [
        'submission_feedback' => 'code_feedback',
        'feedback_prompt_validation' => 'code_feedback',
        'learning_chat' => 'chatbot',
        'addon.oj_ai_dashboard.worksheet_quality_assessment' => 'worksheet_review',
        'addon.oj_ai_dashboard.student_submission_assessment:score' => 'grading',
        'addon.oj_ai_dashboard.student_submission_assessment:feedback_draft' => 'feedback',
        'addon.oj_ai_dashboard.student_submission_assessment:special_note_draft' => 'special_note',
        'addon.oj_ai_dashboard.ml_submission_assessment' => 'grading',
        'addon.oj_ai_dashboard.external_submission_assessment' => 'grading',
        'addon.oj_ml_playgrounds.student_feedback' => 'feedback',
        'addon.oj_ml_playgrounds.student_note' => 'special_note',
    ];

    public static function key(AiTaskRequest $request): string
    {
        if ($request->taskType() === 'addon.oj_essay_interview.interview') {
            $operation = $request->input()['mode'] ?? (($request->input()['probe'] ?? null) === 'addon-task-connectivity-check' ? 'probe' : null);
            if (!is_string($operation) || !isset(AiManagerTaskCatalog::INTERVIEW_OPERATIONS[$operation])) {
                throw new DomainException('AI Manager 논술 문답의 세부 작업이 등록되지 않았습니다.');
            }
            return $request->taskType() . ':' . $operation;
        }
        if ($request->taskType() === 'addon.oj_ai_dashboard.student_submission_assessment') {
            $operation = $request->input()['operation'] ?? null;
            if (!in_array($operation, ['score', 'feedback_draft', 'special_note_draft'], true)) {
                throw new DomainException('AI Manager 평가 업무의 세부 작업을 확인하세요.');
            }
            return $request->taskType() . ':' . $operation;
        }
        return $request->taskType();
    }

    public static function resolve(AiTaskRequest $request, array $map): string
    {
        $key = self::key($request);
        $task = $map[$key] ?? self::DEFAULTS[$key] ?? '';
        if (!in_array($task, self::TASKS, true)) {
            throw new DomainException('AI Manager 업무 매핑이 없습니다: ' . $key);
        }
        return $task;
    }
}
