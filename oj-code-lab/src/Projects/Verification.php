<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use WP_Error;

/**
 * P2 execution check, teacher-browser path (1.7.0).
 *
 * A template may define a hidden verification: datasets to load, optional
 * setup code run before the learner's cells, and Python check code using
 * expect(name, condition, points, message). The teacher's browser re-runs
 * each submission and stores the result here; learner-browser outputs are
 * never used for scores. The correctness criterion maps the passed share
 * onto a rubric level by teacher-set thresholds, as a suggestion only.
 *
 * Pure functions: no database or platform access.
 */
final class Verification {
    public const MODES = array('off', 'browser');
    public const MAX_TESTS = 100;
    public const MAX_OUTPUT_BYTES = 2_000;
    public const MAX_CELLS = 100;

    /** @return array<string, mixed> */
    public static function off(): array {
        return array('mode' => 'off', 'datasets' => array(), 'setup' => '', 'checks' => '', 'correctness' => array('criterionId' => '', 'thresholds' => array()));
    }

    /**
     * @param array<string, mixed>|null $rubric When given, the correctness criterion and thresholds are checked against it.
     * @return array<string, mixed>|WP_Error
     */
    public static function config(mixed $input, ?array $rubric): array|WP_Error {
        if (! is_array($input)) {
            return self::off();
        }
        $mode = in_array($input['mode'] ?? 'off', self::MODES, true) ? $input['mode'] : 'off';
        $datasets = array();
        foreach (is_array($input['datasets'] ?? null) ? $input['datasets'] : array() as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $datasets[] = (int) $id;
            }
        }
        $datasets = array_values(array_unique($datasets));
        if (count($datasets) > 5) {
            return self::invalid('검증에 쓰는 데이터는 최대 5개입니다.');
        }
        $setup = self::code($input['setup'] ?? '', 20_000, '준비 코드');
        $checks = self::code($input['checks'] ?? '', 50_000, '검증 코드');
        if (is_wp_error($setup)) { return $setup; }
        if (is_wp_error($checks)) { return $checks; }
        if ('browser' === $mode && '' === trim($checks)) {
            return self::invalid('실행 확인을 켜려면 검증 코드를 입력해 주세요.');
        }
        $raw = is_array($input['correctness'] ?? null) ? $input['correctness'] : array();
        $criterion = is_string($raw['criterionId'] ?? null) ? $raw['criterionId'] : '';
        $thresholds = array();
        if ('' !== $criterion) {
            if (null !== $rubric) {
                $found = null;
                foreach ('levels' === ($rubric['mode'] ?? '') ? $rubric['criteria'] : array() as $item) {
                    if ($item['id'] === $criterion) { $found = $item; }
                }
                if (null === $found) {
                    return self::invalid('실행 정확성 항목은 등급 루브릭의 항목 중에서 골라 주세요.');
                }
                $levels = count($found['levels']);
            } else {
                $levels = count(is_array($raw['thresholds'] ?? null) ? $raw['thresholds'] : array());
            }
            $given = is_array($raw['thresholds'] ?? null) ? array_values($raw['thresholds']) : array();
            for ($i = 0; $i < $levels; $i++) {
                $value = $given[$i] ?? ($i === $levels - 1 ? 0 : null);
                if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
                    return self::invalid('등급별 최소 통과율은 0~100(%)로 입력해 주세요.');
                }
                $thresholds[] = round((float) $value, 2);
            }
            for ($i = 1; $i < count($thresholds); $i++) {
                if ($thresholds[$i] > $thresholds[$i - 1]) {
                    return self::invalid('높은 등급일수록 최소 통과율이 같거나 높아야 합니다.');
                }
            }
        }
        return array('mode' => $mode, 'datasets' => $datasets, 'setup' => $setup, 'checks' => $checks,
            'correctness' => array('criterionId' => $criterion, 'thresholds' => $thresholds));
    }

    /** Stable key of what a stored result was produced from. */
    public static function config_hash(array $config): string {
        return hash('sha256', (string) json_encode(array($config['datasets'], $config['setup'], $config['checks']), JSON_UNESCAPED_UNICODE));
    }

    /**
     * Normalizes a result posted by the teacher's browser.
     *
     * @return array<string, mixed>|WP_Error
     */
    public static function result(mixed $input, array $config): array|WP_Error {
        $input = is_array($input) ? $input : array();
        $tests = array();
        foreach (is_array($input['tests'] ?? null) ? array_slice(array_values($input['tests']), 0, self::MAX_TESTS + 1) : array() as $test) {
            if (! is_array($test)) { continue; }
            $points = is_numeric($test['points'] ?? null) ? (float) $test['points'] : 1.0;
            $tests[] = array(
                'name' => self::short($test['name'] ?? '', 200) ?: '검사',
                'passed' => true === ($test['passed'] ?? null),
                'points' => max(0.0, min(1000.0, round($points, 2))),
                'message' => self::short($test['message'] ?? '', 500),
            );
        }
        if (count($tests) > self::MAX_TESTS) {
            return self::invalid('검사는 최대 100개까지 기록합니다.');
        }
        $outputs = array();
        foreach (is_array($input['outputs'] ?? null) ? array_slice(array_values($input['outputs']), 0, self::MAX_CELLS) : array() as $output) {
            if (! is_array($output)) { continue; }
            $text = is_string($output['text'] ?? null) ? $output['text'] : '';
            $outputs[] = array(
                'cell' => self::short($output['cell'] ?? '', 64),
                'text' => mb_strcut($text, 0, self::MAX_OUTPUT_BYTES, 'UTF-8'),
                'error' => self::short($output['error'] ?? '', 1_000),
            );
        }
        return array(
            'tests' => $tests,
            'outputs' => $outputs,
            'error' => self::short($input['error'] ?? '', 1_000),
            'runtime' => self::short($input['runtime'] ?? '', 100),
            'configHash' => self::config_hash($config),
        );
    }

    /**
     * @param array<string, mixed> $result
     * @return array{passed: int, total: int, points: float, maxPoints: float, rate: float|null}
     */
    public static function summary(array $result): array {
        $passed = 0;
        $points = 0.0;
        $max = 0.0;
        foreach ($result['tests'] ?? array() as $test) {
            $max += (float) $test['points'];
            if ($test['passed']) {
                $passed++;
                $points += (float) $test['points'];
            }
        }
        $total = count($result['tests'] ?? array());
        return array('passed' => $passed, 'total' => $total, 'points' => round($points, 2), 'maxPoints' => round($max, 2),
            'rate' => $max > 0 ? round($points / $max * 100, 1) : null);
    }

    /**
     * Rule-based level for the correctness criterion: the highest level whose
     * minimum pass rate is met. Null when no rule, no tests or a failed run.
     *
     * @return array{criterionId: string, level: int, rate: float}|null
     */
    public static function suggest(array $config, string $status, array $result): ?array {
        $criterion = $config['correctness']['criterionId'] ?? '';
        $thresholds = $config['correctness']['thresholds'] ?? array();
        if ('' === $criterion || array() === $thresholds || 'done' !== $status || ($result['configHash'] ?? '') !== self::config_hash($config)) {
            return null;
        }
        $rate = self::summary($result)['rate'];
        if (null === $rate) {
            return null;
        }
        foreach ($thresholds as $index => $minimum) {
            if ($rate >= (float) $minimum) {
                return array('criterionId' => $criterion, 'level' => $index, 'rate' => $rate);
            }
        }
        return array('criterionId' => $criterion, 'level' => count($thresholds) - 1, 'rate' => $rate);
    }

    /**
     * Teacher-facing view of one submission's check.
     *
     * @return array<string, mixed>
     */
    public static function present(array $config, string $status, ?array $result): array {
        if ('off' === ($config['mode'] ?? 'off')) {
            return array('enabled' => false);
        }
        $current = is_array($result) && ($result['configHash'] ?? '') === self::config_hash($config);
        return array(
            'enabled' => true,
            'status' => $current ? $status : ('off' === $status ? 'pending' : 'outdated'),
            'summary' => $current ? self::summary($result) : null,
            'tests' => $current ? $result['tests'] : array(),
            'error' => $current ? $result['error'] : '',
            'suggestion' => $current ? self::suggest($config, $status, $result) : null,
        );
    }

    private static function code(mixed $value, int $max, string $label): string|WP_Error {
        if (null === $value) { return ''; }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return self::invalid($label . ' 형식이 올바르지 않습니다.');
        }
        if (strlen($value) > $max) {
            return self::invalid($label . '는 최대 ' . number_format($max) . '바이트입니다.');
        }
        return str_replace("\r\n", "\n", $value);
    }

    private static function short(mixed $value, int $max): string {
        return is_string($value) ? mb_strcut($value, 0, $max, 'UTF-8') : '';
    }

    private static function invalid(string $message): WP_Error {
        return new WP_Error('oj_code_lab_project_invalid', $message, array('status' => 400));
    }
}
