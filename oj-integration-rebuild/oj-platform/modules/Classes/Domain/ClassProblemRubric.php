<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Domain;

use DomainException;

/** The portable definition contains authored rules only. Problem numbers are local to its class. */
final class ClassProblemRubric
{
    public static function validate(array $definition, array $eligibleIds): array
    {
        $mode = $definition['mode'] ?? '';
        $criteria = $definition['criteria'] ?? null;
        if (!in_array($mode, ['whole', 'grouped'], true) || !is_array($criteria) || !array_is_list($criteria)
            || !$criteria || ($mode === 'whole' && count($criteria) !== 1)) {
            throw new DomainException('전체 기준 한 개 또는 기준별 루브릭을 등록하세요.');
        }
        $eligible = array_fill_keys($eligibleIds, true);
        $used = [];
        $claim = static function (mixed $ids) use ($eligible, &$used): array {
            if (!is_array($ids) || !array_is_list($ids)) { throw new DomainException('문제 배정을 확인하세요.'); }
            foreach ($ids as $id) {
                if (!is_int($id) || !isset($eligible[$id]) || isset($used[$id])) {
                    throw new DomainException('수업 대상 문제를 평가 기준이나 연습에 한 번씩 배정하세요.');
                }
                $used[$id] = true;
            }
            return $ids;
        };
        $normalized = [];
        $maximum = 0;
        foreach ($criteria as $criterion) {
            $title = $criterion['name'] ?? null;
            if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 160) {
                throw new DomainException('평가 기준 이름을 160자 이내로 작성하세요.');
            }
            $ids = $claim($criterion['problems'] ?? null);
            $levels = $criterion['levels'] ?? null;
            if (!$ids || !is_array($levels) || !array_is_list($levels) || !$levels) {
                throw new DomainException($title.' 기준에 문제와 해결 개수별 점수를 등록하세요.');
            }
            $next = 0;
            $previousScore = 0;
            $cleanLevels = [];
            foreach ($levels as $level) {
                $last = $level['max'] ?? null;
                $score = $level['score'] ?? null;
                $label = $level['label'] ?? '';
                if (($level['min'] ?? null) !== $next || !is_int($last) || $last < $next || $last > count($ids)
                    || !is_int($score) || $score < $previousScore || $score > PHP_INT_MAX - $maximum
                    || !is_string($label) || mb_strlen($label) > 500) {
                    throw new DomainException($title.'의 구간을 0개부터 순서대로 연결하고 점수를 감소하지 않는 정수로 입력하세요.');
                }
                $cleanLevels[] = ['min'=>$next, 'max'=>$last, 'score'=>$score, 'label'=>trim($label)];
                $next = $last + 1;
                $previousScore = $score;
            }
            if ($next !== count($ids) + 1) { throw new DomainException($title.'의 마지막 구간이 대상 문제 수와 다릅니다.'); }
            if (array_key_exists('maximum', $criterion) && $criterion['maximum'] !== $previousScore) {
                throw new DomainException($title.'의 지정 만점은 전부 해결한 구간의 '.$previousScore.'점과 일치해야 합니다.');
            }
            $maximum += $previousScore;
            $normalized[] = ['name'=>trim($title), 'problems'=>$ids, 'levels'=>$cleanLevels]
                + array_intersect_key($criterion, ['maximum'=>true]);
        }
        $practice = $claim($definition['practice'] ?? []);
        if (count($used) !== count($eligible) || ($mode === 'whole' && $practice)) {
            throw new DomainException('전체 대상 문제를 빠짐없이 배정하세요.');
        }
        $rule = ['mode'=>$mode, 'criteria'=>$normalized, 'practice'=>$practice];
        if (array_key_exists('maximum', $definition)) {
            if ($definition['maximum'] !== $maximum) { throw new DomainException('지정한 평가 만점과 항목별 최고점 합계 '.$maximum.'점이 다릅니다.'); }
            $rule['maximum'] = $maximum;
        }
        if (isset($definition['absenceScore'])) {
            $value=$definition['absenceScore'];
            if(!is_int($value)||$value<0||$value>$maximum) { throw new DomainException('미응시 점수는 평가 만점 이하의 정수로 입력하세요.'); }
            $rule['absenceScore']=$value;
        }
        return $rule;
    }

    public static function remap(array $definition, array $map): array
    {
        $definition = self::validate($definition, array_keys($map));
        $convert = static function (array $ids) use ($map): array {
            return array_map(static fn (int $id): int => $map[$id], $ids);
        };
        foreach ($definition['criteria'] as &$criterion) { $criterion['problems'] = $convert($criterion['problems']); }
        unset($criterion);
        $definition['practice'] = $convert($definition['practice']);
        return self::validate($definition, array_values($map));
    }

    /** $accepted maps a problem number to one valid submission that supports the grade. */
    public static function score(array $definition, array $accepted): array
    {
        $rows = [];
        $total = 0;
        $maximum = 0;
        foreach ($definition['criteria'] as $criterion) {
            $evidence = array_intersect_key($accepted, array_flip($criterion['problems']));
            ksort($evidence, SORT_NUMERIC);
            $solved = count($evidence);
            $levels = $criterion['levels'];
            $matched = null;
            foreach ($levels as $level) {
                if ($level['min'] <= $solved && $solved <= $level['max']) { $matched = $level; break; }
            }
            if ($matched === null) { throw new DomainException('해결 수에 해당하는 루브릭 구간이 없습니다.'); }
            $max = $levels[array_key_last($levels)]['score'];
            $rows[] = ['name'=>$criterion['name'], 'solved'=>$solved, 'count'=>count($criterion['problems']),
                'level'=>$matched, 'maximum'=>$max, 'evidence'=>$evidence];
            $total += $matched['score'];
            $maximum += $max;
        }
        return ['total'=>$total, 'maximum'=>$maximum, 'criteria'=>$rows];
    }
}
