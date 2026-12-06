<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use WP_Error;

/**
 * AI drafts for the authoring steps. Every result is a proposal returned to the teacher's screen; nothing
 * is saved until the teacher confirms the step. Each field is validated here before it reaches the screen.
 */
final class AuthoringAI
{
    private static function failed(): WP_Error
    {
        return new WP_Error('essay_ai_draft', 'AI 초안을 만들지 못했습니다. 잠시 후 다시 시도하거나 직접 입력해 주세요.', ['status' => 503]);
    }

    private static function unavailable(): WP_Error
    {
        return new WP_Error('essay_ai_unavailable', 'AI 작업이 배정되지 않았습니다. 관리자에게 AI 작업 배정을 요청하거나 직접 입력해 주세요.', ['status' => 409]);
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/[ \t]+/u', ' ', $value));
        return $value === '' || mb_strlen($value, 'UTF-8') > $max || preg_match('//u', $value) !== 1 ? null : $value;
    }

    private static function squash(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', $text);
    }

    /** Whether a quote appears in the named material, ignoring whitespace differences. */
    public static function quoted(array $materials, string $name, string $quote): bool
    {
        $needle = self::squash($quote);
        if (mb_strlen($needle, 'UTF-8') < 4) {
            return false;
        }
        foreach ($materials as $material) {
            if ($material['name'] === $name && str_contains(self::squash($material['text']), $needle)) {
                return true;
            }
        }
        return false;
    }

    private static function string(int $max): array
    {
        return ['type' => 'string', 'maxLength' => $max];
    }

    private static function authoringSubject(array $policy): array
    {
        $input = isset($policy['tone']) ? TeacherPersona::subject($policy) : [];
        return ['input' => $input, 'guide' => $input ? ' subject 교과를 담당하는 교사의 관점에서 자료의 용어를 일관되게 사용하세요. 주어진 자료, 목표, 기준 밖의 지식이나 수행을 추가하지 마세요.' : ''];
    }

