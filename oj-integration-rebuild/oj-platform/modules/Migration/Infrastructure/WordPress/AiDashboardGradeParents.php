<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;
use mysqli;
use mysqli_sql_exception;

final class AiDashboardGradeParents
{
    // Only physical FKs crossing the archive boundary. Never take SQL identifiers from an archive.
    public const REFERENCES = [
        'oj_ai_worksheet_evaluation_results' => ['worksheet_evaluation_id' => 'oj_ai_worksheet_evaluations', 'evaluation_run_id' => 'oj_ai_evaluation_runs'],
        'oj_ai_worksheet_evaluation_reviews' => ['worksheet_evaluation_id' => 'oj_ai_worksheet_evaluations'],
        'oj_ai_submission_evaluation_results' => ['submission_evaluation_id' => 'oj_ai_submission_evaluations', 'evaluation_run_id' => 'oj_ai_evaluation_runs'],
        'oj_ai_submission_evaluation_reviews' => ['submission_evaluation_id' => 'oj_ai_submission_evaluations'],
        'oj_ai_submission_feedback_revisions' => ['submission_evaluation_id' => 'oj_ai_submission_evaluations'],
        'oj_ai_submission_release_revisions' => ['submission_evaluation_id' => 'oj_ai_submission_evaluations'],
        'oj_ai_student_note_revisions' => ['submission_evaluation_id' => 'oj_ai_submission_evaluations'],
    ];

    // Follow included grade ancestors too: an edited item may be the only changed row.
    public const GRADE_LINKS = [
        'oj_ai_worksheet_evaluation_items' => ['worksheet_evaluation_result_id' => 'oj_ai_worksheet_evaluation_results'],
        'oj_ai_worksheet_evaluation_reviews' => ['worksheet_evaluation_result_id' => 'oj_ai_worksheet_evaluation_results', 'previous_review_id' => 'oj_ai_worksheet_evaluation_reviews'],
        'oj_ai_submission_evaluation_items' => ['submission_evaluation_result_id' => 'oj_ai_submission_evaluation_results'],
        'oj_ai_submission_evaluation_reviews' => ['submission_evaluation_result_id' => 'oj_ai_submission_evaluation_results', 'previous_review_id' => 'oj_ai_submission_evaluation_reviews'],
        'oj_ai_submission_feedback_revisions' => ['submission_review_id' => 'oj_ai_submission_evaluation_reviews', 'previous_revision_id' => 'oj_ai_submission_feedback_revisions'],
        'oj_ai_submission_release_revisions' => ['submission_review_id' => 'oj_ai_submission_evaluation_reviews', 'feedback_revision_id' => 'oj_ai_submission_feedback_revisions', 'previous_release_id' => 'oj_ai_submission_release_revisions'],
        'oj_ai_student_note_revisions' => ['submission_review_id' => 'oj_ai_submission_evaluation_reviews', 'previous_revision_id' => 'oj_ai_student_note_revisions'],
    ];

    private const BATCH = 200;
    private const SCOPE_ERROR = 'AI 채점 백업의 설치·테이블 구조 또는 참조 ID가 현재 범위와 다릅니다.';
    private const PARENT_ERROR = 'AI 채점 자료의 원래 평가·실행 행이 없거나 식별자가 달라 작업을 중단했습니다. 해당 시점의 전체 DB 백업을 격리 환경에 오프라인 복구하세요.';
    private const PROOF_ERROR = 'AI 채점 자료의 부모 식별 증명이 없는 백업입니다. 검증한 원본 DB에서 다시 백업하거나 해당 시점의 전체 DB 백업을 격리 환경에 오프라인 복구하세요.';

    /** Capture in the same repeatable-read transaction as the selected AI grade rows. */
    public static function capture(mysqli $db, array $storedTables): array
    {
        return ['version' => 1, 'anchors' => self::anchors($db, self::needed($storedTables, null), false)];
    }

    /** Call only for selected AI, inside the preview/apply transaction, before any archive writes. */
    public static function assertRestorable(mysqli $db, array $storedTables, array $liveTables, bool $apply, mixed $proof): void
    {
        if (!is_array($proof) || ($proof['version'] ?? null) !== 1 || !is_array($proof['anchors'] ?? null)) {
            throw new DomainException(self::PROOF_ERROR);
        }
        foreach (self::anchors($db, self::needed($storedTables, $liveTables), $apply) as $parent => $anchors) {
            foreach ($anchors as $key => $actual) {
                $saved = $proof['anchors'][$parent][$key] ?? null;
                if (!is_string($saved) || !preg_match('/^[a-f0-9]{64}$/D', $saved)) {
                    throw new DomainException(self::PROOF_ERROR);
                }
                if (!hash_equals($saved, $actual)) {
                    throw new DomainException(self::PARENT_ERROR);
                }
            }
        }
    }

