<?php
declare(strict_types=1);
namespace OjNetworkLab\Storage;
final class CapacityValidator
{
    public static function validate(mixed $value): void
    {
        if (!is_array($value) || !is_bool($value['enabled'] ?? null)) { throw new \InvalidArgumentException('장비 용량 적용 상태를 확인하세요.'); }
        $limits = ['mbps'=>[1,1000000], 'pps'=>[1,1000000], 'bufferBytes'=>[0,16777216], 'mac'=>[1,4096], 'neighbors'=>[1,4096], 'routes'=>[1,2048], 'policies'=>[1,2048], 'sessions'=>[1,2048], 'newSessions'=>[1,10000], 'nat'=>[1,2048]];
        foreach ($limits as $key=>$range) {
            if (!is_int($value[$key] ?? null) || $value[$key]<$range[0] || $value[$key]>$range[1]) { throw new \InvalidArgumentException('장비 처리 용량·버퍼·테이블·세션 한도를 확인하세요.'); }
        }
    }
    public static function policies(array $node,array $limits): void
    {
        if(!$limits['enabled']) { return; }
        $items=static function(mixed $v):array{if(!is_array($v)){throw new \InvalidArgumentException('정책 규칙 목록 형식을 확인하세요.');}return $v;};
        $device=$items($node['device']??[]);$windows=$items($node['windows']??[]);
        $count=count($items($node['rules']??[]))+count($items($device['policies']??[]))+count($items($windows['rules']??[]))+count($items($node['operations']['addressing']['filter6']??[]));
        foreach($items($device['acls']??[]) as $acl){$count+=count($items($acl['entries']??[]));}
        if($count>$limits['policies']){throw new \InvalidArgumentException('정책·ACL 규칙이 장비 설치 용량을 초과했습니다.');}
    }
}
