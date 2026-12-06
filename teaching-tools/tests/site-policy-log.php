<?php
declare(strict_types=1);

// D-013 phase 6b: realtime server, secret, retention and session-hours saves
// are site policy recorded in 운영 › 변경 기록 (Addon API 1.14); older
// platforms record nothing. php tests/site-policy-log.php
// Uses the in-memory school gateway of the sibling Edu Games tests.

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use TeachingTools\Addon\Seating\Runtime_Bridge;
use TeachingTools\Admin\Realtime_Settings_Page as Page;

require dirname(__DIR__, 2) . '/edu-games/tests/fixtures/fake-school-gateway.php';
$options = array('teaching_tools_realtime' => array('enabled' => true, 'public_url' => 'wss://school.test/classroom-live', 'secret' => str_repeat('a', 48)));
$user = 5;
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (! $ok) { throw new RuntimeException($message); } }
function get_option(string $key, mixed $default = false): mixed { global $options; return $options[$key] ?? $default; }
function update_option(string $key, mixed $value, mixed $autoload = null): bool { global $options; $options[$key] = $value; return true; }
function get_current_user_id(): int { global $user; return $user; }
function home_url(string $path = ''): string { return 'https://school.test' . $path; }
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function untrailingslashit(string $value): string { return rtrim($value, '/'); }
function esc_url_raw(string $url, array $protocols = array()): string { return $url; }
foreach (array('Support/Realtime_Settings', 'Addon/Seating/Runtime_Bridge', 'Admin/Realtime_Settings_Page') as $class) {
    require_once dirname(__DIR__) . '/src/' . $class . '.php';
}
$save = static function (array $realtime, int $days, int $hours) use (&$options): void {
    $before = Page::policy();
    TeachingTools\Support\Realtime_Settings::save($realtime);
    $options['teaching_tools_retention_days'] = $days;
    $options['teaching_tools_active_session_hours'] = $hours;
    Page::record_changes($before, Page::policy());
};

// Older platform: nothing to record, nothing breaks.
Runtime_Bridge::reset(null);
$save(array('enabled' => false, 'public_url' => 'wss://school.test/classroom-live'), 30, 12);
check($options['teaching_tools_realtime']['enabled'] === false, 'old platform still saves');

$gateway = new Edu_Games_Fake_School_Gateway();
Runtime_Bridge::reset(new class ($gateway) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
    public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException('unused'); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException('unused'); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
});

// Unchanged save: no record.
$save(array('enabled' => false, 'public_url' => 'wss://school.test/classroom-live'), 30, 12);
check($gateway->siteChanges === array(), 'unchanged save not recorded');

// Server and retention change: two plain records.
$save(array('enabled' => true, 'public_url' => 'wss://school.test/live'), 45, 12);
$keys = array_column($gateway->siteChanges, 'key');
check($keys === array('realtime', 'retention_days'), 'changed values recorded once each: ' . implode(',', $keys));
check($gateway->siteChanges[0]['before'] === array('enabled' => false, 'public_url' => 'wss://school.test/classroom-live')
    && $gateway->siteChanges[0]['after'] === array('enabled' => true, 'public_url' => 'wss://school.test/live')
    && $gateway->siteChanges[0]['actorUserId'] === 5, 'realtime before/after without the secret');
check($gateway->siteChanges[1]['before'] === 30 && $gateway->siteChanges[1]['after'] === 45, 'retention days recorded');

// New secret: recorded as sensitive without values.
$gateway->siteChanges = array();
$save(array('enabled' => true, 'public_url' => 'wss://school.test/live', 'secret' => str_repeat('b', 48)), 45, 24);
check(array_column($gateway->siteChanges, 'key') === array('realtime.secret', 'active_session_hours'), 'secret and session hours recorded: ' . json_encode($gateway->siteChanges));
check($gateway->siteChanges[0]['sensitive'] === true && $gateway->siteChanges[0]['before'] === null && $gateway->siteChanges[0]['after'] === null, 'secret marked sensitive with no value');
check(! str_contains(json_encode($gateway->siteChanges), str_repeat('b', 48)) && ! str_contains(json_encode($gateway->siteChanges), str_repeat('a', 48)), 'secret never in the log');

// Automatic secret creation is not an admin change and is not recorded.
$gateway->siteChanges = array();
$options['teaching_tools_realtime']['secret'] = '';
TeachingTools\Support\Realtime_Settings::ensure_secret();
check($gateway->siteChanges === array(), 'auto-generated secret not recorded');

// Logged-out actor (never through the admin form): nothing recorded.
$user = 0;
$save(array('enabled' => false, 'public_url' => 'wss://school.test/live'), 10, 1);
check($gateway->siteChanges === array(), 'no actor, no record');

echo "PASS: {$checks} site policy change-log checks.\n";
