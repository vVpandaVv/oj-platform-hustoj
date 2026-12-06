<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use WP_Error;

final class AssignmentInput
{
    public const MAX_QUESTIONS = 32;
    public const MAX_DURATION_MINUTES = 1440;
    public const MAX_MATERIAL = 60000;
    public const DEFAULT_PERSONA = ['subject' => '교과 공통', 'tone' => 'calm'];
    public const UNIT_KINDS = ['concept' => '개념', 'principle' => '원리·인과', 'process' => '과정', 'example' => '사례',
        'term' => '용어', 'misconception' => '흔한 오개념'];

    public static function persona(mixed $input): array|WP_Error
    {
        if (!is_array($input) || !self::validText($input['subject'] ?? null, 40)
            || preg_match('/[\p{C}\r\n]/u', $input['subject'])
            || !in_array($input['tone'] ?? null, ['calm', 'formal', 'friendly'], true)) {
            return self::invalid('교과 이름을 40자 이내로 입력하고 교사의 말투를 선택해 주세요.');
        }
        return ['subject' => trim($input['subject']), 'tone' => $input['tone']];
    }

    /**
     * Step 1 input. A draft may be incomplete except for its title; confirmation checks completeness separately.
     *
     * @return array{title:string,topic:string,materials:list<array{name:string,text:string}>,units:list<array>,outOfScope:string,helpEnabled:bool}|WP_Error
     */
    public static function content(array $body): array|WP_Error
    {
        $title = $body['title'] ?? null;
        $topic = $body['topic'] ?? '';
        $materials = $body['materials'] ?? [];
        $units = $body['units'] ?? [];
        $scope = $body['outOfScope'] ?? '';
        $help = $body['helpEnabled'] ?? false;
        if (!self::validText($title, 200)) {
            return self::invalid('평가 이름을 200자 이내로 입력해 주세요.');
        }
        if (!is_string($topic) || ($topic !== '' && !self::validText($topic, 2000))) {
            return self::invalid('학생에게 보일 주제를 2,000자 이내로 입력해 주세요.');
        }
        if (!is_string($scope) || ($scope !== '' && !self::validText($scope, 1000)) || !is_bool($help)) {
            return self::invalid('수업 범위 메모(1,000자 이내)와 도움말 사용 여부를 확인해 주세요.');
        }
        if (!is_array($materials) || !array_is_list($materials) || count($materials) > 10) {
            return self::invalid('학습 자료는 10개까지 등록할 수 있습니다.');
        }
        $clean = [];
        $names = [];
        $total = 0;
        foreach ($materials as $material) {
            if (!is_array($material) || !self::validText($material['name'] ?? null, 80) || !self::validText($material['text'] ?? null, self::MAX_MATERIAL)) {
                return self::invalid('자료마다 이름(80자 이내)과 내용을 입력해 주세요.');
            }
            $name = trim($material['name']);
            if (isset($names[$name])) {
                return self::invalid('자료 이름이 겹칩니다. 서로 다른 이름을 붙여 주세요.');
            }
            $names[$name] = true;
            $text = trim($material['text']);
            $total += mb_strlen($text, 'UTF-8');
            $clean[] = ['name' => $name, 'text' => $text];
        }
        if ($total > self::MAX_MATERIAL) {
            return self::invalid('학습 자료는 모두 합해 60,000자 이내로 입력해 주세요.');
        }
        if (!is_array($units) || !array_is_list($units) || count($units) > 60) {
            return self::invalid('학습 내용은 60개까지 적을 수 있습니다.');
        }
        $cleanUnits = [];
        $ids = [];
        $titles = [];
        foreach ($units as $unit) {
            $id = is_array($unit) ? ($unit['id'] ?? null) : null;
            $kind = is_array($unit) ? ($unit['kind'] ?? null) : null;
            if (!is_string($id) || !preg_match('/\Au[1-9][0-9]{0,3}\z/', $id) || isset($ids[$id])
                || !is_string($kind) || !isset(self::UNIT_KINDS[$kind])) {
                return self::invalid('학습 내용의 종류를 다시 선택해 주세요.');
            }
            if (!self::validText($unit['title'] ?? null, 120) || !self::validText($unit['statement'] ?? null, 500)) {
                return self::invalid('학습 내용마다 제목(120자 이내)과 확인 문장(500자 이내)을 입력해 주세요.');
            }
            $key = self::comparable($unit['title']);
            if (isset($titles[$key])) {
                return self::invalid('학습 내용의 제목이 겹칩니다.');
            }
            $public = ($unit['public'] ?? false) === true;
            if ($public && $kind !== 'term') {
                return self::invalid('학생에게 공개할 수 있는 것은 용어 설명뿐입니다.');
            }
            $source = $unit['source'] ?? null;
            if ($source !== null && (!is_array($source) || !is_string($source['material'] ?? null) || !is_string($source['quote'] ?? null)
                || mb_strlen($source['material'], 'UTF-8') > 80 || mb_strlen($source['quote'], 'UTF-8') > 400)) {
                return self::invalid('학습 내용의 출처 정보를 다시 확인해 주세요.');
            }
            $checked = $unit['checked'] ?? true;
            if (!is_bool($checked)) {
                return self::invalid('학습 내용의 확인 여부를 다시 확인해 주세요.');
            }
            $ids[$id] = true;
            $titles[$key] = true;
            $cleanUnit = ['id' => $id, 'kind' => $kind, 'title' => trim($unit['title']), 'statement' => trim($unit['statement']),
                'core' => ($unit['core'] ?? false) === true && $kind !== 'term', 'public' => $public, 'checked' => $checked];
            if ($source !== null && trim($source['quote']) !== '') {
                $cleanUnit['source'] = ['material' => trim($source['material']), 'quote' => trim($source['quote'])];
            }
            $cleanUnits[] = $cleanUnit;
        }
        return ['title' => trim($title), 'topic' => trim($topic), 'materials' => $clean, 'units' => $cleanUnits,
            'outOfScope' => trim($scope), 'helpEnabled' => $help];
    }

