<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Assessment;

use DomainException;

/** Data format versions are independent of plugin releases. Only installed adapters know how to read them. */
final class AssessmentRequirements
{
    public static function schema(mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > 2147483647) {
            throw new DomainException('평가 도구 데이터 형식 버전을 확인해 주세요.');
        }
        return $value;
    }

    /** Validate a manifest independently of the plugins installed on this site. */
    public static function parse(string $root, mixed $records): array
    {
        if (!is_array($records) || !array_is_list($records)) {
            throw new DomainException('평가에 필요한 도구 목록을 확인해 주세요.');
        }
        $versions = [];
        foreach ($records as $record) {
            if (!is_array($record) || count($record) !== 2) {
                throw new DomainException('평가 도구의 종류와 데이터 형식이 필요합니다.');
            }
            $kind = AssessmentArchive::kind($record['provider'] ?? null);
            if (isset($versions[$kind])) { throw new DomainException('평가 도구 목록에 중복 항목이 있습니다.'); }
            $versions[$kind] = self::schema($record['schema'] ?? null);
        }
        if (!isset($versions[$root])) { throw new DomainException('평가 원본 도구가 구성 목록에서 누락되었습니다.'); }
        ksort($versions, SORT_STRING);
        return $versions;
    }

    /** Walk only authored links understood by the bundled providers, never arbitrary question text or worksheets. */
    public static function links(string $kind, array $definition): array
    {
        $links = [];
        self::collect($kind, $definition, $links);
        return $links;
    }

    private static function collect(string $kind, array $definition, array &$links): void
    {
        $links[$kind] ??= [];
        if ($kind === 'teaching-tools-lesson') {
            $activities = $definition['activities'] ?? [];
            if (!is_array($activities)) { throw new DomainException('수업안의 단계별 평가 원본을 확인해 주세요.'); }
            foreach ($activities as $ref => $activity) {
                $tool = explode(':', (string)$ref, 2)[0];
                if (!in_array($tool, ['quiz','timeattack'], true) || !is_array($activity)) {
                    throw new DomainException('수업안에 연결된 평가 도구 또는 활동 원본을 확인해 주세요.');
                }
                self::collect('teaching-tools-'.$tool, $activity, $links);
            }
        }
        if (in_array($kind, ['focus-tracker','oj-ai-dashboard','oj-ai-worksheet','oj-code-lab','teaching-tools-timeattack'], true)
            && !empty($definition['problems'])) {
            if (!is_array($definition['problems'])) { throw new DomainException('평가에 연결된 문제 원본을 확인해 주세요.'); }
            foreach ($definition['problems'] as $item) {
                if (!is_array($item['definition'] ?? null)) { throw new DomainException('평가에 연결된 문제 원본을 확인해 주세요.'); }
                self::collect('oj-problem', $item['definition'], $links);
            }
        }
        if (in_array($kind, ['oj-problem-book','oj-problem'], true) && is_array($definition['problems'] ?? null)) {
            if ($kind === 'oj-problem-book' && $definition['problems']) { $links['oj-problem'] ??= []; }
            foreach ($definition['problems'] as $problem) {
                if (is_array($problem['quiz'] ?? null)) { $links['oj-quiz'] ??= []; }
            }
        }
        if (!in_array($kind, ['oj-class','oj-contest','focus-tracker'], true)) { return; }
        $items = $kind === 'focus-tracker' ? ($definition['targets'] ?? []) : ($definition['items'] ?? []);
        if (!is_array($items)) { throw new DomainException('평가에 연결된 자료 목록을 확인해 주세요.'); }
        $problemCount = $kind === 'oj-class' && is_array($definition['problems'] ?? null) ? count($definition['problems']) : 0;
        foreach ($items as $index => $item) {
            $child = AssessmentArchive::kind($item['kind'] ?? null);
            $links[$child] ??= [];
            if ($kind === 'oj-class' && $index >= $problemCount) {
                $links[$child]['workspace'] = true;
                if (isset($item['static_ref'])) {
                    if (!is_string($item['static_ref']) || $item['static_ref'] === '') { throw new DomainException('고정 활동 참조를 확인해 주세요.'); }
                    $links[$child]['static'][$item['static_ref']] = true;
                    continue;
                }
            } elseif ($kind === 'focus-tracker' && $child === 'readcontents-library') {
                $links[$child]['observation_path'] = true;
            }
            if (!is_array($item['definition'] ?? null)) { throw new DomainException('연결된 평가 자료의 원본을 확인해 주세요.'); }
            self::collect($child, $item['definition'], $links);
        }
    }

    public static function records(array $versions): array
    {
        ksort($versions, SORT_STRING);
        $records = [];
        foreach ($versions as $kind => $schema) {
            $records[] = ['provider'=>$kind, 'schema'=>self::schema($schema)];
        }
        return $records;
    }

    public static function checkAdapter(string $kind, int $schema, array $provider, array $links): void
    {
        $current = self::schema($provider['share_schema'] ?? 1);
        $readable = $provider['readable_share_schemas'] ?? [$current];
        if (!is_array($readable) || !in_array($schema, $readable, true)) {
            throw new DomainException($kind.' 도구에서 평가 데이터 형식 '.$schema.'을 읽을 수 없습니다.');
        }
        if (!empty($links['workspace']) && (!is_string($provider['workspace_provider'] ?? null)
            || !is_callable($provider['to_workspace'] ?? null))) {
            throw new DomainException($kind.' 도구에 수업 활동을 복원할 기능이 필요합니다.');
        }
        if (array_diff(array_keys($links['static'] ?? []), $provider['static_workspace_refs'] ?? [])) {
            throw new DomainException($kind.' 도구가 이 수업의 고정 실습 화면을 지원하지 않습니다.');
        }
        if (!empty($links['observation_path']) && !is_callable($provider['to_observation_path'] ?? null)) {
            throw new DomainException($kind.' 도구에서 가져온 관찰 대상의 경로를 연결할 수 없습니다.');
        }
    }
}
