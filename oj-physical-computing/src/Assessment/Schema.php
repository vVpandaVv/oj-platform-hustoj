<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Assessment;

use InvalidArgumentException;
use OjPhysicalComputing\Domain\{ExerciseSchema, ProjectSchema, BoardProfile, SchemaValue};

final class Schema
{
    public static function sheet(array $raw,bool $complete=true): array
    {
        $exercise = SchemaValue::object($raw['exercise'] ?? null, 'assessment.exercise');
        $exercise['status'] = $complete?'published':'draft';
        $exercise = ExerciseSchema::normalize($exercise);
        $starterMode = SchemaValue::oneOf($raw['starterMode'] ?? 'blank', ['blank','provided'], 'assessment.starterMode');
        if ($starterMode === 'blank') { $exercise['starterProject'] = ($exercise['board'] ?? 'microbit') === 'arduino-uno'
            ? \OjPhysicalComputing\Domain\ArduinoProject::blank($exercise['starterProject']['name']) : \OjPhysicalComputing\Domain\PublicationReview::blankProject($exercise['starterProject']['name']); }
        $rubric = []; $seen = []; $total = 0;
        foreach (SchemaValue::list($raw['rubric'] ?? null, 20, 'assessment.rubric') as $row) {
            $row=SchemaValue::object($row,'criterion');
            $id = SchemaValue::string($row['id'] ?? null, 48, 'criterion.id');
            if (!preg_match('/\A[a-z][a-z0-9_-]*\z/D', $id) || isset($seen[$id])) { throw new InvalidArgumentException('평가 기준의 식별자가 중복되거나 올바르지 않습니다.'); }
            $seen[$id] = true;
            $max = SchemaValue::integer($row['maxScore'] ?? null, 1, 100, 'criterion.maxScore'); $total += $max;
            $rubric[] = ['id' => $id, 'label' => SchemaValue::string($row['label'] ?? null, 160, 'criterion.label'),
                'description' => SchemaValue::string($row['description'] ?? '', 2000, 'criterion.description', true),
                'maxScore' => $max, 'type' => SchemaValue::oneOf($row['type'] ?? 'teacher', ['execution', 'teacher'], 'criterion.type')];
        }
        if ($total !== 100 || count(array_filter($rubric, fn ($r) => $r['type'] === 'execution')) !== 1) { throw new InvalidArgumentException('배점 합계는 100점이며, 자동 동작 검사 기준은 정확히 하나여야 합니다.'); }
        $reference = isset($raw['referenceProject']) ? ProjectSchema::normalize(SchemaValue::object($raw['referenceProject'], 'assessment.referenceProject')) : null;
        if ($reference !== null) { BoardProfile::assertProject($reference, $exercise['board'] ?? 'microbit'); }
        return ['exercise' => $exercise, 'rubric' => $rubric, 'starterMode' => $starterMode, 'explanationPrompt' => SchemaValue::string($raw['explanationPrompt'] ?? '입력에 따라 출력이 바뀌는 원리와 테스트한 내용을 설명하세요.', 4000, 'assessment.explanationPrompt'), 'referenceProject' => $reference];
    }
    public static function hash(array $data): string { return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); }
    public static function publicSheet(array $sheet): array
    {
        unset($sheet['referenceProject'], $sheet['validation']);
        $sheet['exercise']['scenarios'] = array_values(array_filter($sheet['exercise']['scenarios'], fn ($s) => $s['visible'] === true));
        return $sheet;
    }
    public static function review(array $input, array $sheet, array $objective, ?array $previous = null): array
    {
        $scores = SchemaValue::object($input['scores'] ?? null, 'review.scores'); $criteria = []; $total = 0;
        if (isset($input['criteriaEvidence']) && !is_array($input['criteriaEvidence'])) { throw new InvalidArgumentException('항목별 판단 근거를 확인하세요.'); }
        $previousEvidence=array_column($previous['criteria']??[],'evidence','id');
        foreach ($sheet['rubric'] as $r) {
            $score = $r['type'] === 'execution' ? round(($objective['score'] ?? 0) * $r['maxScore'] / 100, 2) : ($scores[$r['id']] ?? null);
            if (!is_int($score) && !is_float($score) || !is_finite((float) $score) || $score < 0 || $score > $r['maxScore']) { throw new InvalidArgumentException('각 평가 기준의 배점 범위 안에서 점수를 입력하세요.'); }
            $entry=$r + ['score' => round((float) $score, 2)];
            if (array_key_exists($r['id'],$input['criteriaEvidence']??[]) || isset($previousEvidence[$r['id']])) {
                $entry['evidence']=SchemaValue::string($input['criteriaEvidence'][$r['id']]??$previousEvidence[$r['id']],2000,'review.evidence',true);
            }
            $criteria[] = $entry; $total += $score;
        }
        return ['criteria' => $criteria, 'totalScore' => round($total, 2)] + self::feedbackFields($input, $previous);
    }
    /** D-016 feedback bundle. A field the request leaves out keeps its previous value. */
    public const FEEDBACK_FIELDS = ['feedback' => 12000, 'strengths' => 4000, 'next' => 4000, 'overall' => 4000];
    public static function feedbackFields(array $input, ?array $previous = null): array
    {
        $fields = [];
        foreach (self::FEEDBACK_FIELDS as $key => $max) {
            $fields[$key] = array_key_exists($key, $input) ? SchemaValue::string($input[$key], $max, 'review.' . $key, true) : (string) ($previous[$key] ?? '');
        }
        return $fields;
    }
    public static function sameFeedback(?array $review, array $fields): bool
    {
        if (!is_array($review)) { return false; }
        foreach (self::FEEDBACK_FIELDS as $key => $max) { if ((string) ($review[$key] ?? '') !== $fields[$key]) { return false; } }
        return true;
    }
    /** Reviews confirmed before D-016 confirmed score and feedback together, so a missing flag means approved. */
    public static function feedbackApproved(?array $review): bool { return is_array($review) && ($review['feedbackApproved'] ?? true) === true; }
    /** Normalized review for teacher screens; the student copy drops the bundle until it is approved. */
    public static function reviewView(?array $review, bool $student): ?array
    {
        if (!is_array($review)) { return $review; }
        $approved = self::feedbackApproved($review);
        $review = $review + array_fill_keys(array_keys(self::FEEDBACK_FIELDS), '');
        $review['feedbackApproved'] = $approved;
        if ($student) {
            unset($review['feedbackApprovedBy']);
            if (!$approved) { foreach (self::FEEDBACK_FIELDS as $key => $max) { unset($review[$key]); } unset($review['feedbackApprovedAt']); }
        }
        return $review;
    }
}
