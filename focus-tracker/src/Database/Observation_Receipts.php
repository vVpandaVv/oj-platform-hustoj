<?php
declare(strict_types=1);

namespace FocusTracker\Database;

use FocusTracker\Privacy\Privacy_Guard;
use FocusTracker\Scoring\Activity_Score_Service;
use FocusTracker\Support\Clock;
use FocusTracker\Support\Settings;

/** Distinct learners with retained participation sessions, not submissions, grades or enrolment. */
final class Observation_Receipts {
    public static function members(array $activities, array $rosters, bool $with_evidence = false): array {
        global $wpdb;
        $now = Clock::now_ms();
        $boundary = Settings::aggregate_cutoff($now)?->getTimestamp();
        $eligible = $members = $starts = $ends = [];
        foreach ($activities as $a) {
            $id = $a['id'];
            $members[$id] = [];
            $key = $a['context_type'] . ':' . $a['context_id'];
            if (!isset($rosters[$key])) { $members[$id] = null; continue; }
            if (!$rosters[$key] || ($boundary !== null && Clock::mysql_to_ms($a['ends_at']) <= 1000 * $boundary)) { continue; }
            $eligible[$id] = $a;
            $starts[$id] = Clock::mysql_to_ms($a['starts_at']);
            $ends[$id] = min($now, Clock::mysql_to_ms($a['ends_at']));
        }
        $users = [];
        foreach (array_chunk(array_keys($eligible), 50) as $ids) {
            $in = implode(',', array_fill(0, count($ids), '%d'));
            $p = Installer::participations_table();
            $links = Installer::activity_links_table();
            $fields = 'p.user_id,p.started_at_ms,p.ended_at_ms,p.last_heartbeat_at_ms,p.problem_id,p.page_context_version,p.page_category,p.page_subtype';
            // A session may have both a legacy primary assignment and an explicit link to it.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.activity_id,$fields FROM $p p WHERE p.activity_id IN ($in)
                 UNION ALL SELECT l.activity_id,$fields FROM $links l JOIN $p p ON p.id=l.participation_id WHERE l.activity_id IN ($in)
                 AND (p.activity_id IS NULL OR p.activity_id <> l.activity_id)",
                array_merge($ids, $ids)
            ), ARRAY_A);
            if (!is_array($rows) || $wpdb->last_error !== '') { throw new \RuntimeException('receipt_storage'); }
            foreach ($rows as $row) {
                $id = (int)$row['activity_id']; $user = (int)$row['user_id']; $a = $eligible[$id];
                if ((!$with_evidence && isset($members[$id][$user])) || !isset($rosters[$a['context_type'].':'.$a['context_id']][$user])) { continue; }
                if (Activity_Score_Service::participations_for_activity($a, [$row], $now)) {
                    $users[$user] = true;
                    if (!$with_evidence) { $members[$id][$user] = true; continue; }
                    $receipt = $members[$id][$user] ?? ['sessionCount'=>0, 'lastSessionRecordMs'=>null];
                    ++$receipt['sessionCount'];
                    // A session overlapping the window is evidence, but its boundaries
                    // are not observations at the activity's start or end.
                    foreach (['started_at_ms','last_heartbeat_at_ms','ended_at_ms'] as $key) {
                        if ($row[$key] === null) { continue; }
                        $at = (int)$row[$key];
                        if ($at >= $starts[$id] && $at <= $ends[$id] && $at > ($receipt['lastSessionRecordMs'] ?? 0)) {
                            $receipt['lastSessionRecordMs'] = $at;
                        }
                    }
                    $members[$id][$user] = $receipt;
                }
            }
        }
        // Last, read current tombstones in batches. Never cache or persist this projection.
        $cutoffs = Privacy_Guard::cutoffs(array_keys($users), true);
        foreach ($members as $id => $ids) {
            foreach (array_keys($ids ?? []) as $user) {
                if (($cutoffs[$user] ?? PHP_INT_MAX) >= $starts[$id]) { unset($members[$id][$user]); }
            }
        }
        return $members;
    }
}
