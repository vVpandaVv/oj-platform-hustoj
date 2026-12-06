<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use RuntimeException;

/**
 * Projects a submitted project snapshot into the shared assessment input
 * `oj_ai_assessment_evidence.v1` (OJ AI Dashboard common assessment API)
 * and maps its per-criterion scores back onto this addon's rubric.
 *
 * Pure functions: no database, platform or HTTP access. Byte limits follow
 * the published contract (input 120,000 bytes; answers 1-100 of 50,000;
 * criteria 1-30; title 1,000; instructions 20,000; label 800; description
 * 8,000; limitations 20 of 1,000). Learner names, account data, graph
 * images, hints and the sample solution are never included.
 */
final class Ai_Evidence {
    public const SCHEMA = 'oj_ai_assessment_evidence.v1';
    /** AI Dashboard 1.2.31+: criteria may carry fixed levels the model must choose from. */
    public const LEVELS = 'oj_ai_assessment_evidence.levels.v1';
    public const SOURCE = 'oj-code-lab-project';
    public const BUDGET_BYTES = 115_000;
    private const MAX_ANSWERS = 100;
    private const ANSWER_BYTES = 50_000;
    private const OUTPUT_STEPS = array(2_000, 800, 300, 0);
    private const TRUNCATED = "\n… (길이 때문에 일부 생략)";

    public static function source_id(int $submission_id): string {
        return 'submission-' . $submission_id;
    }

    public static function submission_id(string $source_id): ?int {
        return preg_match('/^submission-([1-9][0-9]{0,18})$/D', $source_id, $m) ? (int) $m[1] : null;
    }

    /**
     * @param array<string, mixed> $project Assignment with brief, rubric and settings.
     * @param array<string, mixed> $submission Submission with snapshot and reflection.
     * @param bool $levels Send fixed rubric levels (only when the gateway advertises LEVELS).
     * @return array{evidence: array<string, mixed>, notes: array<string, mixed>}
     * @throws RuntimeException code 'too_large' or 'unsupported_rubric'.
     */
    public static function build(array $project, array $submission, bool $levels = false): array {
        $rubric = self::rubric($project['rubric'], $levels);
        $cells = is_array($submission['snapshot'] ?? null) ? $submission['snapshot'] : array();
        // 1.7.0: a current teacher-browser re-run replaces learner-browser outputs as evidence.
        $verified = self::verified($project, $submission);
        $limitations = null !== $verified ? array(
            '그래프 이미지는 전달되지 않습니다. 그래프가 필요한 판단은 근거 부족으로 표시하세요.',
            '실행 출력과 검사 결과는 교사 브라우저에서 제출본을 다시 실행해 얻은 값입니다. 학생 브라우저의 출력은 쓰지 않았습니다.',
            '실행 정확성은 「교사 환경 재실행 검증 결과」의 검사 통과 여부를 근거로 판단하세요.',
        ) : array(
            '그래프 이미지는 전달되지 않습니다. 그래프가 필요한 판단은 근거 부족으로 표시하세요.',
            '「점검」 셀의 실행 결과는 학생 브라우저에서 얻은 값으로, 서버에서 다시 실행하지 않았습니다.',
            '실행 출력은 학생이 마지막으로 실행한 시점의 기록입니다.',
        );
        $instructions = self::instructions($project, $cells);
        if ($instructions['truncated']) {
            $limitations[] = '과제 설명이 길어 뒷부분을 생략했습니다.';
        }
        // Shrink outputs first, then long cells, until the expanded input fits.
        foreach (array(self::ANSWER_BYTES, 20_000, 8_000, 3_000, 1_000) as $answer_cap) {
            foreach (self::OUTPUT_STEPS as $output_cap) {
                $answers = self::answers($cells, $project, $submission, null !== $verified ? 0 : $output_cap, $answer_cap, $verified);
                $notes = $answers['notes'];
                $extra = array();
                if (null === $verified && ($notes['outputs_trimmed'] || $output_cap < self::OUTPUT_STEPS[0])) {
                    $extra[] = '실행 출력은 셀마다 앞부분 일부만 전달했습니다.';
                }
                if ($notes['answers_trimmed']) {
                    $extra[] = '긴 셀은 앞부분만 전달했습니다.';
                }
                $evidence = array(
                    'schema' => self::SCHEMA,
                    'source_id' => self::source_id((int) $submission['id']),
                    'assignment' => array('title' => self::cut((string) $project['title'], 1_000, false) ?: '프로젝트', 'instructions' => $instructions['text']),
                    'answers' => $answers['items'],
                    'rubric' => $rubric,
                    'limitations' => array_values(array_unique(array_merge($limitations, $extra))),
                );
                if (self::expanded_size($evidence) <= self::BUDGET_BYTES) {
                    return array('evidence' => $evidence, 'notes' => $notes + array('output_cap' => $output_cap, 'answer_cap' => $answer_cap, 'verified' => null !== $verified));
                }
            }
        }
        throw new RuntimeException('too_large');
    }

