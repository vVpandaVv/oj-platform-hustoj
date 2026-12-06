<?php
declare(strict_types=1);

namespace EduGames\Games;

use EduGames\Addon\AiModelLab\Runtime_Bridge;

/**
 * Which games are open to whom.
 *
 * D-013 (Addon API 1.14): "게임 공개" is a school-common teaching default
 * (key `game_visibility`, value: game id => open). The school admin saves the
 * school default; another teacher with the manage capability saves their own
 * version. The old site option `edu_games_closed_games` is the built-in
 * fallback, so nothing changes until someone saves. On platforms without the
 * school API the site option stays the only rule.
 *
 * Effective value for a person: the union over their schools of their value
 * there (their own version while they use it, otherwise the school default)
 * and, when the gateway implements AddonLearnerTeachersV1, the values of
 * their teachers (group owners/managers, class instructors) in that school.
 * A game is open when any applicable value opens it. Without that extra a
 * student sees their school's default. Guests see the default school (key 0).
 */
final class Game_Visibility {
    private const OPTION_NAME = 'edu_games_closed_games';
    public const SCHOOL_KEY = 'game_visibility';
    /** Set once the first school/teacher value is saved; read by the SHORTINIT relay. */
    public const PER_SCHOOL_FLAG = 'edu_games_visibility_per_school';

    /** @var array<int, array<int, string>> */
    private static array $cache = array();

    /**
     * Site option (built-in value): the only rule on older platforms.
     *
     * @return array<int, string>
     */
    public static function global_closed_ids(): array {
        $value = get_option(self::OPTION_NAME, array());
        if (! is_array($value)) {
            return array();
        }

        $ids = array_map(
            static fn($id): string => sanitize_key((string) $id),
            $value
        );

        return array_values(array_filter(array_unique($ids)));
    }

    /**
     * Closed games for a person (default: the current user).
     *
     * @return array<int, string>
     */
    public static function closed_ids(?int $user_id = null): array {
        return self::resolve_closed_ids($user_id, false);
    }

    /** Null means visibility access was denied, distinct from no closed games. */
    public static function workspace_closed_ids(int $user_id): ?array {
        try {
            return self::resolve_closed_ids($user_id, true);
        } catch (\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1 $error) {
            if ($error->problem()->code() === 'addon_access_denied') return null;
            throw $error;
        }
    }

    private static function resolve_closed_ids(?int $user_id, bool $strict): array {
        $schools = Runtime_Bridge::schools();
        if (null === $schools) {
            return self::global_closed_ids();
        }
        $user = $user_id ?? (function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);
        if (isset(self::$cache[$user])) {
            return self::$cache[$user];
        }
        try {
            $built_in = self::built_in();
            $closed = null;
            // Teachers of a learner (API 1.14 optional extra): their versions reach their students.
            $teachers = $user > 0 && $schools instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonLearnerTeachersV1
                ? $schools->learnerTeacherIds($user) : array();
            foreach ($user > 0 ? $schools->schoolKeysOf($user) : array(0) as $school) {
                $values = array($user > 0
                    ? $schools->teacherDefault(self::SCHOOL_KEY, $user, (int) $school, $built_in)->effectiveValue()
                    : $schools->schoolDefault(self::SCHOOL_KEY, (int) $school, $built_in)->value());
                foreach ($teachers as $teacher) {
                    if ((int) $teacher !== $user && $schools->belongsTo((int) $teacher, (int) $school)) {
                        $values[] = $schools->teacherDefault(self::SCHOOL_KEY, (int) $teacher, (int) $school, $built_in)->effectiveValue();
                    }
                }
                foreach ($values as $value) {
                    $here = self::closed_from_value($value);
                    // Union of openness = intersection of the closed lists.
                    $closed = null === $closed ? $here : array_values(array_intersect($closed, $here));
                }
            }
            $closed = $closed ?? self::global_closed_ids();
        } catch (\Throwable $error) {
            // Legacy pages fall back; a workspace must distinguish unavailable from public.
            if ($strict) throw $error;
            return self::global_closed_ids();
        }

        return self::$cache[$user] = $closed;
    }

    public static function is_open(string $game_id): bool {
        if (Experience_Separation::moved($game_id)) return false;
        return ! in_array(sanitize_key($game_id), self::closed_ids(), true);
    }
    public static function can_read_records(string $game_id): bool {
        return !in_array(sanitize_key($game_id),self::closed_ids(),true);
    }

