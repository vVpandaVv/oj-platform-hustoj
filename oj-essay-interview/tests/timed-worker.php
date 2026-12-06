<?php
declare(strict_types=1);

namespace OJ\EssayInterview {
    // The Store integration tests cover the transactional deadline and expected-session checks.
    final class Store
    {
        public static array $calls = [];
        public static mixed $result = 'graded';

        public static function maybeUpgrade(): bool { return true; }

        public static function finalize(int $assignment, int $student, ?int $expectedSessionId): string|\WP_Error
        {
            self::$calls[] = [$assignment, $student, $expectedSessionId, \get_current_user_id()];
            if (self::$result instanceof \Throwable) {
                throw self::$result;
            }
            return self::$result;
        }
    }
}

namespace {
    use OJ\EssayInterview\Core\Plugin;
    use OJ\EssayInterview\Store;

    const ARRAY_A = 'ARRAY_A';
    final class WP_Error {}
    function is_wp_error(mixed $result): bool { return $result instanceof WP_Error; }
    function add_action(string $hook, mixed $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $GLOBALS['hooks'][$hook] = [$callback, $acceptedArgs];
    }
    function add_filter(string $hook, mixed $callback): void {}
    function get_current_user_id(): int { return $GLOBALS['actor']; }
    function wp_set_current_user(int $user): void { $GLOBALS['actor'] = $user; }
    function user_can(int $user, string $capability): bool
    {
        return $user === 21 && $capability === 'oj_addon_oj_essay_interview_learn';
    }
    function wp_schedule_single_event(int $timestamp, string $hook, array $args): bool
    {
        $GLOBALS['events'][] = [$timestamp, $hook, $args];
        return true;
    }
    function check(bool $value, string $message): void
    {
        if (!$value) {
            throw new RuntimeException($message);
        }
    }
    function runEvent(array $event): void
    {
        [, $hook, $args] = $event;
        [$callback, $accepted] = $GLOBALS['hooks'][$hook];
        $callback(...array_slice($args, 0, $accepted));
    }
    function expectRetry(int $session, int $retry, int $earliest): void
    {
        $events = $GLOBALS['events'];
        check(count($events) === 1, 'Exactly one retry is scheduled');
        [$stamp, $hook, $args] = $events[0];
        $delay = 60 * (2 ** ($retry - 1));
        check($hook === 'oj_essay_interview_timed_end' && $args === [$session, $stamp, $retry]
            && $stamp >= $earliest + $delay && $stamp <= time() + $delay, 'Retry preserves identity, timestamp and exponential backoff');
        $GLOBALS['events'] = [];
    }

    $capabilityPath = dirname(__DIR__, 2) . '/oj-platform-judge0/src/AddonApi/V1';
    if (!is_dir($capabilityPath)) {
        $capabilityPath = dirname(__DIR__, 2) . '/oj-platform/src/AddonApi/V1';
    }
    require $capabilityPath . '/Internal/ValueValidator.php';
    require $capabilityPath . '/AddonCapabilityKeyV1.php';
    require dirname(__DIR__) . '/src/Core/Plugin.php';
    require dirname(__DIR__) . '/src/StudentNotes.php';
    $actor = 91;
    $events = [];
    $hooks = [];
    $wpdb = new class {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public PDO $db;
        public function __construct()
        {
            $this->db = new PDO('sqlite::memory:');
            $this->db->exec("CREATE TABLE wp_oj_essay_sessions (id INTEGER PRIMARY KEY, assignment_id INTEGER, student_id INTEGER, status TEXT);
                INSERT INTO wp_oj_essay_sessions VALUES (1, 10, 21, 'active'), (2, 10, 21, 'graded'), (3, 10, 21, 'assigned'),
                    (4, 10, 22, 'pending'), (5, 10, 21, 'processing'), (6, 10, 21, 'pending')");
        }
        public function prepare(string $sql, int $id): string { return str_replace('%d', (string) $id, $sql); }
        public function get_row(string $sql, string $format): ?array
        {
            return $this->last_error ? null : ($this->db->query($sql)->fetch(PDO::FETCH_ASSOC) ?: null);
        }
    };
    Plugin::boot();
    $due = time() - 5;
    Plugin::scheduleTimedEnd(5, $due);
    $job = array_pop($events);
    check($job === [$due, 'oj_essay_interview_timed_end', [5, $due, 0]] && $hooks[$job[1]][1] === 3,
        'The WP-Cron hook accepts all three actual scheduled arguments');
    $now = time();
    runEvent($job);
    expectRetry(5, 1, $now);
    ($hooks['plugins_loaded'][0])();
    Plugin::finishTimedAttempt(1, time() + 30);
    foreach ([999, 2, 3, 4] as $id) {
        Plugin::finishTimedAttempt($id, $due);
    }
    check(Store::$calls === [] && $events === [] && $actor === 91, 'Future, missing, completed, not started and unauthorized attempts do no grading work');
    $wpdb->last_error = 'temporarily offline';
    $now = time();
    Plugin::finishTimedAttempt(5, $due);
    expectRetry(5, 1, $now);
    $wpdb->last_error = '';
    runEvent($job);
    check(Store::$calls === [[10, 21, 5, 21]] && $actor === 91 && !$events,
        'The original attempt is graded under its student and restores the caller');
    Store::$result = 'skipped';
    Plugin::finishTimedAttempt(1, $due);
    check(end(Store::$calls) === [10, 21, 1, 21] && !$events, 'A delayed event never substitutes the latest attempt for the scheduled id or retries a skipped one');
    foreach (['busy', new WP_Error(), new RuntimeException('provider interrupted')] as $result) {
        Store::$result = $result;
        $now = time();
        Plugin::finishTimedAttempt(6, $due, 2);
        expectRetry(6, 3, $now);
        check(end(Store::$calls) === [10, 21, 6, 21] && $actor === 91, 'Caller is restored on busy, failure and exception');
    }
    Store::$result = 'busy';
    Plugin::finishTimedAttempt(5, $due, 5);
    check(!$events && $actor === 91, 'Retry limit is respected');
    echo "Timed WP-Cron attempt worker OK\n";
}
