<?php
declare(strict_types=1);

namespace FocusTracker\Database;

/** A teacher's original working copy and independent, private imported designs. */
final class Observation_Design {
    private static function key(int $actor, string $ref): string {
        if ($actor < 1 || ($ref !== 'primary' && !preg_match('/^[a-f0-9]{24}$/D', $ref))) {
            throw new \DomainException('관찰 작업본 번호를 확인해 주세요.');
        }
        return 'focus_tracker_design_'.$actor.($ref === 'primary' ? '' : '_'.$ref);
    }

    public static function listing(int $actor): array {
        global $wpdb;
        $key = self::key($actor, 'primary');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name=%s OR option_name LIKE %s ORDER BY option_id DESC", $key, $wpdb->esc_like($key.'_').'%'), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') throw new \RuntimeException('design_list');
        $out = [];
        foreach ($rows as $row) {
            $design = json_decode($row['option_value'], true, flags: JSON_THROW_ON_ERROR);
            $ref = $row['option_name'] === $key ? 'primary' : substr($row['option_name'], strlen($key)+1);
            $out[] = ['ref'=>$ref,'name'=>$design['scope']['name']];
        }
        return $out;
    }

    public static function read(int $actor, string $ref = 'primary'): ?array {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::key($actor, $ref)));
        if ($wpdb->last_error !== '') { throw new \RuntimeException('design_read'); }
        return $raw === null ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Compare the previous document in the write itself, including concurrent first saves. */
    public static function save(int $actor, string $revision, array $scope, string $ref = 'primary'): ?array {
        global $wpdb;
        $old = self::read($actor, $ref);
        if (($old['revision'] ?? '') !== $revision) { return null; }
        if ($old !== null && json_encode($old['scope'], JSON_THROW_ON_ERROR) === json_encode($scope, JSON_THROW_ON_ERROR)) { return $old; }
        $next = ['revision'=>bin2hex(random_bytes(12)), 'version'=>1 + ($old['version'] ?? 0), 'scope'=>$scope];
        $key = self::key($actor, $ref);
        $data = ['option_value'=>json_encode($next, JSON_THROW_ON_ERROR)];
        $written = $old === null
            ? $wpdb->insert($wpdb->options, $data + ['option_name'=>$key,'autoload'=>'no'])
            : $wpdb->update($wpdb->options, $data, ['option_name'=>$key,'option_value'=>json_encode($old, JSON_THROW_ON_ERROR)]);
        if ($written === false && self::read($actor, $ref) === $old) { throw new \RuntimeException('design_write'); }
        return $written === 1 ? $next : null;
    }
}
