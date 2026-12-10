<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use WP_Error;

/**
 * Validation for the teacher-authored parts of a project (mission brief,
 * rubric, submission settings) and the score of a grade. Pure functions:
 * no database or platform access, so every rule is unit tested.
 */
final class Project_Schema {
    public const DIFFICULTIES = array('beginner', 'intermediate', 'advanced');
    public const SOLUTION_MODES = array('never', 'after_due', 'manual');
    public const DEFAULT_MAX_SUBMISSIONS = 3;
    public const LIMIT_MAX_SUBMISSIONS = 10;

    /** @return array<string, mixed>|WP_Error */
    public static function brief(mixed $input, array $rubric = []): array|WP_Error {
        $input = is_array($input) ? $input : array();

        $description = self::text($input['description'] ?? '', 20000, '미션 설명');
        if (is_wp_error($description)) { return $description; }
        $difficulty = in_array($input['difficulty'] ?? '', self::DIFFICULTIES, true) ? $input['difficulty'] : 'beginner';
        $minutes = (int) ($input['estimatedMinutes'] ?? 0);
        $goals = self::string_list($input['goals'] ?? array(), 10, 200, '학습 목표');
        if (is_wp_error($goals)) { return $goals; }

        $steps = array();
        $raw_steps = is_array($input['steps'] ?? null) ? array_values($input['steps']) : array();
        if (count($raw_steps) > 10) { return self::invalid('단계는 최대 10개입니다.'); }
        foreach ($raw_steps as $index => $step) {
            $step = is_array($step) ? $step : array();
            $title = self::text($step['title'] ?? '', 120, '단계 제목');
            $body = self::text($step['body'] ?? '', 5000, '단계 설명');
            $hints = self::string_list($step['hints'] ?? array(), 5, 2000, '힌트');
            foreach (array($title, $body, $hints) as $value) {
                if (is_wp_error($value)) { return $value; }
            }
            if ('' === $title) { return self::invalid(($index + 1) . '단계의 제목을 입력해 주세요.'); }
            $refs = $step['criterionIds'] ?? [];
            $allowed = array_column($rubric['criteria'] ?? [], 'id');
            if (!is_array($refs) || !array_is_list($refs) || count($refs)>10) { return self::invalid('단계에 연결된 평가 기준을 확인하세요.'); }
            foreach ($refs as $ref) {
                if (!is_string($ref) || !in_array($ref,$allowed,true)) { return self::invalid('현재 루브릭의 기준만 연결할 수 있습니다.'); }
            }
            $steps[] = array('id' => self::id($step['id'] ?? null, 's'), 'title' => $title, 'body' => $body, 'hints' => $hints,
                'criterionIds'=>array_values(array_unique($refs)));
        }

        $checklist = array();
        $raw_checks = is_array($input['checklist'] ?? null) ? array_values($input['checklist']) : array();
        if (count($raw_checks) > 20) { return self::invalid('체크리스트는 최대 20개입니다.'); }
        foreach ($raw_checks as $item) {
            $item = is_array($item) ? $item : array();
            $text = self::text($item['text'] ?? '', 300, '체크리스트 항목');
            if (is_wp_error($text)) { return $text; }
            if ('' === $text) { continue; }
            $checklist[] = array('id' => self::id($item['id'] ?? null, 'k'), 'text' => $text, 'required' => ! empty($item['required']));
        }

        $links = array();
        $raw_links = is_array($input['links'] ?? null) ? array_values($input['links']) : array();
        if (count($raw_links) > 10) { return self::invalid('참고 링크는 최대 10개입니다.'); }
        foreach ($raw_links as $link) {
            $link = is_array($link) ? $link : array();
            $url = is_string($link['url'] ?? null) ? trim($link['url']) : '';
            if ('' === $url) { continue; }
            if (! preg_match('#^https?://#i', $url) || strlen($url) > 500 || false === filter_var($url, FILTER_VALIDATE_URL)) {
                return self::invalid('참고 링크는 http 또는 https 주소만 쓸 수 있습니다.');
            }
            $label = self::text($link['label'] ?? '', 120, '링크 이름');
            if (is_wp_error($label)) { return $label; }
            $links[] = array('label' => '' === $label ? $url : $label, 'url' => $url);
        }

        return array(
            'description' => $description,
            'goals' => $goals,
            'difficulty' => $difficulty,
            'estimatedMinutes' => max(0, min(6000, $minutes)),
            'steps' => $steps,
            'checklist' => $checklist,
            'links' => $links,
        );
    }