    /** The private reference text the interview engine reads: named materials and the teacher's content statements. */
    public static function engineMaterial(array $materials, array $units, string $outOfScope = ''): string
    {
        $parts = [];
        foreach ($materials as $material) {
            $parts[] = '[' . $material['name'] . "]\n" . $material['text'];
        }
        $lines = [];
        foreach ($units as $unit) {
            if (!$unit['public']) {
                // The statement stays on its own line so the private-sentence check can recognise it inside a question.
                $lines[] = '- ' . $unit['title'] . ' (' . self::UNIT_KINDS[$unit['kind']] . ($unit['core'] ? ', 핵심' : '') . ")\n  " . $unit['statement'];
            }
        }
        if ($lines) {
            $parts[] = "[교사가 확인한 학습 내용]\n" . implode("\n", $lines);
        }
        if ($outOfScope !== '') {
            $parts[] = "[수업에서 다루지 않은 내용]\n" . $outOfScope;
        }
        return implode("\n\n", $parts);
    }

    /** Term units the teacher chose to show as student help. */
    public static function aids(array $units): array
    {
        $aids = [];
        foreach ($units as $unit) {
            if ($unit['public']) {
                $aids[] = ['term' => $unit['title'], 'explanation' => $unit['statement']];
            }
        }
        return $aids;
    }

    public static function validText(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== '' && !str_contains($value, "\0")
            && preg_match('//u', $value) === 1 && mb_strlen($value, 'UTF-8') <= $max;
    }

    private static function invalid(string $message): WP_Error
    {
        return new WP_Error('essay_invalid', $message, ['status' => 400]);
    }