    /**
     * The school the manage screen edits for this person: the requested one
     * when they belong to it, otherwise their home school. Null without the
     * school API.
     */
    public static function editor_school(int $user_id, mixed $requested = null): ?int {
        $schools = Runtime_Bridge::schools();
        if (null === $schools || $user_id < 1) {
            return null;
        }
        try {
            if (is_numeric($requested) && (int) $requested >= 0 && $schools->belongsTo($user_id, (int) $requested)) {
                return (int) $requested;
            }

            return $schools->homeSchoolKey($user_id);
        } catch (\Throwable $error) {
            return null;
        }
    }

    /** Does this person save the school default (true) or their own version (false)? */
    public static function edits_school_default(int $user_id, int $school): bool {
        $schools = Runtime_Bridge::schools();
        try {
            return null !== $schools && $schools->isSchoolAdmin($user_id, $school);
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * Closed games shown on the manage screen: the school default for its
     * admin, otherwise the teacher's value in that school.
     *
     * @return array<int, string>
     */
    public static function editor_closed_ids(int $user_id, ?int $school): array {
        $schools = Runtime_Bridge::schools();
        if (null === $schools || null === $school) {
            return self::global_closed_ids();
        }
        try {
            $value = self::edits_school_default($user_id, $school)
                ? $schools->schoolDefault(self::SCHOOL_KEY, $school, self::built_in())->value()
                : $schools->teacherDefault(self::SCHOOL_KEY, $user_id, $school, self::built_in())->effectiveValue();

            return self::closed_from_value($value);
        } catch (\Throwable $error) {
            return self::global_closed_ids();
        }
    }

    /**
     * Saves the open list. Without the school API this rewrites the site
     * option as before; with it, the school admin saves the school default and
     * any other manager saves their own version (platform errors propagate).
     *
     * @param array<int, string> $open_ids
     * @param array<int, string> $all_ids
     * @return string 'site', 'school' or 'teacher'
     */
    public static function save_open_ids(array $open_ids, array $all_ids, ?int $user_id = null, ?int $school = null): string {
        $open = array_map(
            static fn($id): string => sanitize_key((string) $id),
            $open_ids
        );
        $all = array_map(
            static fn($id): string => sanitize_key((string) $id),
            $all_ids
        );

        $open = array_values(array_filter(array_unique($open)));
        $all = array_values(array_filter(array_unique($all)));

        $schools = Runtime_Bridge::schools();
        if (null === $schools || null === $school || null === $user_id || $user_id < 1) {
            $closed = array_values(array_unique(array_merge(array_diff(self::global_closed_ids(), $all), array_diff($all, $open))));
            update_option(self::OPTION_NAME, $closed, false);
            self::$cache = array();

            return 'site';
        }

        $map = self::built_in();
        foreach ($all as $id) {
            $map[$id] = in_array($id, $open, true);
        }
        ksort($map);
        $target = self::edits_school_default($user_id, $school) ? 'school' : 'teacher';
        if ('school' === $target) {
            $schools->saveSchoolDefault($user_id, self::SCHOOL_KEY, '게임 공개', $school, $map);
        } else {
            $schools->saveTeacherDefault($user_id, self::SCHOOL_KEY, $school, $map);
        }
        if (! get_option(self::PER_SCHOOL_FLAG)) {
            update_option(self::PER_SCHOOL_FLAG, 1, false);
        }
        self::$cache = array();

        return $target;
    }

    /**
     * Built-in value: the site option as a game id => false map.
     *
     * @return array<string, bool>
     */
    public static function built_in(): array {
        $map = array();
        foreach (self::global_closed_ids() as $id) {
            $map[$id] = false;
        }

        return $map;
    }

    /**
     * Closed ids from a stored value; games the value does not mention follow
     * the site option.
     *
     * @return array<int, string>
     */
    public static function closed_from_value(mixed $value): array {
        if (! is_array($value)) {
            return self::global_closed_ids();
        }
        $closed = array();
        foreach (self::global_closed_ids() as $id) {
            if (! array_key_exists($id, $value)) {
                $closed[] = $id;
            }
        }
        foreach ($value as $id => $open) {
            if (is_string($id) && '' !== sanitize_key($id) && ! $open) {
                $closed[] = sanitize_key($id);
            }
        }

        return array_values(array_unique($closed));
    }

    /** Forgets per-request results (tests and saves). */
    public static function flush(): void {
        self::$cache = array();
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    public static function apply(array $definition): array {
        $game_id = sanitize_key((string) ($definition['id'] ?? ''));
        $is_open = '' === $game_id || self::is_open($game_id);
        $definition['isOpen'] = $is_open;

        if (! $is_open) {
            $definition['originalStatus'] = (string) ($definition['status'] ?? 'planned');
            $definition['originalStatusLabel'] = (string) ($definition['statusLabel'] ?? '');
            $definition['status'] = 'closed';
            $definition['statusLabel'] = __('비공개', 'edu-games');
        }

        return $definition;
    }
}
