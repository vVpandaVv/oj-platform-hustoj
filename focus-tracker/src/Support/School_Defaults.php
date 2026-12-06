<?php
declare(strict_types=1);

namespace FocusTracker\Support;

use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use FocusTracker\Addon\Runtime_Bridge;
use Throwable;

/**
 * D-013 school-common teaching defaults (Addon API 1.14): default weights for
 * new activities, the activity-window bucket and the automatic learning-check
 * frequency. One platform key holds all seven values.
 *
 * - School admins save the school default; any other teacher saving the same
 *   screen gets their own version (fork). The school default stays.
 * - The value applied to an activity is its owner's effective value; with no
 *   teacher context (student page before an activity is known) the student's
 *   home-school default applies.
 * - The site option (`focus_tracker_settings`) is the built-in fallback, so
 *   nothing changes until somebody saves. No boot writes, no migration.
 * - Without the school gateway (older platform) every read is the site option.
 */
final class School_Defaults {
    public const KEY = 'teaching_defaults';
    public const LABEL = '집중도 관찰 수업 기본값';
    public const FIELDS = array(
        'weight_focus', 'weight_selfreg', 'weight_activity', 'activity_window_seconds',
        'checks_enabled', 'check_cooldown_seconds', 'check_daily_limit',
    );

    /** @var array<string, array<string, mixed>> per-request memo */
    private static array $memo = array();

    public static function available(): bool {
        return Runtime_Bridge::schools() !== null;
    }

    public static function forget(): void {
        self::$memo = array();
    }

    /** The site option values for the seven fields: the pre-D-013 behaviour. */
    public static function built_in(): array {
        return self::sanitize(array_intersect_key(Settings::all(), array_flip(self::FIELDS)), Settings::defaults());
    }

    /**
     * Clamps every field to the ranges the old settings form used; missing or
     * malformed fields take the value from $base.
     *
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    public static function sanitize(mixed $value, array $base): array {
        $value = is_array($value) ? $value : array();
        $fallback = Settings::defaults();
        $pick = static function (string $key) use ($value, $base, $fallback) {
            return array_key_exists($key, $value) ? $value[$key] : ($base[$key] ?? $fallback[$key]);
        };
        $number = static function (string $key) use ($pick, $base, $fallback): float {
            $raw = $pick($key);
            if (! is_numeric($raw)) { $raw = $base[$key] ?? $fallback[$key]; }
            return (float) $raw;
        };
        $checks = $pick('checks_enabled');

        return array(
            'weight_focus' => min(100.0, max(0.0, $number('weight_focus'))),
            'weight_selfreg' => min(100.0, max(0.0, $number('weight_selfreg'))),
            'weight_activity' => min(100.0, max(0.0, $number('weight_activity'))),
            'activity_window_seconds' => max(5, (int) $number('activity_window_seconds')),
            'checks_enabled' => is_bool($checks) ? $checks : ! empty($checks),
            'check_cooldown_seconds' => max(60, min(3600, (int) $number('check_cooldown_seconds'))),
            'check_daily_limit' => max(1, min(20, (int) $number('check_daily_limit'))),
        );
    }

    /** The values a teacher's new activities and running activities use. */
    public static function for_teacher(int $user_id): array {
        $built_in = self::built_in();
        $schools = Runtime_Bridge::schools();
        if ($schools === null || $user_id < 1) { return $built_in; }
        $memo = 't:' . $user_id;
        if (isset(self::$memo[$memo])) { return self::$memo[$memo]; }
        try {
            $school = $schools->homeSchoolKey($user_id);
            $value = self::sanitize($schools->teacherDefault(self::KEY, $user_id, $school, $built_in)->effectiveValue(), $built_in);
        } catch (Throwable $error) {
            $value = $built_in;
        }
        return self::$memo[$memo] = $value;
    }