    public static function rubric(mixed $input, ?int $coreLimit = null): array|WP_Error
    {
        if (!is_array($input) || !array_is_list($input) || !$input || count($input) > 8) {
            return self::invalid('채점 항목을 1~8개 입력해 주세요.');
        }
        $criteria = [];
        $labels = [];
        $prompts = [];
        $coreCount = 0;
        foreach ($input as $item) {
            if (!is_array($item) || !self::validText($item['label'] ?? null, 120)) {
                return self::invalid('학생에게 표시할 채점 항목 이름을 120자 이내로 입력해 주세요.');
            }
            $label = trim($item['label']);
            if (isset($labels[$label])) {
                return self::invalid('채점 항목 이름이 겹칩니다.');
            }
            $labels[$label] = true;
            $source = $item['levels'] ?? null;
            if (!is_array($source) || !array_is_list($source) || count($source) < 2 || count($source) > 10) {
                return self::invalid($label . ' 항목에 점수와 판단 기준을 2~10단계로 입력해 주세요.');
            }
            $levels = [];
            foreach ($source as $level) {
                $score = $level['score'] ?? null;
                if (!is_int($score) || $score < 0 || $score > 100 || isset($levels[$score])
                    || !self::validText($level['description'] ?? null, 500)) {
                    return self::invalid($label . ' 항목의 단계마다 서로 다른 0~100점 정수와 500자 이내의 판단 기준이 필요합니다.');
                }
                $levels[$score] = ['score' => $score, 'description' => trim($level['description'])];
                if (array_key_exists('achievementLevel', $level)) {
                    if (!is_string($level['achievementLevel']) || ($level['achievementLevel'] !== '' && !self::validText($level['achievementLevel'], 40))) {
                        return self::invalid($label . ' 항목의 성취수준 연결 이름은 40자 이내로 입력해 주세요.');
                    }
                    $levels[$score]['achievementLevel'] = trim($level['achievementLevel']);
                }
            }
            $unobserved = $item['unobservedScore'] ?? null;
            if (!is_int($unobserved) || !isset($levels[$unobserved])) {
                return self::invalid($label . ' 항목에서 답변 근거가 부족할 때 적용할 점수 단계를 선택해 주세요.');
            }
            ksort($levels, SORT_NUMERIC);
            $max = array_key_last($levels);
            if (array_key_exists('max', $item) && $item['max'] !== $max) {
                return self::invalid($label . ' 항목의 최대 배점은 가장 높은 단계 점수와 같아야 합니다.');
            }
            $criterion = ['label' => $label, 'max' => $max, 'levels' => array_values($levels), 'unobservedScore' => $unobserved];
            if (array_key_exists('standardCodes', $item)) {
                $codes = $item['standardCodes'];
                if (!is_array($codes) || !array_is_list($codes) || count($codes) > 20) {
                    return self::invalid($label . ' 항목의 연결 성취기준을 다시 선택해 주세요.');
                }
                foreach ($codes as $code) {
                    if (!self::validText($code, 40)) {
                        return self::invalid($label . ' 항목의 연결 성취기준 코드를 확인해 주세요.');
                    }
                }
                $criterion['standardCodes'] = array_values(array_unique(array_map('trim', $codes)));
            }
            if (array_key_exists('goal', $item)) {
                $goal = $item['goal'];
                if (!is_string($goal) || ($goal !== '' && !self::validText($goal, 300))) {
                    return self::invalid($label . ' 항목의 학습 목표는 300자 이내로 입력해 주세요.');
                }
                $criterion['goal'] = trim($goal);
            }
            if (array_key_exists('units', $item)) {
                $units = $item['units'];
                if (!is_array($units) || !array_is_list($units) || count($units) > 30 || count(array_unique($units, SORT_REGULAR)) !== count($units)) {
                    return self::invalid($label . ' 항목에 연결한 학습 내용을 다시 선택해 주세요.');
                }
                foreach ($units as $unit) {
                    if (!is_string($unit) || !preg_match('/\Au[1-9][0-9]{0,3}\z/', $unit)) {
                        return self::invalid($label . ' 항목에 연결한 학습 내용을 다시 선택해 주세요.');
                    }
                }
                $criterion['units'] = $units;
            }
            if ($coreLimit !== null || array_key_exists('coreQuestions', $item)) {
                $core = $item['coreQuestions'] ?? null;
                if (!is_array($core) || !array_is_list($core) || !$core) {
                    return self::invalid($label . ' 항목에 모든 학생에게 적용할 공통 핵심 질문을 입력해 주세요.');
                }
                $coreCount += count($core);
                if ($coreCount > min(self::MAX_QUESTIONS, $coreLimit ?? self::MAX_QUESTIONS)) {
                    return self::invalid('전체 공통 핵심 질문 수는 최대 질문 수를 넘을 수 없습니다. 질문 수나 상한을 조정해 주세요.');
                }
                $criterion['coreQuestions'] = [];
                foreach ($core as $pair) {
                    $question = $pair['question'] ?? null;
                    $followUp = $pair['followUp'] ?? '';
                    if (!is_array($pair) || !self::validText($question, 500) || !is_string($followUp)
                        || ($followUp !== '' && !self::validText($followUp, 500))) {
                        return self::invalid('공통 핵심 질문과 선택한 보충 질문은 각각 500자 이내로 입력해 주세요.');
                    }
                    foreach ([$question, $followUp] as $prompt) {
                        if ($prompt === '') {
                            continue;
                        }
                        $key = self::comparable($prompt);
                        if ($key === '' || isset($prompts[$key])) {
                            return self::invalid('모든 공통 핵심 질문과 보충 질문을 서로 구별할 수 있게 작성해 주세요.');
                        }
                        $prompts[$key] = true;
                    }
                    $criterion['coreQuestions'][] = ['question' => trim($question), 'followUp' => trim($followUp)];
                }
            }
            $criteria[] = $criterion;
        }
        return $criteria;
    }

