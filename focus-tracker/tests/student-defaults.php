<?php
declare(strict_types=1);

// Isolated WordPress role/user contract model, with durable SQLite options.
// It deliberately does not use the integration fixture's permissive cap stub.
if (PHP_SAPI !== 'cli') { exit(1); }
define('FOCUS_TRACKER_PATH', dirname(__DIR__) . '/');
require_once FOCUS_TRACKER_PATH . 'src/Core/Autoloader.php';
\FocusTracker\Core\Autoloader::register();
$platform = dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform';
require_once $platform . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use FocusTracker\Addon\Runtime_Bridge;
use FocusTracker\Support\Capabilities;
use FocusTracker\Support\Student_Participation_Defaults as Defaults;

final class Student_Defaults_Test_Db {
    public string $prefix = 'wp_';
    public string $options = 'wp_options';
    public PDO $pdo;
    public function __construct() {
        $this->pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
        $this->pdo->exec('CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT NOT NULL)');
    }
    public function query(string $sql): int|false { return $this->pdo->exec($sql); }
    public function prepare(string $sql, ...$values): string {
        $i = 0;
        return preg_replace_callback('/%s/', function () use ($values, &$i): string { return $this->pdo->quote((string) $values[$i++]); }, $sql);
    }
}
$wpdb = new Student_Defaults_Test_Db();
$GLOBALS['student_fail_add'] = '';
$GLOBALS['student_fail_update'] = '';
function get_option(string $key, mixed $default = false): mixed {
    global $wpdb;
    $query = $wpdb->pdo->prepare('SELECT option_value FROM wp_options WHERE option_name = ?');
    $query->execute(array($key));
    $value = $query->fetchColumn();
    return $value === false ? $default : unserialize($value, array('allowed_classes' => false));
}
function add_option(string $key, mixed $value = '', string $deprecated = '', bool $autoload = true): bool {
    global $wpdb;
    if ($GLOBALS['student_fail_add'] === $key) { $GLOBALS['student_fail_add'] = ''; return false; }
    $query = $wpdb->pdo->prepare('INSERT INTO wp_options VALUES (?, ?) ON CONFLICT DO NOTHING');
    $query->execute(array($key, serialize($value)));
    return $query->rowCount() === 1;
}
function update_option(string $key, mixed $value, mixed $autoload = null): bool {
    global $wpdb;
    if ($GLOBALS['student_fail_update'] === $key) { $GLOBALS['student_fail_update'] = ''; return false; }
    $query = $wpdb->pdo->prepare('INSERT INTO wp_options VALUES (?, ?) ON CONFLICT DO UPDATE SET option_value = excluded.option_value');
    $query->execute(array($key, serialize($value)));
    return true;
}
function delete_option(string $key): bool {
    global $wpdb;
    $query = $wpdb->pdo->prepare('DELETE FROM wp_options WHERE option_name = ?');
    return $query->execute(array($key));
}
function wp_cache_delete(string $key, string $group = ''): bool { return true; }
function add_action(string $hook, callable $callback, int $priority = 10, int $accepted = 1): void { $GLOBALS['student_actions'][$hook][$priority][] = $callback; }
function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted = 1): void { $GLOBALS['student_filters'][$hook][] = $callback; }
function wp_clear_scheduled_hook(string $hook): void {}
function apply_filters(string $hook, mixed $value): mixed {
    foreach ($GLOBALS['student_filters'][$hook] ?? array() as $callback) { $value = $callback($value); }
    return $value;
}
function is_super_admin(?int $user_id = null): bool { return false; }
function get_user_by(string $field, int $value): object|false {
    return $field === 'id' && wp_get_current_user()->ID === $value ? wp_get_current_user() : false;
}

