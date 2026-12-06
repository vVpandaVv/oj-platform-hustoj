<?php
declare(strict_types=1);
namespace FocusTracker\Database;

final class Teacher_Journal {
    /** The caller serializes reads and first inserts on the parent activity row. */
    public static function read(int $activity, int $student): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT revision, document FROM ' . Installer::journal_table() .
            ' WHERE activity_id = %d AND user_id = %d', $activity, $student), ARRAY_A);
        if ($wpdb->last_error !== '') { throw new \RuntimeException('journal read'); }
        return $row ? json_decode($row['document'], true, 16, JSON_THROW_ON_ERROR) + ['revision' => (int) $row['revision']] : ['revision' => 0];
    }

    public static function write(int $activity, int $student, array $doc, ?array $members = null): array {
        global $wpdb;
        $rev = $doc['revision'];
        unset($doc['revision']);
        $keys = ['activity_id' => $activity, 'user_id' => $student];
        $fields = ['document' => wp_json_encode($doc, JSON_UNESCAPED_UNICODE), 'revision' => $rev + 1];
        if ($members !== null) { $fields['report_members'] = ',' . implode(',', $members) . ','; }
        $ok = $rev ? $wpdb->update(Installer::journal_table(), $fields, $keys + ['revision' => $rev])
            : $wpdb->insert(Installer::journal_table(), $keys + $fields);
        if ($ok !== 1) { throw new \RuntimeException('journal write'); }
        return $doc + ['revision' => $rev + 1];
    }

    /** Free-form group records can identify anyone on the bound roster. */
    public static function erase(int $uid): bool {
        global $wpdb;
        return false !== $wpdb->query('DELETE FROM ' . Installer::journal_table() . ' WHERE ' . self::erasure_condition($uid));
    }

    public static function erasure_condition(int $uid): string {
        global $wpdb;
        return $wpdb->prepare('user_id = %d OR (user_id = 0 AND report_members LIKE %s) OR activity_id IN
            (SELECT id FROM ' . Installer::activities_table() . ' WHERE owner_user_id = %d)', $uid, '%,' . $uid . ',%', $uid);
    }
}
