<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Assessment;

use DomainException;

/** Fixed-point rubric rules shared by teacher, imported, and AI-adopted drafts. */
final class RubricGrading
{
    private const SCALE = 10000;

    public static function units(mixed $value, string $label = '점수', bool $positive = false): int
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value))
            || (is_string($value) && !preg_match('/^\d+(?:\.\d{1,4})?$/D', $value))
            || !is_numeric($value) || !is_finite((float) $value)) {
            throw new DomainException($label.'는 소수 넷째 자리 이내의 숫자로 입력하세요.');
        }
        $number = (float) $value;
        $units = (int) round($number * self::SCALE);
        if ($number < 0 || $number > 100000000 || ($positive && $units <= 0)
            || abs($number - $units / self::SCALE) > 0.0000001) {
            throw new DomainException($label.'의 범위와 소수 자릿수를 확인하세요.');
        }
        return $units;
    }

    public static function number(int $units): int|float
    {
        return $units % self::SCALE === 0 ? intdiv($units, self::SCALE) : $units / self::SCALE;
    }

    public static function text(mixed $value, int $limit, string $label, bool $required = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit || str_contains($value, "\0")) {
            throw new DomainException($label.'의 형식과 길이를 확인하세요.');
        }
        $value = trim($value);
        if ($required && $value === '') { throw new DomainException($label.'를 입력하세요.'); }
        return $value;
    }

    private static function identifier(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $value)) {
            throw new DomainException('루브릭 항목과 등급의 식별자를 확인하세요.');
        }
        return $value;
    }

    public static function definition(array $input): array
    {
        $criteria = $input['criteria'] ?? null;
        if (!is_array($criteria) || !array_is_list($criteria) || !$criteria || count($criteria) > 400) {
            throw new DomainException('루브릭 항목을 1~400개 등록하세요.');
        }
        $clean = []; $seen = []; $total = 0;
        foreach ($criteria as $criterion) {
            if (!is_array($criterion)) { throw new DomainException('루브릭 항목 형식을 확인하세요.'); }
            $id = self::identifier($criterion['id'] ?? null);
            if (isset($seen[$id])) { throw new DomainException('루브릭 항목 식별자가 중복되었습니다.'); }
            $seen[$id] = true;
            $maximum = self::units($criterion['maximum'] ?? null, '항목 만점');
            $rule = $criterion['rule'] ?? 'fixed';
            if (!in_array($rule, ['fixed', 'range'], true)) { throw new DomainException('점수 입력 규칙을 확인하세요.'); }
            $levels = []; $levelIds = [];
            $inputLevels = $criterion['levels'] ?? [];
            if (!is_array($inputLevels) || !array_is_list($inputLevels)) { throw new DomainException('수행 등급 목록 형식을 확인하세요.'); }
            foreach ($inputLevels as $level) {
                if (!is_array($level)) { throw new DomainException('수행 등급 형식을 확인하세요.'); }
                $levelId = self::identifier($level['id'] ?? null);
                $score = self::units($level['score'] ?? null);
                if (isset($levelIds[$levelId]) || $score > $maximum) {
                    throw new DomainException('등급 식별자·허용 점수·항목 만점을 확인하세요.');
                }
                $levelIds[$levelId] = true;
                $levels[] = ['id'=>$levelId, 'label'=>self::text($level['label'] ?? '', 160, '등급 이름', true),
                    'score'=>self::number($score), 'description'=>self::text($level['description'] ?? '', 4000, '수행 수준 설명')];
            }
            if (($rule === 'fixed' && (!$levels || count($levels) > 30)) || ($rule === 'range' && $levels)) {
                throw new DomainException('고정 등급 점수 또는 명시한 연속 범위 중 한 규칙을 사용하세요.');
            }
            $step = $rule === 'range' ? self::units($criterion['step'] ?? null, '점수 간격', true) : 1;
            if ($rule === 'range' && $step > $maximum) { throw new DomainException('점수 간격이 만점보다 큽니다.'); }
            $clean[] = ['id'=>$id, 'title'=>self::text($criterion['title'] ?? '', 200, '항목 이름', true),
                'maximum'=>self::number($maximum), 'rule'=>$rule, 'step'=>self::number($step),
                'required'=>($criterion['required'] ?? true) === true,
                'evidenceRequired'=>($criterion['evidenceRequired'] ?? true) === true, 'levels'=>$levels];
            $total += $maximum;
            if ($total > 100000000 * self::SCALE) { throw new DomainException('루브릭 총점 한도를 넘었습니다.'); }
        }
        if (isset($input['maximum']) && self::units($input['maximum']) !== $total) {
            throw new DomainException('루브릭 총점과 항목 만점 합계가 다릅니다.');
        }
        return ['schema'=>'ojp.rubric.v1', 'version'=>self::text((string) ($input['version'] ?? '1'), 100, '루브릭 판', true),
            'maximum'=>self::number($total), 'criteria'=>$clean];
    }

    public static function grade(array $definition, array $input, bool $complete = false): array
    {
        $definition = self::definition($definition);
        $known = array_fill_keys(array_column($definition['criteria'], 'id'), true);
        if (array_diff_key($input, $known)) { throw new DomainException('이 루브릭에 없는 항목 점수가 포함되었습니다.'); }
        $rows = []; $missing = []; $missingEvidence = []; $total = 0; $graded = 0;
        foreach ($definition['criteria'] as $criterion) {
            $id = $criterion['id']; $value = $input[$id] ?? null;
            if ($value !== null && !is_array($value)) { throw new DomainException('항목별 채점 입력 형식을 확인하세요.'); }
            if ($value === null || $value === [] || ($value['ungraded'] ?? false) === true) {
                if ($criterion['required']) { $missing[] = $id; }
                $rows[] = ['id'=>$id, 'title'=>$criterion['title'], 'score'=>null, 'maximum'=>$criterion['maximum'],
                    'level'=>null, 'evidence'=>'', 'source'=>'teacher'];
                continue;
            }
            if (!is_array($value) || array_diff_key($value, array_flip(['level','score','evidence','source','ungraded']))) {
                throw new DomainException('항목별 채점 입력 형식을 확인하세요.');
            }
            $levelId = null;
            if ($criterion['rule'] === 'fixed') {
                $levelId = $value['level'] ?? null;
                $levels = array_column($criterion['levels'], null, 'id');
                if (!is_string($levelId) || !isset($levels[$levelId])) { throw new DomainException($criterion['title'].'의 수행 등급을 선택하세요.'); }
                $score = self::units($levels[$levelId]['score']);
                if (array_key_exists('score', $value) && self::units($value['score']) !== $score) {
                    throw new DomainException('선택한 등급과 입력 점수가 다릅니다.');
                }
            } else {
                if (isset($value['level']) && $value['level'] !== '') { throw new DomainException('연속 범위 항목은 허용 점수로 채점하세요.'); }
                $score = self::units($value['score'] ?? null);
                if ($score % self::units($criterion['step']) !== 0) { throw new DomainException('허용된 점수 간격으로 입력하세요.'); }
            }
            if ($score > self::units($criterion['maximum'])) { throw new DomainException('항목 만점을 넘는 점수입니다.'); }
            $evidence = self::text($value['evidence'] ?? '', 4000, '채점 근거');
            if ($criterion['evidenceRequired'] && $evidence === '') { $missingEvidence[] = $id; }
            $source = $value['source'] ?? 'teacher';
            if (!in_array($source, ['teacher','ai-adopted','engine'], true)) { throw new DomainException('채점 출처를 확인하세요.'); }
            $rows[] = ['id'=>$id, 'title'=>$criterion['title'], 'score'=>self::number($score), 'maximum'=>$criterion['maximum'],
                'level'=>$levelId, 'evidence'=>$evidence, 'source'=>$source];
            $total += $score; ++$graded;
        }
        if ($complete && ($missing || $missingEvidence || $graded === 0)) { throw new DomainException('필수 항목의 등급·점수와 채점 근거를 모두 입력하세요.'); }
        return ['rubricVersion'=>$definition['version'], 'rubricHash'=>self::hash($definition), 'items'=>$rows,
            'total'=>$missing || $graded === 0 ? null : self::number($total), 'subtotal'=>self::number($total), 'maximum'=>$definition['maximum'],
            'graded'=>$graded, 'missing'=>$missing, 'missingEvidence'=>$missingEvidence];
    }

    public static function conversion(mixed $raw, mixed $maximum, mixed $weight): array
    {
        $max = self::units($maximum, '원만점', true); $scale = self::units($weight, '반영 배점', true);
        if ($raw === null || $raw === '') { return ['rawTotal'=>null, 'rawMaximum'=>self::number($max), 'weight'=>self::number($scale), 'total'=>null]; }
        $score = self::units($raw, '원점수');
        if ($score > $max) { throw new DomainException('원점수가 원만점을 넘었습니다.'); }
        $converted = (int) round(($score / $max) * $scale, 0, PHP_ROUND_HALF_UP);
        return ['rawTotal'=>self::number($score), 'rawMaximum'=>self::number($max), 'weight'=>self::number($scale),
            'total'=>self::number($converted), 'policy'=>'raw/maximum*weight; half-up 4dp'];
    }

    public static function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