final class Student_Defaults_Test_Role {
    public function __construct(public string $name, public array $capabilities) {}
    public function add_cap(string $key, bool $grant = true): void {
        ++$GLOBALS['student_add_calls'];
        $this->capabilities[$key] = $grant;
        $roles = wp_roles();
        $roles->roles[$this->name]['capabilities'][$key] = $grant;
        update_option($roles->role_key, $roles->roles);
    }
    public function remove_cap(string $key): void {
        unset($this->capabilities[$key]);
        $roles = wp_roles();
        unset($roles->roles[$this->name]['capabilities'][$key]);
        update_option($roles->role_key, $roles->roles);
    }
}
final class Student_Defaults_Test_Roles {
    public string $role_key = 'wp_user_roles';
    public array $roles = array();
    public array $objects = array();
    public function __construct() { $this->for_site(); }
    public function for_site(mixed $site_id = null): void {
        $this->roles = get_option($this->role_key, array());
        $this->objects = array();
        foreach ($this->roles as $key => $row) { $this->objects[$key] = new Student_Defaults_Test_Role($key, $row['capabilities']); }
    }
}
function wp_roles(): Student_Defaults_Test_Roles { return $GLOBALS['student_roles']; }
function get_role(string $key): ?Student_Defaults_Test_Role { return wp_roles()->objects[$key] ?? null; }
final class Student_Defaults_Test_User {
    public array $allcaps = array();
    public int $refreshes = 0;
    public function __construct(public int $ID, public array $roles, public array $caps = array()) { $this->get_role_caps(); }
    public function get_role_caps(): array {
        ++$this->refreshes;
        $this->allcaps = array();
        foreach ($this->roles as $role) { $this->allcaps = array_merge($this->allcaps, get_role($role)?->capabilities ?? array()); }
        $this->allcaps = array_merge($this->allcaps, array_fill_keys($this->roles, true), $this->caps);
        return $this->allcaps;
    }
}
function wp_get_current_user(): Student_Defaults_Test_User { return $GLOBALS['student_current']; }
function current_user_can(string $key): bool { return wp_get_current_user()->ID > 0 && ! empty(wp_get_current_user()->allcaps[$key]); }
function is_user_logged_in(): bool { return wp_get_current_user()->ID > 0; }

$checks = 0;
$option = 'focus_tracker_student_participation_defaults';
$cap = Api\AddonCapabilityKeyV1::wordpress(Capabilities::PARTICIPATE);
function student_expect(mixed $expected, mixed $actual, string $why): void {
    global $checks;
    ++$checks;
    if ($expected !== $actual) { throw new RuntimeException($why . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)); }
}
function student_reset(array $caps = array('read' => true), bool $present = true): void {
    global $wpdb;
    $wpdb->query('DELETE FROM wp_options');
    $roles = array('administrator' => array('capabilities' => array('read' => true, 'manage_options' => true)),
        'oj_class_manager' => array('capabilities' => array('read' => true, 'oj_access_console' => true, 'oj_manage_classes' => true)));
    if ($present) { $roles['subscriber'] = array('capabilities' => $caps); }
    update_option('wp_user_roles', $roles);
    $GLOBALS['student_roles'] = new Student_Defaults_Test_Roles();
    $GLOBALS['student_current'] = new Student_Defaults_Test_User(10, array('subscriber'));
    $GLOBALS['student_add_calls'] = 0;
    $GLOBALS['student_fail_add'] = '';
    $GLOBALS['student_fail_update'] = '';
}

Defaults::register();
student_expect(array(), $GLOBALS['student_actions'] ?? array(), 'D-012: no init grant or migration is registered');
student_expect(array(Defaults::class, 'unprivileged_capabilities'), $GLOBALS['student_filters']['oj_platform_unprivileged_addon_capabilities'][0], 'Participation is declared through the platform unprivileged-cap contract');
student_expect(array('oj_addon_other_readonly', $cap), Defaults::unprivileged_capabilities(array('oj_addon_other_readonly', $cap)), 'The filter preserves other contracts and adds only the mapped participation key once');
student_expect(false, method_exists(Defaults::class, 'maybe_apply') || method_exists(Defaults::class, 'deactivate'), 'D-012: the addon has no automatic grant or deactivation revoke');

$runtime = new class implements Api\AddonRuntimeContextV1 {
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { return new Api\AddonRuntimeSnapshotV1('focus-tracker', '1.0.0-test', '>=2.3.22 <3.0.0', '2.3.22', '^1.4', '1.4.0', 'accepted', '', 'student-defaults', array(), 'student-defaults'); }
    public function contexts(): Api\AddonContextGatewayV1 {
        return new class implements Api\AddonContextGatewayV1 {
            public function listTeachingContexts(Api\AddonTeachingContextQueryV1 $q): Api\AddonContextPageV1 { throw new LogicException('Not needed'); }
            public function authorize(Api\AddonContextAccessRequestV1 $q): Api\AddonContextAccessDecisionV1 { throw new LogicException('Not needed'); }
            public function snapshot(Api\AddonContextSnapshotRequestV1 $q): Api\AddonContextSnapshotResultV1 { throw new LogicException('Not needed'); }
        };
    }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('Not needed'); }
};
Runtime_Bridge::connect($runtime);
student_reset();
student_expect(false, Capabilities::can_participate(), 'D-012: an accepted runtime alone never makes a learner a tracking participant');
student_expect(false, isset(get_role('subscriber')->capabilities[$cap]), 'D-012: the learner role is not modified by the addon');
student_expect(0, $GLOBALS['student_add_calls'], 'D-012: no role write happens without the permission screen');
student_expect(false, get_option($option, false), 'D-012: no ownership bookkeeping is written');

