<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Domain;

use DomainException;

final class ClassBlocks
{
    /** Project the previous sections into blocks in their original order, without a migration. */
    public static function fromSections(array $sections): array
    {
        $blocks = [];
        foreach ($sections as $section) {
            if (isset($section['type'])) { $blocks[] = $section; continue; }
            $title = $section['title'];
            if ($title !== '' && $section['items'] && count(array_column($section['items'], 'problem')) === count($section['items'])) {
                $blocks[] = ['type'=>'problems', 'title'=>$title, 'items'=>$section['items']];
                continue;
            }
            if ($title !== '') { $blocks[] = ['type'=>'unit','title'=>$title,'items'=>[]]; }
            $bundle = null;
            foreach ($section['items'] as $item) {
                if (isset($item['problem'])) {
                    if ($bundle === null) {
                        $blocks[] = ['type'=>'problems','title'=>'수업 문제','items'=>[]];
                        $bundle = array_key_last($blocks);
                    }
                    $blocks[$bundle]['items'][] = $item;
                } else {
                    $blocks[] = ['type'=>'activity','title'=>'','items'=>[$item]];
                    $bundle = null;
                }
            }
        }
        return $blocks;
    }

    /** Only identities survive a save; saved offline refs can move, but new refs must resolve live. */
    public static function validate(array $blocks, array $saved, array $problemIds, callable $canLink): array
    {
        $bad = static fn () => new DomainException('수업 블록의 종류, 제목 또는 연결 대상을 확인해 주세요.');
        if (!array_is_list($blocks) || count($blocks)>130) { throw $bad(); }
        $existing = [];
        foreach ($saved as $section) {
            foreach ($section['items'] as $item) {
                if (isset($item['provider'])) { $existing[$item['provider']][$item['ref']] = true; }
            }
        }
        $seen = $out = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            $title = $block['title'] ?? null;
            $items = $block['items'] ?? null;
            if (!in_array($type,['unit','problems','activity','results'],true) || !is_string($title)
                || !preg_match('/\A[^<>\p{C}]{0,100}\z/u',$title) || !is_array($items) || !array_is_list($items)
                || (in_array($type,['unit','problems'],true) && trim($title)==='')) { throw $bad(); }
            $clean = [];
            $source = null;
            foreach ($items as $item) {
                if ($type==='problems') {
                    $id = $item['problem'] ?? null;
                    if (!is_int($id) || !in_array($id,$problemIds,true)) { throw $bad(); }
                    $key = 'p/'.$id;
                    $clean[] = ['problem'=>$id];
                } elseif ($type==='activity') {
                    $p = $item['provider'] ?? null; $r = $item['ref'] ?? null;
                    if (!is_string($p) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,159}\z/D',$p)
                        || !is_string($r) || !preg_match('/\A[A-Za-z0-9._:-]{1,160}\z/D',$r)
                        || ($source !== null && $source !== $p)) { throw $bad(); }
                    if (!isset($existing[$p][$r]) && !$canLink($p,$r)) {
                        throw new DomainException('선택한 원본이나 연결 그룹에 더 이상 접근할 수 없습니다.');
                    }
                    $source = $p; $key = 'a/'.$p.'/'.$r;
                    $clean[] = ['provider'=>$p,'ref'=>$r];
                } else { throw $bad(); }
                if (isset($seen[$key]) || count($seen)>=100) { throw new DomainException('중복 없이 문제와 자료를 합계 100개까지 연결할 수 있습니다.'); }
                $seen[$key] = true;
            }
            if (in_array($type,['problems','activity'],true) && !$clean) { throw $bad(); }
            $out[] = ['type'=>$type,'title'=>trim($title),'items'=>$clean];
        }
        return $out;
    }
}