    private static function needed(array $storedTables, ?array $liveTables): array
    {
        $rows = $positions = $pending = $visited = $needed = [];
        foreach (array_keys(self::REFERENCES + self::GRADE_LINKS) as $child) {
            $key = 'oj-ai-dashboard:' . $child;
            $stored = $storedTables[$key] ?? [];
            $live = $liveTables[$key] ?? [];
            if (empty($stored['binding']) || empty($stored['schema']) || ($stored['pk'] ?? null) !== ['id']
                || !is_array($stored['columns'] ?? null) || !is_array($stored['rows'] ?? null)
                || ($liveTables !== null && (($live['binding'] ?? null) !== $stored['binding'] || ($live['schema'] ?? null) !== $stored['schema']
                    || ($live['pk'] ?? null) !== ['id'] || ($live['columns'] ?? null) !== $stored['columns'] || !is_array($live['rows'] ?? null)))) {
                throw new DomainException(self::SCOPE_ERROR);
            }
            $positions[$child] = $cols = array_flip($stored['columns']);
            $refs = (self::REFERENCES[$child] ?? []) + (self::GRADE_LINKS[$child] ?? []);
            if (!isset($cols['id']) || array_diff_key($refs, $cols)) {
                throw new DomainException(self::SCOPE_ERROR);
            }
            $existing = array_column($live['rows'] ?? [], null, $cols['id']);
            foreach ($stored['rows'] as $row) {
                if (!is_array($row) || !array_is_list($row) || count($row) !== count($cols)) {
                    throw new DomainException(self::SCOPE_ERROR);
                }
                $id = self::unsignedId($row[$cols['id']]);
                if (isset($rows[$child][$id])) {
                    throw new DomainException(self::SCOPE_ERROR);
                }
                $rows[$child][$id] = $row;
                if (($existing[$row[$cols['id']]] ?? null) !== $row) {
                    $pending[] = [$child, $id];
                }
            }
        }
        while ($pending) {
            [$child, $id] = array_pop($pending);
            if (isset($visited[$child][$id])) {
                continue;
            }
            $visited[$child][$id] = true;
            $row = $rows[$child][$id] ?? null;
            if ($row === null) {
                throw new DomainException(self::SCOPE_ERROR);
            }
            foreach (self::REFERENCES[$child] ?? [] as $column => $parent) {
                $parentId = self::unsignedId($row[$positions[$child][$column]]);
                $needed[$parent][$parentId] = $parentId;
            }
            foreach (self::GRADE_LINKS[$child] ?? [] as $column => $parent) {
                $ref = $row[$positions[$child][$column]];
                if ($ref !== null) {
                    $pending[] = [$parent, self::unsignedId($ref)];
                }
            }
        }
        return $needed;
    }

    private static function anchors(mysqli $db, array $needed, bool $apply): array
    {
        $anchors = [];
        ksort($needed, SORT_STRING);
        foreach ($needed as $parent => $ids) {
            sort($ids, SORT_STRING);
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                // Explicit unsigned conversion preserves BIGINTs above PHP_INT_MAX without float comparison.
                $params = implode(',', array_fill(0, count($batch), 'CAST(? AS UNSIGNED)'));
                $sql = "SELECT id, public_id FROM `$parent` FORCE INDEX (PRIMARY) WHERE id IN ($params) ORDER BY id";
                try {
                    $result = $db->execute_query($sql . ($apply ? ' LOCK IN SHARE MODE' : ''), $batch);
                    if (!$result) {
                        throw new DomainException(self::PARENT_ERROR);
                    }
                    $missing = array_fill_keys($batch, true);
                    foreach ($result->fetch_all(MYSQLI_NUM) as [$id, $publicId]) {
                        if (!isset($missing[$id]) || !is_string($publicId) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $publicId)) {
                            throw new DomainException(self::PARENT_ERROR);
                        }
                        unset($missing[$id]);
                        $anchors[$parent]['id:' . $id] = hash('sha256', implode("\0", ['oj-ai-grade-parent-v1', $parent, (string)$id, $publicId]));
                    }
                    if ($missing) {
                        throw new DomainException(self::PARENT_ERROR);
                    }
                } catch (mysqli_sql_exception) {
                    throw new DomainException(self::PARENT_ERROR);
                }
            }
        }
        return $anchors;
    }

    private static function unsignedId(mixed $encoded): string
    {
        $id = is_string($encoded) && strlen($encoded) <= 28 ? base64_decode($encoded, true) : false;
        if (!is_string($id) || base64_encode($id) !== $encoded || !preg_match('/^[1-9][0-9]{0,19}$/D', $id)
            || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)) {
            throw new DomainException(self::SCOPE_ERROR);
        }
        return $id;
    }
}