// A role grant made on the addon permission screen (참여) is honoured.
get_role('subscriber')->add_cap($cap, true);
wp_roles()->for_site();
wp_get_current_user()->get_role_caps();
student_expect(true, Capabilities::can_participate(), 'A learner role granted 참여 on the permission screen is tracked');
$identity = new \CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity(10, 'student', 'student@example.test', '학생', array('subscriber'));
$detector = new \CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress\WordPressPrivilegedAccountDetector();
student_expect(false, $detector->isPrivileged($identity), 'The actual platform detector keeps a granted participant a normal learner');
wp_get_current_user()->caps['oj_manage_users'] = true;
wp_get_current_user()->get_role_caps();
student_expect(true, $detector->isPrivileged($identity), 'The participation declaration cannot exempt a core management capability');
unset(wp_get_current_user()->caps['oj_manage_users']);
wp_get_current_user()->caps['oj_addon_other_sensitive'] = true;
wp_get_current_user()->get_role_caps();
student_expect(true, $detector->isPrivileged($identity), 'Undeclared addon capabilities retain privileged-account protection');
unset(wp_get_current_user()->caps['oj_addon_other_sensitive']);
wp_get_current_user()->get_role_caps();
student_expect(false, Capabilities::can_view_self(), 'Participation does not imply unrelated learner capabilities');
student_expect(false, Capabilities::can_manage(), 'Participation never implies educator access');
student_expect(false, Capabilities::can_manage_settings(), 'Participation never implies the operator settings capability');
$GLOBALS['student_current'] = new Student_Defaults_Test_User(11, array('subscriber'));
student_expect(true, Capabilities::can_participate(), 'A newly created learner inherits the role grant');
$GLOBALS['student_current'] = new Student_Defaults_Test_User(12, array('subscriber'), array($cap => false));
student_expect(false, Capabilities::can_participate(), 'An individual learner denial overrides role inheritance');
$GLOBALS['student_current'] = new Student_Defaults_Test_User(13, array('oj_class_manager'));
student_expect(false, Capabilities::can_participate(), 'A teacher without the learner role gets no participation right');
$GLOBALS['student_current'] = new Student_Defaults_Test_User(0, array('subscriber'));
student_expect(false, Capabilities::can_participate(), 'Guest requests cannot participate even if a role model carries a grant');
$GLOBALS['student_current'] = new Student_Defaults_Test_User(14, array('administrator'));
student_expect(false, Capabilities::can_manage_settings(), 'D-012: a WordPress administrator without the addon operator capability cannot change settings');
$GLOBALS['student_current'] = new Student_Defaults_Test_User(14, array('administrator'), array(Api\AddonCapabilityKeyV1::wordpress(Capabilities::SETTINGS) => true));
student_expect(true, Capabilities::can_manage_settings(), 'The operator settings capability opens settings');
$GLOBALS['student_current'] = new Student_Defaults_Test_User(10, array('subscriber'));
get_role('subscriber')->remove_cap($cap);
wp_roles()->for_site();
wp_get_current_user()->get_role_caps();
student_expect(false, Capabilities::can_participate(), 'A permission-screen revocation stops tracking and is never restored');

// Existing grants from the former one-time default stay as they are.
student_reset(array('read' => true, $cap => true));
update_option($option, array('schemaVersion' => 1, 'status' => 'complete', 'owned' => true));
Defaults::register();
student_expect(true, get_role('subscriber')->capabilities[$cap], 'D-012: an existing learner grant is not revoked by the addon');
student_expect(true, Capabilities::can_participate(), 'An existing learner grant keeps tracking working');

// Execute the real standalone uninstall entry, including its legacy ownership rules.
define('WP_UNINSTALL_PLUGIN', true);
require dirname(__DIR__) . '/uninstall.php';
student_expect(false, get_option($option, false), 'Uninstall removes the legacy migration record');
student_expect(false, isset(get_role('subscriber')->capabilities[$cap]), 'Uninstall removes only the grant recorded as its own former default');
student_reset(array('read' => true, $cap => true));
require dirname(__DIR__) . '/uninstall.php';
student_expect(true, get_role('subscriber')->capabilities[$cap], 'Uninstall preserves a role grant made on the permission screen');
student_reset(array('read' => true, $cap => false));
require dirname(__DIR__) . '/uninstall.php';
student_expect(false, get_role('subscriber')->capabilities[$cap], 'Uninstall preserves an explicit role denial');
student_expect(array('read' => true, 'manage_options' => true), get_role('administrator')->capabilities, 'Uninstall leaves other role capabilities unchanged');

echo "Student participation permissions: {$checks} SQL-backed role checks passed\n";