    public static function settings(array $body, array $criteria): array|WP_Error
    {
        $material = $body['material'] ?? '';
        $enabled = $body['helpEnabled'] ?? false;
        $input = $body['aids'] ?? [];
        if (!is_string($material) || ($material !== '' && !self::validText($material, 100000))) {
            return self::invalid('비공개 학습자료가 너무 깁니다. 자료를 줄여 주세요.');
        }
        if (!is_bool($enabled) || !is_array($input) || !array_is_list($input) || count($input) > 20) {
            return self::invalid('도움말 사용 여부와 승인할 설명 목록(최대 20개)을 확인해 주세요.');
        }
        $private = self::privatePassages($material, $criteria);
        $sentences = self::privateSentences($private);
        $safe = self::checkQuestionText($criteria, $sentences);
        if (is_wp_error($safe)) {
            return $safe;
        }
        $protected = array_map([self::class, 'comparable'], $private);
        $aids = [];
        $terms = [];
        foreach ($input as $aid) {
            if (!self::validText($aid['term'] ?? null, 100) || !self::validText($aid['explanation'] ?? null, 500)) {
                return self::invalid('도움말마다 용어(100자 이내)와 학생에게 공개할 설명(500자 이내)을 입력해 주세요.');
            }
            $term = trim($aid['term']);
            $key = self::comparable($term);
            $explanation = trim($aid['explanation']);
            $public = self::comparable($explanation);
            if ($key === '' || $public === '' || isset($terms[$key])) {
                return self::invalid('도움말 용어와 설명을 확인하고 중복된 용어를 정리해 주세요.');
            }
            foreach ($protected as $text) {
                if (str_contains($text, $public)) {
                    return self::invalid('공개 설명이 비공개 자료 또는 채점 기준과 겹칩니다. 정답을 드러내지 않는 배경 설명을 작성해 주세요.');
                }
            }
            foreach ($sentences as $sentence) {
                if (str_contains($public, $sentence)) {
                    return self::invalid('공개 설명에 비공개 문장이 포함되어 있습니다. 공개할 배경 설명을 다시 확인해 주세요.');
                }
            }
            $terms[$key] = true;
            $aids[] = ['term' => $term, 'explanation' => $explanation];
        }
        return ['material' => trim($material), 'helpEnabled' => $enabled, 'aids' => $aids];
    }

    public const AIMS = ['explain' => '설명', 'justify' => '근거', 'mechanism' => '과정', 'example' => '사례', 'counter' => '반례·한계',
        'transfer' => '다른 상황 적용', 'compare' => '비교', 'decide' => '선택과 이유', 'revise' => '다시 설명'];
    public const MODES = ['fixed', 'hybrid', 'adaptive', 'socratic'];

    /** A distinct policy, never an oversized question-count limit. */
    public static function socraticPolicy(): array
    {
        return ['kind' => 'socratic', 'version' => 1];
    }

    public static function isSocraticPolicy(mixed $value): bool
    {
        return is_array($value) && ($value['kind'] ?? null) === 'socratic' && ($value['version'] ?? null) === 1
            && !array_diff(array_keys($value), ['kind','version']);
    }

