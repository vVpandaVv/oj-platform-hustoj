<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Application;

use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
use DomainException;

/** Identity comes from accepted OJ manifests, never from model text. */
final class AiManagerTaskCatalog
{
    public const CATEGORIES = [
        'code_feedback' => '코드 피드백', 'worksheet_review' => '활동·답안 검토',
        'grading' => '평가 초안', 'feedback' => '학습 피드백',
        'special_note' => '특기사항', 'chatbot' => '학습 챗봇',
        'problem_metadata' => '문제 정보 분석', 'problem_authoring' => '문제 생성',
        'testcase_generation' => '테스트데이터 생성', 'activity_review' => '활동 설계 검토',
        'lesson_authoring' => '수업 자료 생성', 'report' => '평가 보고서',
        'editorial_draft' => '웹진 원고 작성', 'factcheck' => '사실 확인',
        'interview' => '논술 문답', 'rubric_design' => '평가 기준 설계',
        'material_analysis' => '학습 자료 분석', 'extension' => '애드온 추가 업무',
    ];

    private const CORE = [
        'problem_metadata_generate' => 'problem_metadata', 'problem_authoring_generate' => 'problem_authoring',
        'problem_testcase_generate' => 'testcase_generation', 'submission_feedback' => 'code_feedback',
        'feedback_prompt_validation' => 'code_feedback', 'assessment_task_review' => 'activity_review',
        'assessment_rubric_suggest' => 'grading', 'assessment_feedback' => 'feedback',
        'assessment_note' => 'special_note', 'assessment_report' => 'report', 'learning_chat' => 'chatbot',
        'webzine_editorial_draft' => 'editorial_draft', 'webzine_editorial_factcheck' => 'factcheck',
    ];

    private const OPERATIONS = ['score' => ['grading', '채점'], 'feedback_draft' => ['feedback', '피드백'],
        'special_note_draft' => ['special_note', '특기사항']];

    private const ADDON = [
        'addon.oj_ai_dashboard.worksheet_quality_assessment' => 'worksheet_review',
        'addon.oj_ai_dashboard.ml_submission_assessment' => 'grading',
        'addon.oj_ai_dashboard.external_submission_assessment' => 'grading',
        'addon.oj_ml_playgrounds.student_feedback' => 'feedback',
        'addon.oj_ml_playgrounds.special_note' => 'special_note',
        'addon.oj_ml_playgrounds.student_note' => 'special_note',
        'addon.oj_ml_playgrounds.design_review' => 'activity_review',
        'addon.oj_primm.design_review' => 'activity_review',
        'addon.oj_primm.generate_lesson' => 'lesson_authoring',
        'addon.oj_code_lab.design_review' => 'activity_review',
        'addon.oj_physical_computing.design_review' => 'activity_review',
    ];

