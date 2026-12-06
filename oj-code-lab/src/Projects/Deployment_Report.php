<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use OjCodeLab\Addon\Context_Resolver;
use OjCodeLab\Database\Installer;
use WP_Error;

/** Private teacher record, never part of a project or student response. */
final class Deployment_Report {
    private const LIMITS = ['evidence' => 150000, 'observations' => 6000, 'nextSteps' => 6000];
    private const SAMPLE = 40;

    private static function failure(): WP_Error {
        return new WP_Error('oj_code_lab_report_failed', '보고서 기록을 확인하지 못했습니다. 다시 시도해 주세요.', ['status' => 500]);
    }

    public static function read(array $project): array|WP_Error {
        global $wpdb;
        $table = Installer::projects_table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT teacher_report, report_revision FROM {$table} WHERE id = %d AND context_type = 'group' AND context_id = %s",
            $project['internalId'], $project['context']['id']), ARRAY_A);
        if (!$row || $wpdb->last_error !== '') { return self::failure(); }
        $document = $row['teacher_report'] === null ? null : json_decode($row['teacher_report'], true);
        if ((int) $row['report_revision'] > 0 && !is_array($document)) { return self::failure(); }
        return ['revision' => (int) $row['report_revision'], 'document' => $document];
    }

    public static function save(array $project, array $input): array|WP_Error {
        global $wpdb;
        $rev = $input['revision'] ?? null;
        if (!is_int($rev) || $rev < 0) {
            return new WP_Error('oj_code_lab_report_revision', '보고서를 다시 열고 저장하세요.', ['status' => 428]);
        }
        $document = [];
        foreach (self::LIMITS as $key => $limit) {
            $value = $input[$key] ?? null;
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit || str_contains($value, "\0")) {
                return new WP_Error('oj_code_lab_report_invalid', '보고서 항목의 형식이나 길이를 확인하세요.', ['status' => 400]);
            }
            $document[$key] = str_replace("\r\n", "\n", $value);
        }
        $document['savedAt'] = current_time('mysql');
        $document['title'] = $project['title'];
        $document['group'] = $project['context']['label'];
        $encoded = wp_json_encode($document, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) { return self::failure(); }
        $table = Installer::projects_table();
        $changed = $wpdb->query($wpdb->prepare("UPDATE {$table} SET teacher_report = %s, report_revision = report_revision + 1 WHERE id = %d AND context_type = 'group' AND context_id = %s AND report_revision = %d",
            $encoded, $project['internalId'], $project['context']['id'], $rev));
        if ($changed === false) { return self::failure(); }
        if ($changed !== 1) {
            return new WP_Error('oj_code_lab_report_conflict', '다른 교사가 먼저 저장했습니다. 입력 내용은 유지됩니다. 최신 저장본을 확인하세요.', ['status' => 409]);
        }
        return ['revision' => $rev + 1, 'document' => $document];
    }

    private static function excerpt(string $text, int $limit): string {
        return mb_strlen($text, 'UTF-8') > $limit ? mb_substr($text, 0, $limit, 'UTF-8') . '… (발췌)' : $text;
    }

    private static function excerpt_submission(array $project, array $s, array $starter): string {
        $user = get_userdata($s['userId']);
        $lines = [($user ? $user->display_name : '#' . $s['userId']) . ' · ' . $s['attemptNo'] . '번째 제출 · ' . $s['submittedAt']
            . ' · ' . ($s['gradedAt'] === null ? '평가 미확정' : '확정 ' . $s['score'] . '점')];
        $code = $outputs = [];
        foreach ($s['snapshot'] as $i => $cell) {
            if ($cell['role'] === 'guide') { continue; }
            $label = ($i + 1) . '번 셀';
            if ($cell['role'] === 'work' && !$cell['locked'] && trim($cell['code']) !== '' && ($starter[$cell['id']]['code'] ?? null) !== $cell['code']) {
                $code[] = $label . ($cell['type'] === 'code' ? ' 코드: ' : ' 텍스트: ') . self::excerpt($cell['code'], 300);
            }
            foreach ($cell['outputs'] as $out) {
                if (in_array($out['type'], ['stream', 'error'], true) && trim($out['text']) !== '' && count($outputs) < 4) {
                    $outputs[] = $label . ' 학생 실행 ' . ($out['type'] === 'error' ? '오류: ' : '출력: ') . self::excerpt($out['text'], 120);
                }
            }
        }
        array_push($lines, ...array_slice($code, 0, 4), ...$outputs);
        if (count($code) > 4) { $lines[] = '그 밖의 셀은 제출 원문에서 확인'; }
        $check = Verification::present($project['settings']['verification'] ?? Verification::off(), $s['checkStatus'], $s['checkResult']);
        if ($check['enabled']) {
            $lines[] = $check['status'] === 'done' && $check['summary'] !== null
                ? '교사 재실행 검사: ' . $check['summary']['passed'] . '/' . $check['summary']['total'] . ' 통과'
                : '교사 재실행 검사: ' . (['failed' => '실행 실패', 'outdated' => '다시 확인 필요'][$check['status']] ?? '아직 확인하지 않음');
        }
        foreach ($project['settings']['reflection'] ?? [] as $q) {
            $answer = trim($s['reflection'][$q['id']] ?? '');
            if ($answer !== '') { $lines[] = '회고 · ' . self::excerpt($q['prompt'], 60) . ': ' . self::excerpt($answer, 220); }
        }
        return self::excerpt(implode("\n", $lines), 3000);
    }

    public static function draft(array $project, int $actor, string $scope, bool $with_excerpts = true): array|WP_Error {
        $context = $project['context'];
        $cursor = '';
        $revision = null;
        $seen = $facts = $marks = [];
        $total = $submitted = $graded = 0;
        $sum = 0.0;
        $starter = array_column($project['starter'], null, 'id');
        do {
            if (isset($seen[$cursor]) || count($seen) >= 100) {
                return new WP_Error('oj_code_lab_report_roster', '전체 명단을 확인하지 못해 초안을 만들지 않았습니다.', ['status' => 409]);
            }
            $seen[$cursor] = true;
            $page = Context_Resolver::learner_page($actor, $context['type'], $context['id'], $scope, $cursor, $revision);
            if (is_wp_error($page)) { return $page; }
            $latest = Submission_Repository::latest_for_learners($project['internalId'], $page['ids']);
            if (is_wp_error($latest)) { return $latest; }
            $total += count($page['ids']);
            foreach ($page['ids'] as $id) {
                $s = $latest[$id] ?? null;
                if ($s === null) { continue; }
                $submitted++;
                if ($s['gradedAt'] !== null && $s['score'] !== null) {
                    $graded++;
                    $sum += $s['score'];
                    foreach ($project['rubric']['criteria'] ?? [] as $c) {
                        $level = $s['grade']['levels'][$c['id']] ?? null;
                        if ($level !== null && isset($c['levels'][$level])) {
                            $marks[$c['id']]['sum'] = ($marks[$c['id']]['sum'] ?? 0) + $c['levels'][$level]['points'];
                            $marks[$c['id']]['n'] = ($marks[$c['id']]['n'] ?? 0) + 1;
                        }
                    }
                }
                // Read at most one full notebook at once; counts above cover the entire roster.
                if ($with_excerpts && count($facts) < self::SAMPLE) {
                    $full = Submission_Repository::find_with_snapshot($s['id']);
                    if (!is_array($full)) { return self::failure(); }
                    $facts[] = self::excerpt_submission($project, $full, $starter);
                    unset($full);
                }
            }
            $cursor = $page['nextCursor'];
            $revision = $page['rosterRevision'];
        } while ($cursor !== '');
        $head = [$project['title'] . ' · ' . $context['label'] . ' · 배포 ' . $project['publishedAt'],
            "대상 {$total}명 · 제출 {$submitted}명 · 미제출 " . ($total - $submitted) . "명 · 평가 미확정 " . ($submitted - $graded) . "명 · 확정 {$graded}명",
            '확정 점수 평균: ' . ($graded ? round($sum / $graded, 2) . ' / ' . Project_Schema::max_score($project['rubric']) . '점' : '집계 대상 없음')];
        foreach ($project['rubric']['criteria'] ?? [] as $c) {
            $stat = $marks[$c['id']] ?? ['sum' => 0, 'n' => 0];
            $head[] = $c['title'] . ' · 확정 ' . $stat['n'] . '명 · 평균 ' . ($stat['n'] ? round($stat['sum'] / $stat['n'], 2) . ' / ' . $c['levels'][0]['points'] . '점' : '집계 대상 없음');
        }
        if (!$with_excerpts) { return ['summary' => array_slice($head, 1)]; }
        $head[] = '최근 제출 근거 발췌 ' . count($facts) . ' / ' . $submitted . '명';
        return ['evidence' => implode("\n", $head) . ($facts ? "\n\n" . implode("\n\n", $facts) : '')];
    }
}