    /** No teacher context: the student's home-school default. */
    public static function for_student(int $user_id): array {
        $built_in = self::built_in();
        $schools = Runtime_Bridge::schools();
        if ($schools === null || $user_id < 1) { return $built_in; }
        $memo = 's:' . $user_id;
        if (isset(self::$memo[$memo])) { return self::$memo[$memo]; }
        try {
            $value = self::sanitize($schools->schoolDefault(self::KEY, $schools->homeSchoolKey($user_id), $built_in)->value(), $built_in);
        } catch (Throwable $error) {
            $value = $built_in;
        }
        return self::$memo[$memo] = $value;
    }

    /** @param array<string, mixed> $activity an Activity_Repository row */
    public static function for_activity(array $activity): array {
        $base = self::for_teacher((int) ($activity['owner_user_id'] ?? 0));
        return isset($activity['observation_policy']) ? self::sanitize($activity['observation_policy'], $base) : $base;
    }

    /**
     * Learning checks for the activities running now. Several activities may
     * overlap: checks run when any owner turns them on, and the strictest
     * frequency among those owners applies (longest gap, smallest daily count).
     *
     * @param list<array<string, mixed>> $activities
     * @return array{enabled: bool, cooldown: int, limit: int}
     */
    public static function check_policy(array $activities): array {
        $enabled = array();
        foreach ($activities as $activity) {
            $values = self::for_activity($activity);
            if ($values['checks_enabled']) { $enabled[] = $values; }
        }
        if ($enabled === array()) {
            $site = self::built_in();
            return array('enabled' => false, 'cooldown' => $site['check_cooldown_seconds'], 'limit' => $site['check_daily_limit']);
        }
        return array(
            'enabled' => true,
            'cooldown' => max(array_column($enabled, 'check_cooldown_seconds')),
            'limit' => min(array_column($enabled, 'check_daily_limit')),
        );
    }

    /**
     * What the 기본값 screen edits for this person.
     *
     * @return array{school: int, schoolName: string, isAdmin: bool, values: array<string, mixed>, forks: int}|null
     */
    public static function editor_state(int $user_id): ?array {
        $schools = Runtime_Bridge::schools();
        if ($schools === null || $user_id < 1) { return null; }
        $built_in = self::built_in();
        $school = $schools->homeSchoolKey($user_id);
        $admin = $schools->isSchoolAdmin($user_id, $school);
        $forks = 0;
        if ($admin) {
            $values = self::sanitize($schools->schoolDefault(self::KEY, $school, $built_in)->value(), $built_in);
            try { $forks = count($schools->defaultForkStatus($user_id, self::KEY, $school)); } catch (Throwable $error) { $forks = 0; }
        } else {
            $values = self::sanitize($schools->teacherDefault(self::KEY, $user_id, $school, $built_in)->effectiveValue(), $built_in);
        }
        return array('school' => $school, 'schoolName' => $schools->schoolName($school), 'isAdmin' => $admin, 'values' => $values, 'forks' => $forks);
    }

    /**
     * School admins save the school default, other teachers their own version.
     * Platform refusals surface as AddonSchoolExceptionV1.
     *
     * @param array<string, mixed> $input
     * @return string 'school' | 'teacher'
     */
    public static function save(int $actor_user_id, array $input): string {
        $schools = Runtime_Bridge::schools();
        if (! $schools instanceof AddonSchoolGatewayV1) { throw new \RuntimeException('school gateway unavailable'); }
        $built_in = self::built_in();
        $value = self::sanitize($input, $built_in);
        $school = $schools->homeSchoolKey($actor_user_id);
        self::forget();
        if ($schools->isSchoolAdmin($actor_user_id, $school)) {
            $schools->saveSchoolDefault($actor_user_id, self::KEY, self::LABEL, $school, $value);
            return 'school';
        }
        $schools->saveTeacherDefault($actor_user_id, self::KEY, $school, $value);
        return 'teacher';
    }
}