    /** An explicit approved-plan option; old plans are never silently rescheduled. */
    public static function socraticPacing(): array
    {
        return ['kind' => 'topic_time', 'version' => 1, 'reviewPercent' => 10];
    }

    public static function isSocraticPacing(mixed $value): bool
    {
        return is_array($value) && ($value['kind'] ?? null) === 'topic_time'
            && ($value['version'] ?? null) === 1 && ($value['reviewPercent'] ?? null) === 10
            && !array_diff(array_keys($value), ['kind', 'version', 'reviewPercent']);
    }

    /** Teacher-approved performance scope and public situations, without a scripted question sequence. */
    public static function socraticPlan(mixed $input, array $criteria, array $standards, string $material, bool $approve = true): array|WP_Error
    {
        if (!is_array($input) || ($input['kind'] ?? null) !== 'socratic' || ($input['version'] ?? null) !== 1
            || array_diff(array_keys($input), ['kind', 'version', 'criteria', 'pacing'])
            || !is_array($input['criteria'] ?? null) || !array_is_list($input['criteria'])
            || count($input['criteria']) !== count($criteria)) {
            return self::invalid('평가 항목마다 소크라테스 문답의 수행 확인 계획을 작성해 주세요.');
        }
        if (array_key_exists('pacing', $input) && !self::isSocraticPacing($input['pacing'])) {
            return self::invalid('주제별 권장 시간과 마지막 재확인 시간의 문답 계획을 확인해 주세요.');
        }
        $known = [];
        foreach ($standards as $standard) {
            $code = is_array($standard) ? trim((string) ($standard['code'] ?? '')) : '';
            if ($approve && ($code === '' || isset($known[$code]) || trim((string) ($standard['text'] ?? '')) === '')) {
                return self::invalid('성취기준의 코드와 내용을 서로 구별되게 입력한 뒤 문답 계획을 승인해 주세요.');
            }
            if ($code !== '') { $known[$code] = true; }
        }
        if ($approve && (!$criteria || !$known)) {
            return self::invalid('평가 기준 단계에서 성취기준과 루브릭을 연결한 뒤 문답 계획을 승인해 주세요.');
        }
        $sentences = self::sentencesFor($material, $criteria);
        $rows = [];
        $covered = [];
        foreach ($criteria as $index => $criterion) {
            $row = $input['criteria'][$index];
            if (!is_array($row) || array_diff(array_keys($row), ['evidence', 'publicContext'])) {
                return self::invalid('수행 확인 계획에는 확인할 수행과 공개 상황만 입력해 주세요. 고정 질문 목록은 사용하지 않습니다.');
            }
            $evidence = $row['evidence'] ?? '';
            $context = $row['publicContext'] ?? '';
            if (!is_string($evidence) || !is_string($context)
                || ($evidence !== '' && !self::validText($evidence, 600)) || ($context !== '' && !self::validText($context, 1200))
                || ($approve && (trim($evidence) === '' || trim($context) === ''))) {
                return self::invalid($criterion['label'] . ' 항목에 확인할 수행(600자)과 학생에게 공개할 상황(1,200자)을 입력해 주세요.');
            }
            if ($context !== '' && self::leaks($context, $sentences)) {
                return self::invalid($criterion['label'] . ' 항목의 공개 상황에 비공개 학습 내용이나 루브릭 문장이 들어 있습니다.');
            }
            $codes = $criterion['standardCodes'] ?? [];
            if ($approve && (!$codes || array_diff($codes, array_keys($known)))) {
                return self::invalid($criterion['label'] . ' 항목을 등록된 성취기준에 연결해 주세요.');
            }
            foreach ($codes as $code) { $covered[$code] = true; }
            foreach ($criterion['levels'] ?? [] as $level) {
                if ($approve && trim((string) ($level['achievementLevel'] ?? '')) === '') {
                    return self::invalid($criterion['label'] . ' 항목의 각 점수 단계에 연결할 성취수준 이름을 입력해 주세요.');
                }
            }
            $rows[] = ['evidence' => trim($evidence), 'publicContext' => trim($context)];
        }
        if ($approve && array_diff_key($known, $covered)) {
            return self::invalid('등록한 모든 성취기준을 하나 이상의 평가 항목에 연결해 주세요.');
        }
        $plan = ['kind' => 'socratic', 'version' => 1, 'criteria' => $rows];
        if (array_key_exists('pacing', $input)) { $plan['pacing'] = self::socraticPacing(); }
        return $plan;
    }
    public const SETTINGS = ['practice' => false, 'reflection' => true, 'publishImmediately' => false, 'revealAfterClose' => false, 'signalThreshold' => 3];