    /** Step 1: content units read from the materials. Each unit cites the material sentence it came from. */
    public static function extractUnits(array $row): array|WP_Error
    {
        if (!InterviewAI::available()) {
            return self::unavailable();
        }
        $content = Authoring::content($row);
        if (!$content['materials']) {
            return new WP_Error('essay_invalid', '먼저 학습 자료를 넣고 저장해 주세요.', ['status' => 400]);
        }
        $names = array_column($content['materials'], 'name');
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['units'], 'properties' => [
            'units' => ['type' => 'array', 'maxItems' => 24, 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['kind', 'title', 'statement', 'core', 'material', 'quote'], 'properties' => [
                    'kind' => ['type' => 'string', 'enum' => array_keys(AssignmentInput::UNIT_KINDS)],
                    'title' => self::string(60), 'statement' => self::string(300), 'core' => ['type' => 'boolean'],
                    'material' => ['type' => 'string', 'enum' => [...$names, '']], 'quote' => self::string(300)]]]]];
        $guide = '교사가 준 materials에서 학생이 이해해야 할 학습 내용을 단위로 나누세요. 개념(concept)은 뜻, 원리·인과(principle)는 까닭, 과정(process)은 순서, 사례(example)는 구체적 예, 용어(term)는 선수 낱말, 흔한 오개념(misconception)은 학생이 자주 잘못 생각하는 내용과 바른 이해입니다. '
            . 'statement는 정답 판단의 기준이 되는 한두 문장이며 자료에 근거해야 합니다. quote에는 그 근거가 되는 자료 원문을 글자 그대로 연속해서 옮기고 material에 자료 이름을 적으세요. 자료에 없는 내용은 만들지 마세요. 오개념만 자료 밖에서 올 수 있으며 그때 material과 quote는 빈 문자열입니다. '
            . '수업에서 가장 중요한 단위만 core를 true로 하세요. outOfScope에 적힌 내용과 existing에 이미 있는 제목은 다시 만들지 마세요.';
        try {
            $subject = self::authoringSubject(Store::policy($row));
            $output = InterviewAI::ask('extract_units', $guide . $subject['guide'], $schema, ['topic' => $row['topic'], 'materials' => $content['materials'],
                'outOfScope' => $content['outOfScope'], 'existing' => array_column($content['units'], 'title')] + $subject['input']);
        } catch (\Throwable) {
            return self::failed();
        }
        $units = [];
        $seen = array_map([AssignmentInput::class, 'comparable'], array_column($content['units'], 'title'));
        foreach ($output['units'] ?? [] as $unit) {
            $title = self::text($unit['title'] ?? null, 120);
            $statement = self::text($unit['statement'] ?? null, 500);
            $kind = $unit['kind'] ?? null;
            if ($title === null || $statement === null || !is_string($kind) || !isset(AssignmentInput::UNIT_KINDS[$kind])
                || in_array(AssignmentInput::comparable($title), $seen, true)) {
                continue;
            }
            $seen[] = AssignmentInput::comparable($title);
            $quote = is_string($unit['quote'] ?? null) ? trim($unit['quote']) : '';
            $material = is_string($unit['material'] ?? null) ? $unit['material'] : '';
            $found = $quote !== '' && self::quoted($content['materials'], $material, $quote);
            $units[] = ['kind' => $kind, 'title' => $title, 'statement' => $statement, 'core' => ($unit['core'] ?? false) === true && $kind !== 'term',
                'public' => false, 'checked' => false, 'source' => $found ? ['material' => $material, 'quote' => mb_substr($quote, 0, 400, 'UTF-8')] : null,
                'sourceMissing' => !$found && $kind !== 'misconception'];
        }
        return ['units' => $units];
    }

    /** Step 2: criteria drafted from the confirmed content. Levels must form a valid rubric. */
    public static function draftRubric(array $row): array|WP_Error
    {
        if (!InterviewAI::available()) {
            return self::unavailable();
        }
        $units = array_values(array_filter(Authoring::content($row)['units'], static fn (array $unit): bool => !$unit['public']));
        if (!$units) {
            return new WP_Error('essay_invalid', '1단계에 학습 내용을 적으면 초안을 만들 수 있습니다.', ['status' => 400]);
        }
        $ids = array_column($units, 'id');
        $policy = Store::policy($row);
        $socratic = ($row['mode'] ?? 'fixed') === 'socratic';
        $codes = array_values(array_filter(array_column($policy['standards'] ?? [], 'code'), static fn ($code): bool => is_string($code) && trim($code) !== ''));
        if ($socratic && !$codes) {
            return new WP_Error('essay_invalid', '성취기준 코드와 내용을 입력한 뒤 루브릭 초안을 만들어 주세요.', ['status'=>400]);
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['criteria'], 'properties' => [
            'criteria' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 4, 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['label', 'goal', 'units', 'levels'], 'properties' => [
                    'label' => self::string(40), 'goal' => self::string(200),
                    'units' => ['type' => 'array', 'maxItems' => 6, 'items' => ['type' => 'string', 'enum' => $ids]],
                    'levels' => ['type' => 'array', 'minItems' => 3, 'maxItems' => 4, 'items' => ['type' => 'object', 'additionalProperties' => false,
                        'required' => ['score', 'description'], 'properties' => ['score' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                            'description' => self::string(300)]]]]]]]];
        $guide = '구술평가 루브릭 초안을 만드세요. units 중 core 단위를 중심으로 항목을 1~4개 정합니다. label은 학생에게 공개되는 짧은 평가 항목 이름, goal은 이 항목의 평가 방법(학생이 문답에서 보여야 할 수행)입니다. learningGoals와 standards가 있으면 그것을 기준으로 항목을 나누세요. '
            . 'levels는 서로 다른 점수의 3~4단계입니다. '
            . ($socratic ? '미관찰과 능력 미달을 같은 수행으로 쓰지 마세요. 시간 종료 때 확인이 부족한 항목에는 교사가 고른 기본점수를 별도로 적용하므로 description은 실제로 관찰한 수행을 설명합니다. '
                : '0점은 해당 기준의 수행이 아직 드러나지 않은 단계입니다. ')
            . '일부를 이해했거나 설명 중 바로잡은 학생이 어느 단계에 해당하는지 구별할 수 있게 각 description을 학생 발언에서 관찰할 수 있는 수행으로 쓰세요. 연결된 단위의 statement를 기준으로 삼고 말의 길이나 유창함으로 점수를 나누지 마세요.';
        if ($socratic) {
            $schema['properties']['criteria']['items']['required'][] = 'standardCodes';
            $schema['properties']['criteria']['items']['properties']['standardCodes'] = ['type'=>'array', 'minItems'=>1,
                'maxItems'=>count($codes), 'items'=>['type'=>'string', 'enum'=>$codes]];
            $schema['properties']['criteria']['items']['properties']['levels']['items']['required'][] = 'achievementLevel';
            $schema['properties']['criteria']['items']['properties']['levels']['items']['properties']['achievementLevel'] = self::string(40);
            $guide .= ' standardCodes는 항목과 연결되는 등록 성취기준 코드입니다. achievementLevel은 해당 수행과 연결되는 성취수준 이름입니다. 제공된 공식 수준 이름이 있을 때만 그 이름을 쓰며, 공식 수준 설명이 없으면 초안 수준 이름으로 표시하고 공식 A–E를 지어내지 마세요. 모든 등록 성취기준을 적어도 한 항목에서 다루세요.';
        }
        try {
            $policy = Store::policy($row);
            $subject = self::authoringSubject($policy);
            $output = InterviewAI::ask('draft_rubric', $guide . $subject['guide'], $schema, ['topic' => $row['topic'], 'units' => $units,
                'learningGoals' => $policy['learningGoals'] ?? [], 'standards' => $policy['standards'] ?? []] + $subject['input']);
        } catch (\Throwable) {
            return self::failed();
        }
        $criteria = [];
        $labels = [];
        foreach ($output['criteria'] ?? [] as $item) {
            $label = self::text($item['label'] ?? null, 120);
            $goal = self::text($item['goal'] ?? null, 300);
            if ($label === null || $goal === null || isset($labels[AssignmentInput::comparable($label)])) {
                continue;
            }
            $levels = [];
            foreach ($item['levels'] ?? [] as $level) {
                $description = self::text($level['description'] ?? null, 500);
                $score = $level['score'] ?? null;
                if ($description !== null && is_int($score) && $score >= 0 && $score <= 100 && !isset($levels[$score])) {
                    $levels[$score] = ['score' => $score, 'description' => $description];
                    if ($socratic) { $levels[$score]['achievementLevel'] = self::text($level['achievementLevel'] ?? null, 40) ?? ''; }
                }
            }
            if (count($levels) < 2) {
                continue;
            }
            ksort($levels);
            $labels[AssignmentInput::comparable($label)] = true;
            $criteria[] = ['label' => $label, 'goal' => $goal, 'units' => array_values(array_intersect(array_unique($item['units'] ?? []), $ids)),
                'levels' => array_values($levels), 'unobservedScore' => array_key_first($levels)]
                + ($socratic ? ['standardCodes'=>array_values(array_intersect(is_array($item['standardCodes'] ?? null) ? $item['standardCodes'] : [], $codes))] : []);
        }
        $checked = $criteria ? AssignmentInput::rubric($criteria) : null;
        return $checked === null || is_wp_error($checked) ? self::failed() : ['rubric' => $checked];
    }

    /** A teacher-reviewed exploration scope; the runtime generates each actual question. */
    public static function socraticPlan(array $row): array|WP_Error
    {
        if (!InterviewAI::available()) { return self::unavailable(); }
        $policy = Store::policy($row);
        $criteria = $policy['criteria'];
        if (!$criteria) { return new WP_Error('essay_invalid', '성취기준과 루브릭을 먼저 확정해 주세요.', ['status'=>400]); }
        $schema = ['type'=>'object', 'additionalProperties'=>false, 'required'=>['criteria'], 'properties'=>[
            'criteria'=>['type'=>'array', 'minItems'=>count($criteria), 'maxItems'=>count($criteria),
                'items'=>['type'=>'object', 'additionalProperties'=>false, 'required'=>['evidence','publicContext'], 'properties'=>[
                    'evidence'=>self::string(600), 'publicContext'=>self::string(1200)]]]]];
        $guide = '교사가 검토할 성취기준 기반 문답 탐색 계획을 만드세요. criteria 순서대로 확인할 수행 범위(evidence)와 학생에게 공개해도 되는 짧은 상황(publicContext)을 작성합니다. '
            . '학생에게 물을 질문 문장이나 질문 개수·순서는 정하지 마세요. 실제 질문은 학생의 발언과 부족한 근거를 보고 문답 엔진이 결정합니다. '
            . 'publicContext에는 관찰 가능한 상황과 조건만 쓰고 정답, 해결 방법, 개념 설명, 비공개 자료나 루브릭 문장을 옮기지 마세요. '
            . 'evidence는 성취기준과 등록된 수준별 수행을 확인하기 위한 교사용 범위이며 학생의 성취를 이미 관찰했다고 쓰지 마세요.';
        try {
            $subject = self::authoringSubject($policy);
            $output = InterviewAI::ask('socratic_plan', $guide . $subject['guide'], $schema,
                ['topic'=>$row['topic'], 'standards'=>$policy['standards'] ?? [], 'criteria'=>$criteria,
                 'units'=>Authoring::content($row)['units']] + $subject['input']);
        } catch (\Throwable) { return self::failed(); }
        $plan = AssignmentInput::socraticPlan(['kind'=>'socratic','version'=>1,'criteria'=>$output['criteria'] ?? [],
            'pacing'=>AssignmentInput::socraticPacing()],
            $criteria, $policy['standards'] ?? [], $policy['material'], false);
        return is_wp_error($plan) ? $plan : ['blueprint'=>$plan];
    }

    /** Step 3: targets every student must reach, opening questions and misconceptions to challenge. */
    public static function blueprint(array $row, string $mode): array|WP_Error
    {
        if (!InterviewAI::available()) {
            return self::unavailable();
        }
        $policy = Store::policy($row);
        $content = Authoring::content($row);
        $units = array_values(array_filter($content['units'], static fn (array $unit): bool => !$unit['public']));
        $ids = array_column($units, 'id');
        $misconceptions = array_column(array_filter($units, static fn (array $unit): bool => $unit['kind'] === 'misconception'), 'id');
        $criteria = array_map(static fn (array $criterion, int $index): array => ['id' => $index + 1, 'label' => $criterion['label'],
            'goal' => $criterion['goal'] ?? '', 'units' => $criterion['units'] ?? [], 'levels' => $criterion['levels'],
            'teacherQuestions' => array_column($criterion['coreQuestions'] ?? [], 'question')], $policy['criteria'], array_keys($policy['criteria']));
        $count = count($criteria);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['criteria'], 'properties' => [
            'criteria' => ['type' => 'array', 'minItems' => $count, 'maxItems' => $count, 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['targets', 'openers', 'misconceptions'], 'properties' => [
                    'targets' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => ['type' => 'object', 'additionalProperties' => false,
                        'required' => ['aim', 'units', 'evidence'], 'properties' => [
                            'aim' => ['type' => 'string', 'enum' => array_keys(AssignmentInput::AIMS)],
                            'units' => ['type' => 'array', 'maxItems' => 4, 'items' => ['type' => 'string', 'enum' => $ids ?: ['u0']]],
                            'evidence' => self::string(150)]]],
                    'openers' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => self::string(200)],
                    'misconceptions' => ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string', 'enum' => $misconceptions ?: ['none']]]]]]]];
        $guide = '소크라테스식 구술평가의 설계도를 만드세요. 항목(criteria)마다 모든 학생이 거쳐야 할 확인 목표(targets)를 1~3개 정합니다. aim은 explain(자기 말로 설명), justify(근거), mechanism(과정), example(사례), counter(반례·한계), transfer(다른 상황 적용), compare(비교), decide(선택과 이유), revise(다시 설명) 중 하나이고, '
            . 'units는 그 목표가 확인하는 학습 내용, evidence는 학생 발언에서 무엇이 보이면 충족인지입니다. openers는 그 항목을 시작하는 질문 후보로, 공개 주제(topic)의 상황만 사용하고 정답·용어 정의·자료 문장을 넣지 마세요. 한 문장 질문으로 끝에 물음표를 쓰세요. '
            . '상황 설명에는 판단에 필요한 조건을 주되, 학생이 스스로 찾아내거나 설명해야 할 답까지 먼저 주지 마세요. 기준이 선택과 이유를 함께 요구할 때는 그 목표의 evidence에 둘을 명시하고, 해당 발문에서 까닭도 말할 기회를 주세요. 식별·선택만 평가하는 목표에는 이유를 덧붙이지 마세요. '
            . 'misconceptions에는 이 항목에서 드러날 수 있는 오개념 단위만 고르세요(없으면 빈 배열).';
        try {
            $subject = self::authoringSubject($policy);
            $output = InterviewAI::ask('blueprint', $guide . $subject['guide'], $schema, ['topic' => $row['topic'], 'units' => $units, 'criteria' => $criteria,
                'learningGoals' => $policy['learningGoals'] ?? [],
                'outOfScope' => $content['outOfScope'], 'mode' => $mode] + $subject['input']);
        } catch (\Throwable) {
            return self::failed();
        }
        $sentences = AssignmentInput::sentencesFor($policy['material'], $policy['criteria']);
        $rows = [];
        foreach ($policy['criteria'] as $index => $criterion) {
            $item = $output['criteria'][$index] ?? [];
            $targets = [];
            foreach ($item['targets'] ?? [] as $target) {
                $aim = $target['aim'] ?? null;
                if (is_string($aim) && isset(AssignmentInput::AIMS[$aim])) {
                    $targets[] = ['aim' => $aim, 'units' => array_values(array_intersect(array_unique($target['units'] ?? []), $ids)),
                        'evidence' => self::text($target['evidence'] ?? '', 200) ?? ''];
                }
            }
            if (!$targets) {
                $targets[] = ['aim' => 'explain', 'units' => array_values(array_intersect($criterion['units'] ?? [], $ids)), 'evidence' => ''];
            }
            $openers = [];
            foreach ($item['openers'] ?? [] as $opener) {
                $opener = self::text($opener, 300);
                if ($opener !== null && str_contains($opener, '?') && !AssignmentInput::leaks($opener, $sentences)) {
                    $openers[] = $opener;
                }
            }
            if (!$openers) {
                $openers[] = AdaptiveAI::template('explain', $row['topic']);
            }
            $rows[] = ['targets' => array_slice($targets, 0, 4), 'openers' => array_slice($openers, 0, 3),
                'misconceptions' => array_values(array_intersect(array_unique($item['misconceptions'] ?? []), $misconceptions))];
        }
        return ['blueprint' => ['criteria' => $rows]];
    }

    /** One figure read by a vision model: a description for the engine and proposed content units. */
    public static function describeFigure(array $row, array $figure, string $mime, string $data, string $pageText): array|WP_Error
    {
        if (!InterviewAI::imagesSupported()) {
            return new WP_Error('essay_ai_images', 'OJ Platform이 이미지를 AI에 전달하지 못합니다. OJ Platform 2.5.31 이상으로 업데이트하거나 설명을 직접 적어 주세요.', ['status' => 409]);
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'description', 'units'], 'properties' => [
            'title' => self::string(60), 'description' => self::string(1200),
            'units' => ['type' => 'array', 'maxItems' => 6, 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['kind', 'title', 'statement', 'core'], 'properties' => [
                    'kind' => ['type' => 'string', 'enum' => array_keys(AssignmentInput::UNIT_KINDS)], 'title' => self::string(60),
                    'statement' => self::string(300), 'core' => ['type' => 'boolean']]]]]];
        $guide = $figure['kind'] === 'page'
            ? '이미지는 교재 한 쪽입니다. 이 쪽의 글은 pageText로 이미 있으니 다시 옮기지 말고, 표·그래프·그림·도식만 읽어 정리하세요. 표는 행과 열의 이름과 값을, 그래프는 축·단위·값·추세를 빠짐없이 글로 적으세요.'
            : '이미지는 교재에 실린 그림 하나입니다. 그림이 보여 주는 대상·과정·관계를 글로 정리하고, 그림 안의 글자·라벨·숫자도 옮기세요.';
        $guide .= ' title은 짧은 그림 제목, description은 학생 답을 판단할 때 쓸 수 있도록 사실만 정리한 설명입니다. 보이지 않는 내용은 지어내지 마세요. units에는 이 그림에서 학생이 이해해야 할 학습 내용을 제안하세요(없으면 빈 배열).';
        try {
            $output = InterviewAI::ask('describe_figure', $guide, $schema, ['topic' => $row['topic'], 'pageText' => $pageText, 'page' => (int) $figure['page']],
                null, [['mime' => $mime, 'data' => $data]]);
        } catch (\Throwable) {
            return self::failed();
        }
        $description = self::text($output['description'] ?? null, 2000);
        if ($description === null) {
            return self::failed();
        }
        $units = [];
        foreach ($output['units'] ?? [] as $unit) {
            $title = self::text($unit['title'] ?? null, 120);
            $statement = self::text($unit['statement'] ?? null, 500);
            $kind = $unit['kind'] ?? null;
            if ($title !== null && $statement !== null && is_string($kind) && isset(AssignmentInput::UNIT_KINDS[$kind])) {
                $units[] = ['kind' => $kind, 'title' => $title, 'statement' => $statement, 'core' => ($unit['core'] ?? false) === true && $kind !== 'term',
                    'public' => false, 'checked' => false, 'source' => null, 'sourceMissing' => false];
            }
        }
        return ['title' => self::text($output['title'] ?? null, 120) ?? $figure['title'], 'description' => $description, 'units' => $units];
    }

    /** Five-line class summary from aggregate counts only. Names and answers are never sent. */
    public static function summary(array $row, array $analysis): array|WP_Error
    {
        if (!InterviewAI::available()) {
            return self::unavailable();
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['lines'], 'properties' => [
            'lines' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => self::string(160)]]];
        $guide = '반 전체 구술평가 집계만 보고 다음 수업을 위한 요약을 최대 다섯 줄로 쓰세요. 어떤 학습 내용을 많이 이해했고 어디서 오개념이 많았는지, 다음 수업에서 무엇을 다시 다루면 좋을지 구체적으로 적으세요. 학생 개인을 언급하지 마세요.';
        $input = ['topic' => $row['topic'], 'students' => $analysis['students'], 'units' => array_map(static fn (array $unit): array => [
            'title' => $unit['title'], 'kind' => $unit['kind'], 'counts' => $unit['counts']], $analysis['units']),
            'misconceptions' => array_map(static fn (array $item): array => ['title' => $item['title'], 'students' => $item['students']], $analysis['misconceptions']),
            'criteria' => array_map(static fn (array $item): array => ['label' => $item['label'], 'max' => $item['max'], 'average' => $item['average']], $analysis['criteria'])];
        try {
            $output = InterviewAI::ask('class_summary', $guide, $schema, $input);
        } catch (\Throwable) {
            return self::failed();
        }
        $lines = array_values(array_filter(array_map(static fn ($line) => self::text($line, 200), $output['lines'] ?? [])));
        return $lines ? ['lines' => array_slice($lines, 0, 5)] : self::failed();
    }
}