    public const INTERVIEW_OPERATIONS = [
        'probe' => ['interview', '합성 연결 검사'],
        'question' => ['interview', '질문'], 'decide' => ['interview', '문답 진행 판단'],
        'grade' => ['grading', '채점'], 'verify_grade' => ['grading', '채점 검증'],
        'core_coverage' => ['interview', '핵심 이해 확인'], 'verify_core' => ['interview', '핵심 근거 검증'],
        'core_probe' => ['interview', '핵심 확인 질문'], 'scope' => ['interview', '문답 범위 확인'],
        'help' => ['feedback', '학생 도움말'], 'adaptive_turn' => ['interview', '적응형 문답'],
        'rephrase' => ['interview', '질문 바꾸기'], 'feedback' => ['feedback', '학습 피드백'],
        'verify_target_coverage' => ['interview', '질문 범위 검증'], 'verify_current_target' => ['interview', '현재 질문 검증'],
        'extract_units' => ['material_analysis', '자료 단위 추출'], 'describe_figure' => ['material_analysis', '자료 그림 설명'],
        'draft_rubric' => ['rubric_design', '평가 기준 초안'], 'socratic_plan' => ['lesson_authoring', '문답 설계'],
        'blueprint' => ['lesson_authoring', '평가 설계'], 'class_summary' => ['report', '그룹 보고서'],
        'socratic_observe' => ['interview', '학생 이해 관찰'], 'socratic_verify' => ['interview', '관찰 검증'],
        'socratic_question' => ['interview', '소크라테스식 질문'], 'socratic_question_review' => ['interview', '질문 검토'],
        'verify_performances' => ['grading', '수행 근거 검증'], 'verify_recovered_origin' => ['grading', '답변 출처 검증'],
        'read_final_comparisons' => ['grading', '마지막 비교 답변 분석'], 'confirm_final_comparisons' => ['grading', '비교 답변 검증'],
        'find_grade_evidence' => ['grading', '채점 근거 찾기'], 'confirm_grade_evidence' => ['grading', '채점 근거 확인'],
        'recover_grade_evidence' => ['grading', '누락 근거 확인'], 'verify_cross_claims' => ['grading', '교차 주장 검증'],
        'plan_grade_roles' => ['grading', '수행별 근거 설계'], 'read_grade_roles' => ['grading', '수행별 답변 분석'],
        'read_lower_levels' => ['grading', '하위 수준 근거 분석'],
    ];

    public function __construct(private readonly AiProviderCatalog $catalog = new AiProviderCatalog()) {}

    public function entries(array $map = []): array
    {
        $entries = [];
        foreach ($this->catalog->allTaskKeys() as $key) {
            $operations = match ($key) {
                'addon.oj_ai_dashboard.student_submission_assessment' => self::OPERATIONS,
                'addon.oj_essay_interview.interview' => self::INTERVIEW_OPERATIONS,
                default => ['' => [$this->category($key), '']],
            };
            foreach ($operations as $operation => [$category, $suffix]) {
                $id = $key . ($operation === '' ? '' : ':' . $operation);
                $enabled = ($map[$id] ?? $map[$key] ?? 'auto') !== '';
                // Legacy category defaults are not an explicit child re-enable.
                if (($map[$key] ?? null) === '' && ($map[$id] ?? null) !== 'auto') { $enabled = false; }
                $entries[] = ['id' => $id, 'task_key' => $key, 'operation' => $operation,
                    'label' => $this->catalog->taskLabel($key) . ($suffix === '' ? '' : ' · ' . $suffix),
                    'category' => $category, 'source_kind' => $this->catalog->taskSourceKind($key),
                    'contract_hash' => $this->catalog->taskContractFingerprint($key),
                    'enabled' => $enabled];
            }
        }
        usort($entries, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        if (count($entries) > 512) { throw new DomainException('AI Manager 업무 목록은 512개까지 등록할 수 있습니다.'); }
        return $entries;
    }

    public function payload(array $map = []): array
    {
        $tasks = $this->entries($map);
        return ['protocol_version' => 1, 'catalog_hash' => hash('sha256', self::canonical($tasks)), 'tasks' => $tasks];
    }

    public function descriptor(AiTaskRequest $request, array $map = []): array
    {
        $id = AiManagerTaskMap::key($request);
        foreach ($this->entries($map) as $entry) {
            if ($entry['id'] !== $id) { continue; }
            if (!$entry['enabled']) { throw new DomainException('AI Manager에서 연결을 차단한 업무입니다: ' . $id); }
            return $entry;
        }
        throw new DomainException('현재 등록된 AI 업무가 아닙니다: ' . $id);
    }

    private function category(string $key): string
    {
        return self::CORE[$key] ?? self::ADDON[$key] ?? 'extension';
    }

    public static function canonical(array $value): string
    {
        $sort = static function (mixed $item) use (&$sort): mixed {
            if (!is_array($item)) { return $item; }
            if (!array_is_list($item)) { ksort($item, SORT_STRING); }
            return array_map($sort, $item);
        };
        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
    }
}