    /** Assessment-level learning goals and achievement standards (as in AI 활동지). */
    public static function goals(array $body): array|WP_Error
    {
        $goals = $body['learningGoals'] ?? [];
        $standards = $body['standards'] ?? [];
        if (!is_array($goals) || !array_is_list($goals) || count($goals) > 20 || !is_array($standards) || !array_is_list($standards) || count($standards) > 20) {
            return self::invalid('학습 목표와 성취기준은 각각 20개까지 적을 수 있습니다.');
        }
        $cleanGoals = [];
        foreach ($goals as $goal) {
            if (!is_string($goal) || ($goal !== '' && !self::validText($goal, 300))) {
                return self::invalid('학습 목표는 300자 이내로 적어 주세요.');
            }
            if (trim($goal) !== '') {
                $cleanGoals[] = trim($goal);
            }
        }
        $cleanStandards = [];
        foreach ($standards as $standard) {
            $code = is_array($standard) ? ($standard['code'] ?? '') : null;
            $text = is_array($standard) ? ($standard['text'] ?? '') : null;
            if (!is_string($code) || !is_string($text) || mb_strlen($code, 'UTF-8') > 40 || ($text !== '' && !self::validText($text, 300))) {
                return self::invalid('성취기준은 코드 40자, 내용 300자 이내로 적어 주세요.');
            }
            if (trim($text) !== '') {
                $cleanStandards[] = ['code' => trim($code), 'text' => trim($text)];
            }
        }
        return ['learningGoals' => $cleanGoals, 'standards' => $cleanStandards];
    }

    /** Comparable private sentences: materials, content statements and level descriptions. */
    public static function sentencesFor(string $material, array $criteria): array
    {
        return self::privateSentences(self::privatePassages($material, $criteria));
    }

    /** True when a public text contains one of the private sentences. */
    public static function leaks(string $text, array $sentences): bool
    {
        $public = self::comparable($text);
        foreach ($sentences as $sentence) {
            if (str_contains($public, $sentence)) {
                return true;
            }
        }
        return false;
    }

    public static function same(string $a, string $b): bool
    {
        return self::comparable($a) !== '' && self::comparable($a) === self::comparable($b);
    }