    /**
     * Rubric: graded levels per criterion, or one total score when null/points.
     *
     * @return array<string, mixed>|WP_Error
     */
    public static function rubric(mixed $input): array|WP_Error {
        $input = is_array($input) ? $input : array();
        if ('levels' !== ($input['mode'] ?? 'points')) {
            $max = (int) ($input['maxPoints'] ?? 100);
            if ($max < 1 || $max > 1000) { return self::invalid('총점은 1~1000점으로 정해 주세요.'); }
            return array('mode' => 'points', 'maxPoints' => $max);
        }
        $criteria = array();
        $raw = is_array($input['criteria'] ?? null) ? array_values($input['criteria']) : array();
        if (array() === $raw || count($raw) > 10) { return self::invalid('평가 항목은 1~10개로 정해 주세요.'); }
        foreach ($raw as $index => $criterion) {
            $criterion = is_array($criterion) ? $criterion : array();
            $title = self::text($criterion['title'] ?? '', 120, '평가 항목 이름');
            if (is_wp_error($title)) { return $title; }
            if ('' === $title) { return self::invalid(($index + 1) . '번째 평가 항목의 이름을 입력해 주세요.'); }
            $levels = array();
            $points_seen = array();
            $raw_levels = is_array($criterion['levels'] ?? null) ? array_values($criterion['levels']) : array();
            if (count($raw_levels) < 2 || count($raw_levels) > 10) {
                return self::invalid('「' . $title . '」의 등급은 2~10개로 정해 주세요.');
            }
            foreach ($raw_levels as $level) {
                $level = is_array($level) ? $level : array();
                $label = self::text($level['label'] ?? '', 60, '등급 이름');
                $description = self::text($level['description'] ?? '', 500, '등급 기준');
                if (is_wp_error($label)) { return $label; }
                if (is_wp_error($description)) { return $description; }
                $points = $level['points'] ?? null;
                if (! is_numeric($points) || (float) $points < 0 || (float) $points > 1000) {
                    return self::invalid('「' . $title . '」의 등급 점수는 0~1000점이어야 합니다.');
                }
                $points = round((float) $points, 2);
                $key = (string) $points;
                if (isset($points_seen[$key])) { return self::invalid('「' . $title . '」의 등급 점수가 서로 같습니다.'); }
                $points_seen[$key] = true;
                if ('' === $label) { return self::invalid('「' . $title . '」의 등급 이름을 입력해 주세요.'); }
                $levels[] = array('label' => $label, 'points' => $points, 'description' => $description);
            }
            usort($levels, static fn (array $a, array $b): int => $b['points'] <=> $a['points']);
            $id = self::id($criterion['id'] ?? null, 'r');
            if (in_array($id,array_column($criteria,'id'),true)) { return self::invalid('평가 항목 식별자가 중복되었습니다.'); }
            $criteria[] = array('id' => $id, 'title' => $title, 'levels' => $levels);
        }
        return array('mode' => 'levels', 'criteria' => $criteria);
    }

    public static function max_score(array $rubric): float {
        if ('levels' !== ($rubric['mode'] ?? '')) {
            return (float) ($rubric['maxPoints'] ?? 0);
        }
        $total = 0.0;
        foreach ($rubric['criteria'] as $criterion) {
            $total += (float) $criterion['levels'][0]['points'];
        }
        return $total;
    }

