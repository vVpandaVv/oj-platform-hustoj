<?php
declare(strict_types=1);
namespace OjNetworkLab\Storage;
final class HardwareValidator
{
    public static function validate(array $node): void
    {
        $roles = ['pc' => 'host', 'server' => 'host', 'hub' => 'hub', 'switch' => 'l3', 'router' => 'router', 'firewall' => 'firewall'];
        $physical = array_values(array_filter($node['interfaces'], static fn($f) => is_array($f) && ($f['kind'] ?? '') === 'ethernet'));
        $h = $node['hardware'] ?? ['role' => $roles[$node['type']], 'ports' => array_map(static fn($f) => ['name' => $f['name'], 'speed' => 10000, 'media' => 'copper'], $physical)];
        self::need(!array_key_exists('hardware', $node) || is_array($node['hardware']));
        self::need(is_array($h) && in_array($h['role'] ?? null, $node['type'] === 'switch' ? ['l2', 'l3'] : [$roles[$node['type']]], true));
        self::need(is_array($h['ports'] ?? null) && array_is_list($h['ports']) && count($h['ports']) === count($physical) && count($physical) <= 52);
        if(array_key_exists('capacity',$h)){CapacityValidator::validate($h['capacity']);}
        $names = array_column($physical, 'name'); $seen = [];
        foreach ($h['ports'] as $p) {
            self::need(is_array($p) && is_string($p['name'] ?? null) && in_array($p['name'], $names, true) && !isset($seen[$p['name']]));
            self::need(in_array($p['speed'] ?? null, [10, 100, 1000, 2500, 5000, 10000], true) && in_array($p['media'] ?? null, ['copper', 'fiber'], true));
            self::need($p['media'] !== 'fiber' || in_array($p['speed'], [100, 1000, 10000], true)); $seen[$p['name']] = true;
        }
        foreach ([$node, $node['startup'] ?? null] as $index => $config) {
            if ($config === null) { continue; }
            if(isset($h['capacity'])){CapacityValidator::policies($config,$h['capacity']);}
            self::need(is_array($config['interfaces'] ?? null) && ($index === 0 || !array_key_exists('hardware', $config)));
            $saved = array_values(array_filter($config['interfaces'], static fn($f) => is_array($f) && ($f['kind'] ?? '') === 'ethernet'));
            $savedNames = array_column($saved, 'name'); sort($savedNames); $expected = $names; sort($expected); self::need($savedNames === $expected);
            foreach ($saved as $f) { self::need(!array_key_exists('switchport', $f) || is_bool($f['switchport'])); }
            if ($node['type'] === 'switch' && $h['role'] === 'l2') {
                self::need(empty($config['forwarding']) && empty($config['forwarding6']));
                foreach ($saved as $f) { self::need(($f['switchport'] ?? true) !== false); }
            }
        }
    }
    private static function need(bool $valid): void
    {
        if (!$valid) { throw new \InvalidArgumentException('장비 하드웨어·물리 포트·속도·매체·L2/L3 역할을 확인하세요.'); }
    }
}