    /**
     * Maps an AI result onto this rubric. A level is suggested only when the
     * AI score equals that level's points exactly; any other score is shown
     * for the teacher but never rounded into a different rubric decision.
     *
     * @param array<string, mixed> $rubric Project rubric.
     * @param array<string, mixed> $result Validated result from the common API.
     * @return array<string, mixed>
     */
    public static function suggest(array $rubric, array $result): array {
        $by_id = array();
        foreach (is_array($result['criteria'] ?? null) ? $result['criteria'] : array() as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $by_id[$item['id']] = $item;
            }
        }
        $criteria = array();
        if ('levels' === ($rubric['mode'] ?? '')) {
            foreach ($rubric['criteria'] as $criterion) {
                $item = $by_id[(string) $criterion['id']] ?? array();
                $score = is_numeric($item['score'] ?? null) ? round((float) $item['score'], 2) : null;
                $level = null;
                // A level ID from the levels contract, confirmed against its points.
                if (null !== $score && is_string($item['levelId'] ?? null) && preg_match('/^level-([0-9]{1,2})$/D', $item['levelId'], $m)
                    && isset($criterion['levels'][(int) $m[1]]) && round((float) $criterion['levels'][(int) $m[1]]['points'], 2) === $score) {
                    $level = (int) $m[1];
                }
                if (null === $level && null !== $score) {
                    foreach ($criterion['levels'] as $index => $candidate) {
                        if (round((float) $candidate['points'], 2) === $score) {
                            $level = $index;
                            break;
                        }
                    }
                }
                $criteria[] = array(
                    'id' => (string) $criterion['id'],
                    'title' => (string) $criterion['title'],
                    'score' => $score,
                    'maxScore' => (float) $criterion['levels'][0]['points'],
                    'level' => $level,
                    'levelLabel' => null === $level ? null : (string) $criterion['levels'][$level]['label'],
                    'needsReview' => null === $level,
                    'feedback' => self::plain($item['feedback'] ?? ''),
                    'evidence' => self::plain($item['evidence'] ?? ''),
                );
            }
        } else {
            $item = $by_id['total'] ?? array();
            $score = is_numeric($item['score'] ?? null) ? round((float) $item['score'], 2) : null;
            $criteria[] = array(
                'id' => 'total', 'title' => '총점', 'score' => $score, 'maxScore' => (float) ($rubric['maxPoints'] ?? 0),
                'level' => null, 'levelLabel' => null, 'needsReview' => null === $score,
                'feedback' => self::plain($item['feedback'] ?? ''), 'evidence' => self::plain($item['evidence'] ?? ''),
            );
        }
        $review = (bool) ($result['needs_review'] ?? false);
        foreach ($criteria as $criterion) {
            $review = $review || $criterion['needsReview'];
        }
        return array(
            'criteria' => $criteria,
            'needsReview' => $review,
            'summary' => self::plain($result['summary'] ?? ''),
            'limitations' => array_values(array_filter(array_map(array(__CLASS__, 'plain'), is_array($result['limitations'] ?? null) ? $result['limitations'] : array()))),
        );
    }

    /** @return list<array<string, mixed>> */
    private static function rubric(array $rubric, bool $with_levels = false): array {
        if ('levels' !== ($rubric['mode'] ?? '')) {
            $max = (float) ($rubric['maxPoints'] ?? 0);
            if ($max < 0.01) {
                throw new RuntimeException('unsupported_rubric');
            }
            return array(array('id' => 'total', 'label' => '총점', 'description' => '과제 설명과 학습 목표에 비추어 제출물 전체를 0점부터 ' . self::points($max) . '점까지 평가하세요.', 'max_score' => round($max, 2)));
        }
        $items = array();
        foreach ($rubric['criteria'] as $criterion) {
            $max = (float) $criterion['levels'][0]['points'];
            if ($max < 0.01) {
                throw new RuntimeException('unsupported_rubric');
            }
            if ($with_levels) {
                $levels = array();
                foreach ($criterion['levels'] as $index => $level) {
                    $label = self::cut((string) $level['label'], 800, false) ?: '등급 ' . ($index + 1);
                    $levels[] = array(
                        'id' => 'level-' . $index,
                        'label' => $label,
                        'description' => self::cut('' !== trim((string) $level['description']) ? (string) $level['description'] : $label, 8_000, true),
                        'score' => round((float) $level['points'], 2),
                    );
                }
                $items[] = array(
                    'id' => (string) $criterion['id'],
                    'label' => self::cut((string) $criterion['title'], 800, false),
                    'description' => '등급(levels) 중 하나를 고르고 그 등급의 점수와 levelId를 쓰세요. 판단 근거가 부족하면 점수를 null로 두세요.',
                    'max_score' => round($max, 2),
                    'levels' => $levels,
                );
                continue;
            }
            $lines = array('아래 등급 중 하나를 고르고, 그 등급의 점수를 그대로 점수로 쓰세요. 등급 사이의 점수는 쓰지 마세요. 판단 근거가 부족하면 점수를 null로 두세요.');
            foreach ($criterion['levels'] as $level) {
                $lines[] = '- ' . $level['label'] . ': ' . self::points((float) $level['points']) . '점' . ('' !== (string) $level['description'] ? ' — ' . $level['description'] : '');
            }
            $items[] = array(
                'id' => (string) $criterion['id'],
                'label' => self::cut((string) $criterion['title'], 800, false),
                'description' => self::cut(implode("\n", $lines), 8_000, true),
                'max_score' => round($max, 2),
            );
        }
        return $items;
    }

    /** @return array{text: string, truncated: bool} */
    private static function instructions(array $project, array $cells): array {
        $brief = $project['brief'];
        $parts = array();
        if ('' !== trim((string) ($brief['description'] ?? ''))) {
            $parts[] = (string) $brief['description'];
        }
        if (! empty($brief['goals'])) {
            $parts[] = "## 학습 목표\n- " . implode("\n- ", array_map('strval', $brief['goals']));
        }
        if (! empty($brief['steps'])) {
            $steps = array();
            foreach (array_values($brief['steps']) as $index => $step) {
                $steps[] = ($index + 1) . '. ' . $step['title'] . ('' !== trim((string) $step['body']) ? "\n" . $step['body'] : '');
            }
            $parts[] = "## 단계\n" . implode("\n\n", $steps);
        }
        foreach ($cells as $cell) {
            if ('guide' === ($cell['role'] ?? '') && '' !== trim((string) ($cell['code'] ?? ''))) {
                $parts[] = "## 노트북 안내\n" . $cell['code'];
            }
        }
        $text = implode("\n\n", $parts);
        $cut = self::cut($text, 20_000, true);
        return array('text' => $cut, 'truncated' => $cut !== $text);
    }

    /** @return array{items: list<array<string, string>>, notes: array<string, mixed>} */
    /** A stored re-run that matches this assignment's current check configuration, else null. */
    private static function verified(array $project, array $submission): ?array {
        $config = $project['settings']['verification'] ?? null;
        $result = $submission['checkResult'] ?? null;
        if (! is_array($config) || 'browser' !== ($config['mode'] ?? 'off') || 'done' !== ($submission['checkStatus'] ?? '')
            || ! is_array($result) || ($result['configHash'] ?? '') !== Verification::config_hash($config)) {
            return null;
        }
        return $result;
    }

    private static function verified_text(array $result, int $cap): string {
        $summary = Verification::summary($result);
        $lines = array('[교사 환경 재실행 검증 결과]', '검사 통과 ' . $summary['passed'] . ' / ' . $summary['total'] . ' (점수 ' . self::points($summary['points']) . ' / ' . self::points($summary['maxPoints']) . ')');
        foreach ($result['tests'] as $test) {
            $lines[] = '- ' . $test['name'] . ': ' . ($test['passed'] ? '통과' : '실패') . ('' !== $test['message'] ? ' — ' . $test['message'] : '');
        }
        if ('' !== ($result['error'] ?? '')) {
            $lines[] = '검증 중 오류: ' . $result['error'];
        }
        $outputs = array();
        foreach ($result['outputs'] ?? array() as $output) {
            if ('' === $output['text'] && '' === $output['error']) { continue; }
            $outputs[] = '[' . $output['cell'] . "]\n" . $output['text'] . ('' !== $output['error'] ? "\n[오류] " . $output['error'] : '');
        }
        if (array() !== $outputs) {
            $lines[] = "\n[다시 실행한 출력]\n" . implode("\n\n", $outputs);
        }
        return self::cut(implode("
", $lines), $cap, true);
    }

    private static function answers(array $cells, array $project, array $submission, int $output_cap, int $answer_cap, ?array $verified = null): array {
        $items = array();
        $notes = array('cells' => 0, 'reflections' => 0, 'images_omitted' => 0, 'outputs_trimmed' => false, 'answers_trimmed' => false);
        $number = 0;
        foreach ($cells as $cell) {
            if ('guide' === ($cell['role'] ?? '')) {
                continue;
            }
            $number++;
            $code = (string) ($cell['code'] ?? '');
            if ('text' === ($cell['type'] ?? 'code')) {
                if ('' === trim($code)) { continue; }
                $text = '[텍스트 셀 ' . $number . "]\n" . $code;
            } else {
                $outputs = array();
                $images = 0;
                foreach (is_array($cell['outputs'] ?? null) ? $cell['outputs'] : array() as $output) {
                    $type = $output['type'] ?? '';
                    if ('image' === $type) { $images++; continue; }
                    if (in_array($type, array('stream', 'input', 'error'), true) && '' !== (string) ($output['text'] ?? '')) {
                        $outputs[] = ('error' === $type ? '[오류] ' : '') . $output['text'];
                    }
                }
                $notes['images_omitted'] += $images;
                if ('' === trim($code) && array() === $outputs) { continue; }
                $label = 'check' === ($cell['role'] ?? '') ? '점검 셀(학생 브라우저 결과는 참고용)' : '코드 셀';
                $text = '[' . $label . ' ' . $number . "]\n" . $code;
                $joined = implode('', $outputs);
                if ('' !== $joined && $output_cap > 0) {
                    $shown = self::cut($joined, $output_cap, true);
                    $notes['outputs_trimmed'] = $notes['outputs_trimmed'] || $shown !== $joined;
                    $text .= "\n\n[실행 출력]\n" . $shown;
                } elseif ('' !== $joined) {
                    $notes['outputs_trimmed'] = true;
                }
                if ($images > 0) {
                    $text .= "\n\n(그래프 " . $images . '개는 전달하지 않음)';
                }
            }
            $cut = self::cut($text, $answer_cap, true);
            $notes['answers_trimmed'] = $notes['answers_trimmed'] || $cut !== $text;
            $items[] = array('id' => sprintf('cell-%03d', $number), 'text' => $cut);
            $notes['cells']++;
        }
        $reflection = is_array($submission['reflection'] ?? null) ? $submission['reflection'] : array();
        $reflections = array();
        foreach ($project['settings']['reflection'] ?? array() as $question) {
            $answer = trim((string) ($reflection[$question['id']] ?? ''));
            if ('' === $answer) { continue; }
            $reflections[] = array('id' => 'reflection-' . $question['id'], 'text' => self::cut('[회고] ' . $question['prompt'] . "\n" . $answer, min($answer_cap, 6_000), true));
            $notes['reflections']++;
        }
        $limit = self::MAX_ANSWERS - count($reflections);
        if (count($items) > $limit) {
            // Join neighbouring cells so the answer count stays within the contract.
            $size = (int) ceil(count($items) / $limit);
            $merged = array();
            foreach (array_chunk($items, $size) as $chunk) {
                $merged[] = array('id' => $chunk[0]['id'], 'text' => self::cut(implode("\n\n", array_column($chunk, 'text')), $answer_cap, true));
            }
            $items = $merged;
        }
        if (null !== $verified) {
            $reflections[] = array('id' => 'verified-run', 'text' => self::verified_text($verified, min($answer_cap, 20_000)));
        }
        $items = array_merge($items, $reflections);
        if (array() === $items) {
            $items[] = array('id' => 'cell-empty', 'text' => '');
        }
        return array('items' => $items, 'notes' => $notes);
    }

    /** Size after the gateway expands omitted answer_ids to every answer. */
    private static function expanded_size(array $evidence): int {
        $ids = array_column($evidence['answers'], 'id');
        foreach ($evidence['rubric'] as &$criterion) {
            $criterion['answer_ids'] = $ids;
        }
        unset($criterion);
        $evidence['source_sha256'] = str_repeat('0', 64);
        return strlen((string) json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** UTF-8 safe byte cut with a visible marker. */
    private static function cut(string $text, int $bytes, bool $marker): string {
        if (strlen($text) <= $bytes) {
            return $text;
        }
        $suffix = $marker ? self::TRUNCATED : '';
        return mb_strcut($text, 0, max(0, $bytes - strlen($suffix)), 'UTF-8') . $suffix;
    }

    private static function points(float $value): string {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** AI text is data: plain bounded strings only, escaped again where shown. */
    private static function plain(mixed $value): string {
        return is_string($value) ? mb_substr($value, 0, 4000, 'UTF-8') : '';
    }
}
