<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

use DomainException;

/** Pack the exact OJ problems an assessment uses. Called inside the assessment import transaction. */
final class AddonAssessmentProblemsV1
{
    /** @param list<int> $ids @param array<string,string> $files */
    public static function export(int $actor, array $ids, array &$files): array
    {
        $items = [];
        $bytesUsed = array_sum(array_map('strlen',$files));
        $fileCount = count($files);
        if ($bytesUsed > 33554432 || $fileCount > 2046) { throw new DomainException('연결된 문제·자료가 공유 파일 한도를 초과합니다.'); }
        foreach (array_unique($ids) as $id) {
            if (!is_int($id) || $id < 1) throw new DomainException('연결한 문제 번호를 확인해 주세요.');
            $snapshot = (self::provider($actor)['export'])($actor, (string)$id);
            $items[] = ['source'=>$id, 'definition'=>$snapshot['definition']];
            foreach ($snapshot['files'] as $path => $bytes) {
                $bytesUsed += strlen($bytes);
                if ($bytesUsed > 33554432 || ++$fileCount > 2046) { throw new DomainException('연결된 문제·자료가 공유 파일 한도를 초과합니다.'); }
                $files['problems/'.$id.'/'.$path] = $bytes;
            }
        }
        return $items;
    }

    /** @param list<int> $expected @return array<int,int> original ID to new ID */
    public static function restore(int $actor, array $expected, array $items, array &$files): array
    {
        $definitions = [];
        foreach ($items as $item) {
            $id = $item['source'] ?? null;
            if (!is_int($id) || $id < 1 || isset($definitions[$id]) || !is_array($item['definition'] ?? null)) {
                throw new DomainException('평가 문제의 원본 목록이 유효하지 않습니다.');
            }
            $definitions[$id] = $item['definition'];
        }
        $keys = array_keys($definitions);
        $expected = array_values(array_unique($expected));
        sort($keys);
        sort($expected);
        if ($keys !== $expected) throw new DomainException('평가에 연결된 문제 원본이 누락되었거나 목록과 다릅니다.');
        $map = [];
        foreach ($definitions as $id => $definition) {
            $prefix = 'problems/'.$id.'/';
            $assets = [];
            foreach ($files as $path => $bytes) {
                if (str_starts_with($path, $prefix)) {
                    $assets[substr($path, strlen($prefix))] = $bytes;
                    unset($files[$path]);
                }
            }
            $result = (self::provider($actor)['import'])($actor, $definition, $assets);
            $new = filter_var($result['ref'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$new) throw new DomainException('평가에 연결한 문제를 복원할 수 없습니다.');
            $map[$id] = $new;
        }
        return $map;
    }

    private static function provider(int $actor): array
    {
        $p = apply_filters('oj_assessment_share_providers_v2', [])['oj-problem'] ?? null;
        if (!is_array($p) || !($p['can_import'])($actor)) {
            throw new DomainException('연결한 문제를 복원하려면 OJ 문제 관리 권한과 문제 공유 기능이 필요합니다.');
        }
        return $p;
    }
}