    /**
     * @param array<string, mixed> $current Existing settings when editing a published assignment.
     * @return array<string, mixed>|WP_Error
     */
    public static function settings(mixed $input, ?array $current = null): array|WP_Error {
        $input = is_array($input) ? $input : array();
        $due = $input['dueAt'] ?? null;
        if (null === $due || '' === $due) {
            $due = null;
        } elseif (! is_string($due) || ! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $due)) {
            return self::invalid('마감 시각 형식이 올바르지 않습니다.');
        } else {
            $due = str_replace('T', ' ', $due);
            $due = 16 === strlen($due) ? $due . ':00' : $due;
        }
        $max = (int) ($input['maxSubmissions'] ?? self::DEFAULT_MAX_SUBMISSIONS);
        if ($max < 1 || $max > self::LIMIT_MAX_SUBMISSIONS) {
            return self::invalid('최대 제출 횟수는 1~' . self::LIMIT_MAX_SUBMISSIONS . '회로 정해 주세요.');
        }
        if (null !== $current && $max < (int) $current['maxSubmissions']) {
            return self::invalid('게시한 과제의 최대 제출 횟수는 줄일 수 없습니다.');
        }
        $solution = in_array($input['solutionRelease'] ?? '', self::SOLUTION_MODES, true) ? $input['solutionRelease'] : 'never';
        $reflection = array();
        $raw = is_array($input['reflection'] ?? null) ? array_values($input['reflection']) : self::default_reflection();
        if (count($raw) > 5) { return self::invalid('회고 문항은 최대 5개입니다.'); }
        foreach ($raw as $item) {
            $item = is_array($item) ? $item : array();
            $prompt = self::text($item['prompt'] ?? '', 300, '회고 문항');
            if (is_wp_error($prompt)) { return $prompt; }
            if ('' === $prompt) { continue; }
            $reflection[] = array('id' => self::id($item['id'] ?? null, 'q'), 'prompt' => $prompt, 'required' => ! empty($item['required']));
        }
        if (null !== $current) {
            // Published reflection prompts stay fixed so earlier answers keep their meaning.
            $reflection = $current['reflection'];
        }
        // 1.7.0 execution check; fixed after publishing like the rubric it scores.
        $verification = null !== $current ? ($current['verification'] ?? Verification::off()) : Verification::config($input['verification'] ?? null, null);
        if ($verification instanceof WP_Error) {
            return $verification;
        }
        $notes = Special_Notes::policy($input['specialNotes'] ?? $current['specialNotes'] ?? null);
        if (is_wp_error($notes)) { return $notes; }
        $settings = array(
            'participationRequired'=>($current['participationRequired']??false)===true,
            'specialNotes' => $notes,
            'dueAt' => $due,
            'maxSubmissions' => $max,
            'solutionRelease' => $solution,
            'solutionReleased' => 'manual' === $solution && ! empty($input['solutionReleased']),
            'reflection' => $reflection,
            'verification' => $verification,
        );
        // Server-owned lifecycle bookkeeping never accepts a value from an editor payload.
        if (array_key_exists('_lifecycleRevisionOffset', $current ?? [])) {
            $offset = $current['_lifecycleRevisionOffset'];
            if (!is_int($offset) || $offset < 0) { return self::invalid('평가의 보관 메타를 확인할 수 없습니다.'); }
            $settings['_lifecycleRevisionOffset'] = $offset;
        }
        return $settings;
    }

    /** Preserve existing source hashes while archive-only transitions still advance the CAS revision. */
    public static function content_revision(array $project): int|WP_Error {
        $revision = $project['revision'];
        $offset = $project['settings']['_lifecycleRevisionOffset'] ?? 0;
        if (!is_int($revision) || $revision < 1 || !is_int($offset) || $offset < 0 || $offset >= $revision) {
            return self::invalid('평가의 원본 판과 보관 메타를 확인할 수 없습니다.');
        }
        return $revision - $offset;
    }

    /** @return list<array<string, mixed>> */
    public static function default_reflection(): array {
        return array(
            array('id' => 'q-hard', 'prompt' => '어려웠던 점은 무엇이었나요?', 'required' => true),
            array('id' => 'q-solve', 'prompt' => '어떻게 해결했나요?', 'required' => true),
            array('id' => 'q-next', 'prompt' => '다음에 적용할 점은 무엇인가요?', 'required' => false),
        );
    }

    /**
     * Normalizes a teacher's grade against the rubric and returns the score.
     *
     * @return array{grade: array<string, mixed>, score: float}|WP_Error
     */
    public static function grade(mixed $input, array $rubric): array|WP_Error {
        $input = is_array($input) ? $input : array();
        $evidence=[];
        if (array_key_exists('evidence',$input)) {
            if (!is_array($input['evidence'])) { return self::invalid('항목별 판단 근거를 확인하세요.'); }
            $ids=($rubric['mode']??'')==='levels'?array_column($rubric['criteria'],'id'):['total'];
            foreach ($input['evidence'] as $id=>$value) {
                if (!in_array($id,$ids,true)) { return self::invalid('현재 루브릭에 없는 판단 근거입니다.'); }
                $text=self::text($value,2000,'판단 근거');if(is_wp_error($text))return $text;$evidence[$id]=$text;
            }
        }
        if ('levels' !== ($rubric['mode'] ?? '')) {
            $points = $input['points'] ?? null;
            $max = (float) ($rubric['maxPoints'] ?? 0);
            if (! is_numeric($points) || (float) $points < 0 || (float) $points > $max) {
                return self::invalid('점수는 0~' . self::format_points($max) . '점으로 입력해 주세요.');
            }
            $score = round((float) $points, 2);
            return array('grade' => array('points' => $score)+(array_key_exists('evidence',$input)?['evidence'=>$evidence]:[]), 'score' => $score);
        }
        $chosen = is_array($input['levels'] ?? null) ? $input['levels'] : array();
        $levels = array();
        $score = 0.0;
        foreach ($rubric['criteria'] as $criterion) {
            $index = $chosen[$criterion['id']] ?? null;
            if (! is_int($index) && ! (is_string($index) && ctype_digit($index))) {
                return self::invalid('「' . $criterion['title'] . '」의 등급을 골라 주세요.');
            }
            $index = (int) $index;
            if (! isset($criterion['levels'][$index])) {
                return self::invalid('「' . $criterion['title'] . '」에 없는 등급입니다.');
            }
            $levels[$criterion['id']] = $index;
            $score += (float) $criterion['levels'][$index]['points'];
        }
        return array('grade' => array('levels' => $levels)+(array_key_exists('evidence',$input)?['evidence'=>$evidence]:[]), 'score' => round($score, 2));
    }

    public static function feedback(mixed $value): string|WP_Error {
        return self::text($value, 5000, '의견');
    }

    /**
     * D-016: 잘한 점 / 다음에 해볼 것 / 종합 의견 beside the feedback.
     *
     * @return array<string, string>|WP_Error
     */
    public static function feedback_details(mixed $strengths, mixed $next, mixed $overall): array|WP_Error {
        $out = array();
        foreach (array('strengths' => array($strengths, '잘한 점'), 'next' => array($next, '다음에 해볼 것'), 'overall' => array($overall, '종합 의견')) as $key => [$value, $label]) {
            $text = self::text($value, 2000, $label);
            if (is_wp_error($text)) { return $text; }
            $out[$key] = $text;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>|WP_Error
     */
    public static function reflection_answers(mixed $input, array $settings): array|WP_Error {
        $input = is_array($input) ? $input : array();
        $answers = array();
        foreach ($settings['reflection'] ?? array() as $question) {
            $answer = self::text($input[$question['id']] ?? '', 3000, '회고');
            if (is_wp_error($answer)) { return $answer; }
            if ($question['required'] && '' === $answer) {
                return self::invalid('「' . $question['prompt'] . '」에 답해 주세요.');
            }
            $answers[$question['id']] = $answer;
        }
        return $answers;
    }

    /**
     * @param array<string, mixed> $brief
     * @return array<string, bool>
     */
    public static function checklist_state(mixed $input, array $brief): array {
        $input = is_array($input) ? $input : array();
        $state = array();
        foreach ($brief['checklist'] ?? array() as $item) {
            $state[$item['id']] = ! empty($input[$item['id']]);
        }
        return $state;
    }

    /** @param array<string, mixed> $settings */
    public static function solution_visible(array $settings, int $now): bool {
        if ('manual' === $settings['solutionRelease']) {
            return ! empty($settings['solutionReleased']);
        }
        if ('after_due' === $settings['solutionRelease'] && null !== $settings['dueAt']) {
            return $now >= self::site_timestamp($settings['dueAt']);
        }
        return false;
    }

    /** @param array<string, mixed> $settings */
    public static function past_due(array $settings, int $now): bool {
        return null !== $settings['dueAt'] && $now >= self::site_timestamp($settings['dueAt']);
    }

    /** Site-local 'Y-m-d H:i:s' to a Unix timestamp (WordPress timezone). */
    public static function site_timestamp(string $local): int {
        $zone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $local, $zone);
        return false === $date ? PHP_INT_MAX : $date->getTimestamp();
    }

    public static function title(mixed $value): string|WP_Error {
        $title = self::text($value, 120, '제목');
        if (is_wp_error($title)) { return $title; }
        return '' === $title ? self::invalid('제목을 입력해 주세요.') : $title;
    }

    public static function summary(mixed $value): string|WP_Error {
        return self::text($value, 300, '한 줄 소개');
    }

    private static function format_points(float $value): string {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function text(mixed $value, int $max, string $label): string|WP_Error {
        if (null === $value) {
            return '';
        }
        if (! is_string($value)) {
            return self::invalid($label . ' 형식이 올바르지 않습니다.');
        }
        $value = trim(str_replace("\r\n", "\n", $value));
        if (! mb_check_encoding($value, 'UTF-8')) {
            return self::invalid($label . '에 올바르지 않은 문자가 있습니다.');
        }
        if (mb_strlen($value, 'UTF-8') > $max) {
            return self::invalid($label . '은(는) 최대 ' . number_format($max) . '자입니다.');
        }
        return $value;
    }

    /** @return list<string>|WP_Error */
    private static function string_list(mixed $value, int $count, int $max, string $label): array|WP_Error {
        $items = array();
        foreach (is_array($value) ? array_values($value) : array() as $item) {
            $text = self::text($item, $max, $label);
            if (is_wp_error($text)) { return $text; }
            if ('' !== $text) { $items[] = $text; }
        }
        if (count($items) > $count) {
            return self::invalid($label . '은(는) 최대 ' . $count . '개입니다.');
        }
        return $items;
    }

    private static function id(mixed $value, string $prefix): string {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $value) ? $value : $prefix . substr(str_replace('-', '', wp_generate_uuid4()), 0, 12);
    }

    private static function invalid(string $message): WP_Error {
        return new WP_Error('oj_code_lab_project_invalid', $message, array('status' => 400));
    }
}