    /** Assessment options. Unknown keys are dropped and missing keys take their defaults. */
    public static function assessmentSettings(mixed $input, array $current = []): array|WP_Error
    {
        if (!is_array($input)) {
            return self::invalid('응시 설정을 다시 확인해 주세요.');
        }
        $settings = array_intersect_key($current, self::SETTINGS) + self::SETTINGS;
        foreach (self::SETTINGS as $key => $default) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if (is_bool($default) ? !is_bool($value) : (!is_int($value) || $value < 1 || $value > 20)) {
                return self::invalid('응시 설정을 다시 확인해 주세요.');
            }
            $settings[$key] = $value;
        }
        return $settings;
    }

    /**
     * Interview design for adaptive and hybrid modes: per criterion the targets every student must reach,
     * the approved opening questions and the teacher-checked misconceptions it may challenge.
     */
    public static function blueprint(mixed $input, array $criteria, array $units, string $material, string $mode): array|WP_Error
    {
        if (!is_array($input) || !array_is_list($input['criteria'] ?? null) || count($input['criteria']) !== count($criteria)) {
            return self::invalid('항목마다 확인 목표를 정해 주세요.');
        }
        $known = array_column($units, 'kind', 'id');
        $sentences = self::sentencesFor($material, $criteria);
        $rows = [];
        $total = 0;
        foreach ($criteria as $index => $criterion) {
            $row = $input['criteria'][$index];
            $targets = is_array($row) ? ($row['targets'] ?? null) : null;
            if (!is_array($targets) || !array_is_list($targets) || !$targets || count($targets) > 4) {
                return self::invalid($criterion['label'] . ' 항목에 확인 목표를 1~4개 정해 주세요.');
            }
            $cleanTargets = [];
            foreach ($targets as $number => $target) {
                $aim = is_array($target) ? ($target['aim'] ?? null) : null;
                $linked = is_array($target) ? ($target['units'] ?? []) : null;
                $evidence = is_array($target) ? ($target['evidence'] ?? '') : null;
                if (!is_string($aim) || !isset(self::AIMS[$aim]) || !is_array($linked) || !array_is_list($linked) || count($linked) > 6
                    || !is_string($evidence) || mb_strlen($evidence, 'UTF-8') > 200) {
                    return self::invalid($criterion['label'] . ' 항목의 확인 목표를 다시 확인해 주세요.');
                }
                foreach ($linked as $unit) {
                    if (!is_string($unit) || !isset($known[$unit])) {
                        return self::invalid($criterion['label'] . ' 항목의 확인 목표에 1단계에 없는 학습 내용이 있습니다.');
                    }
                }
                $cleanTargets[] = ['id' => 'c' . ($index + 1) . 't' . ($number + 1), 'aim' => $aim, 'units' => array_values(array_unique($linked)),
                    'evidence' => trim($evidence)];
            }
            $total += count($cleanTargets);
            $openers = [];
            foreach (($row['openers'] ?? []) as $opener) {
                if (!is_string($opener) || trim($opener) === '') {
                    continue;
                }
                if (mb_strlen($opener, 'UTF-8') > 300) {
                    return self::invalid('시작 질문은 300자 이내로 적어 주세요.');
                }
                if (self::leaks($opener, $sentences)) {
                    return self::invalid('시작 질문에 비공개 자료나 학습 내용의 문장이 들어 있습니다. 학생이 직접 답할 수 있게 고쳐 주세요.');
                }
                $openers[] = trim($opener);
            }
            if ($mode === 'adaptive' && !$openers) {
                return self::invalid($criterion['label'] . ' 항목에 시작 질문을 하나 이상 적어 주세요.');
            }
            $misconceptions = [];
            foreach (($row['misconceptions'] ?? []) as $unit) {
                if (!is_string($unit) || ($known[$unit] ?? '') !== 'misconception') {
                    return self::invalid('대응할 오개념은 1단계의 흔한 오개념에서 고르세요.');
                }
                $misconceptions[] = $unit;
            }
            $rows[] = ['targets' => $cleanTargets, 'openers' => array_slice($openers, 0, 3), 'misconceptions' => array_values(array_unique($misconceptions))];
        }
        return ['criteria' => $rows, 'targets' => $total];
    }

    private static function privatePassages(string $material, array $criteria): array
    {
        $passages = [$material];
        foreach ($criteria as $criterion) {
            array_push($passages, ...array_column($criterion['levels'], 'description'));
        }
        return $passages;
    }

    private static function privateSentences(array $passages): array
    {
        $sentences = [];
        foreach ($passages as $passage) {
            foreach (preg_split('/[.!?。！？\r\n]+/u', $passage, -1, PREG_SPLIT_NO_EMPTY) as $sentence) {
                $text = self::comparable($sentence);
                if (mb_strlen($text, 'UTF-8') >= 8) {
                    $sentences[] = $text;
                }
            }
        }
        return $sentences;
    }

    public static function validateQuestions(string $material, array $criteria): bool|WP_Error
    {
        return self::checkQuestionText($criteria, self::privateSentences(self::privatePassages($material, $criteria)));
    }

    private static function checkQuestionText(array $criteria, array $sentences): bool|WP_Error
    {
        foreach ($criteria as $criterion) {
            foreach ($criterion['coreQuestions'] ?? [] as $pair) {
                foreach ($pair as $prompt) {
                    $public = self::comparable($prompt);
                    foreach ($sentences as $sentence) {
                        if (str_contains($public, $sentence)) {
                            return self::invalid('공통 또는 보충 질문에 비공개 학습자료나 판정 기준의 문장이 들어 있습니다. 학생이 직접 답할 수 있게 질문을 고쳐 주세요.');
                        }
                    }
                }
            }
        }
        return true;
    }

    public static function comparable(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[\p{Z}\p{P}\s]+/u', '', $text), 'UTF-8');
    }
}
