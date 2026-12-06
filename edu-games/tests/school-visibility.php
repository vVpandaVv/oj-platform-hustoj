<?php
declare(strict_types=1);

// D-013 phase 6b: game visibility as a school default with teacher versions,
// the manage REST endpoints, the realtime change log and the old-platform
// fallback. php tests/school-visibility.php [oj-platform dir]

namespace CodingPanda\OjPlatform\AddonApi\V1 {
    if (! class_exists(AddonCapabilityKeyV1::class, false)) {
        final class AddonCapabilityKeyV1 { public static function wordpress(string $key): string { return 'oj_addon_' . $key; } }
    }
}

namespace {
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use EduGames\Addon\AiModelLab\Runtime_Bridge;
use EduGames\Games\Game_Visibility as V;
use EduGames\Rest\Controllers\Games_Admin_Controller as Admin;

$platform = rtrim($argv[1] ?? dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform', '/\\');
define('EDU_GAMES_FILE', dirname(__DIR__) . '/edu-games.php');
define('EDU_GAMES_PATH', dirname(__DIR__) . '/');
define('EDU_GAMES_VERSION', 'test');
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\EduGames\Core\Autoloader::register();
$GLOBALS['edu_games_platform'] = $platform;
require __DIR__ . '/fixtures/fake-school-gateway.php';

$options = array('edu_games_closed_games' => array('cipher-vault'), 'edu_games_binary_team_secret' => str_repeat('s', 40));
$user = 0;
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (! $ok) { throw new RuntimeException($message); } }
function get_option($key, $default = false) { global $options; return $options[$key] ?? $default; }
function update_option($key, $value, $autoload = null) { global $options; $options[$key] = $value; return true; }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function get_current_user_id() { global $user; return $user; }
function __($text, $domain = null) { return $text; }
function home_url($path = '') { return 'https://school.test' . $path; }
function do_action(...$args) {}
function rest_ensure_response($value) { return $value; }
function edu_games_registry() {
    return new class {
        public function catalog(bool $visibility): array {
            return array('binary-conversion' => array('id' => 'binary-conversion'), 'cipher-vault' => array('id' => 'cipher-vault'), 'code-typing' => array('id' => 'code-typing'));
        }
    };
}
class WP_Error { public function __construct(public string $code, public string $message, public array $data = array()) {} }
class WP_REST_Request {
    public function __construct(private array $query = array(), private ?array $json = null) {}
    public function get_param($key) { return $this->query[$key] ?? null; }
    public function get_json_params() { return $this->json; }
}

$gateway = new Edu_Games_Fake_School_Gateway();
$runtime = new class ($gateway) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
    public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException('unused'); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException('unused'); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
};
$as = static function (int $id): void { global $user; $user = $id; V::flush(); };
$list = static function (?int $school = null): array {
    $open = array();
    foreach (Admin::list_games(new WP_REST_Request(null === $school ? array() : array('school' => $school))) as $game) {
        $open[$game['id']] = $game['isOpen'];
    }
    return $open;
};
$save = static fn (array $open, ?int $school = null) => Admin::save_visibility(new WP_REST_Request(array(), array('openIds' => $open) + (null === $school ? array() : array('school' => $school))));

// Older platform: the site option stays the only rule.
Runtime_Bridge::reset(null);
$as(30);
check(! V::is_open('cipher-vault') && V::is_open('binary-conversion'), 'old platform reads the site option');
$as(11);
check($save(array('binary-conversion'))['target'] === 'site', 'old platform saves the site option');
check($options['edu_games_closed_games'] === array('cipher-vault', 'code-typing'), 'site option rewritten as before');
check(! isset($options[V::PER_SCHOOL_FLAG]), 'no per-school flag without the school API');
$options['edu_games_closed_games'] = array('cipher-vault');

// School API, nothing saved: the site option is the built-in value.
Runtime_Bridge::reset($runtime);
$as(30);
check(! V::is_open('cipher-vault') && V::is_open('code-typing'), 'built-in value keeps behaviour');
$as(0);
check(! V::is_open('cipher-vault'), 'guest uses the default school built-in value');

// A teacher (not school admin) saves their own version; the school default stays.
$as(11);
check($list() === array('binary-conversion' => true, 'cipher-vault' => false, 'code-typing' => true), 'teacher sees built-in value');
$result = $save(array('binary-conversion', 'cipher-vault', 'code-typing'));
check($result['target'] === 'teacher' && str_contains($result['bannerHtml'], 'ojp-fork-banner'), 'teacher saves own version and gets the banner');
check(! isset($gateway->defaults['game_visibility|5']), 'school default untouched by a teacher');
check($options['edu_games_closed_games'] === array('cipher-vault'), 'site option untouched with the school API');
check(! empty($options[V::PER_SCHOOL_FLAG]), 'relay flag set after the first school save');
$as(11);
check(V::is_open('cipher-vault'), 'teacher\'s own version applies to the teacher');
$as(12);
check(! V::is_open('cipher-vault'), 'other teacher still follows the school default');
$as(30);
check(! V::is_open('cipher-vault'), 'student follows the school default, not a teacher version');

// The school admin saves the school default.
$as(7);
$result = $save(array('cipher-vault'));
check($result['target'] === 'school' && ! isset($result['bannerHtml']), 'school admin saves the school default');
check($gateway->defaults['game_visibility|5']['value'] === array('binary-conversion' => false, 'cipher-vault' => true, 'code-typing' => false), 'school default is a per-game map');
$as(30);
check(V::is_open('cipher-vault') && ! V::is_open('binary-conversion'), 'student follows the new school default');
$as(40);
check(! V::is_open('cipher-vault') && V::is_open('binary-conversion'), 'another school keeps its own (built-in) value');
$as(11);
check(V::is_open('binary-conversion'), 'teacher version still wins for that teacher');
$gateway->returnToSchoolDefault(11, 'game_visibility', 5);
$as(11);
check(! V::is_open('binary-conversion'), 'teacher back on the school default');

// A teacher in two schools: open when any of their schools opens it.
$gateway->defaults['game_visibility|6'] = array('revision' => 1, 'value' => array('code-typing' => true, 'cipher-vault' => false));
$as(13);
check(V::is_open('code-typing') && V::is_open('cipher-vault'), 'union over the teacher\'s schools');
check($list(6) === array('binary-conversion' => true, 'cipher-vault' => false, 'code-typing' => true), 'manage list follows the chosen school');
check($save(array('code-typing'), 6)['target'] === 'teacher' && isset($gateway->variants['game_visibility|6|13']), 'teacher version saved for the chosen school');
check($save(array('code-typing'), 99)['target'] === 'teacher' && ! isset($gateway->variants['game_visibility|99|13']), 'unknown school falls back to the home school');

// Platform refusal becomes a readable REST error.
$gateway->members[11] = array(5);
$broken = new class extends Edu_Games_Fake_School_Gateway {
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void {
        throw new Api\AddonSchoolExceptionV1(new Api\AddonApiProblemV1('addon_access_denied', '이 학교 소속이 아닙니다.', 'edu-games-test', false));
    }
};
Runtime_Bridge::reset(new class ($broken) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
    public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException('unused'); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException('unused'); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
});
$as(11);
$error = $save(array());
check($error instanceof WP_Error && $error->data['status'] === 403 && $error->message === '이 학교 소속이 아닙니다.', 'refusal shown as 403');

// Learner teachers (AddonLearnerTeachersV1): a teacher's version reaches their students.
$taught = new Edu_Games_Fake_School_Gateway_With_Teachers();
$taught->members[31] = array(5);
$taught->defaults['game_visibility|5'] = array('revision' => 1, 'value' => array('binary-conversion' => false, 'cipher-vault' => false, 'code-typing' => false));
$taught->variants['game_visibility|5|11'] = array('value' => array('binary-conversion' => true, 'cipher-vault' => false, 'code-typing' => false), 'active' => true, 'base' => 1);
$taught->variants['game_visibility|5|12'] = array('value' => array('binary-conversion' => false, 'cipher-vault' => false, 'code-typing' => true), 'active' => false, 'base' => 1);
$taught->variants['game_visibility|6|20'] = array('value' => array('cipher-vault' => true), 'active' => true, 'base' => 0);
Runtime_Bridge::reset(new class ($taught) implements Api\AddonSchoolRuntimeContextV1 {
    public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
    public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
    public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException('unused'); }
    public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException('unused'); }
    public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException('unused'); }
});
$as(30);
check(V::is_open('binary-conversion'), 'student gets the version of a teacher who uses one');
check(! V::is_open('code-typing'), 'a kept but unused teacher version does not apply');
check(! V::is_open('cipher-vault'), 'teacher from another school does not apply');
$as(31);
check(! V::is_open('binary-conversion'), 'student without teachers follows the school default');
$taught->variants['game_visibility|5|11']['active'] = false;
$as(30);
check(! V::is_open('binary-conversion'), 'teacher back on the school default: student follows it');

// Realtime settings: site policy, recorded in the change log.
Runtime_Bridge::reset($runtime);
$as(1);
\EduGames\Multiplayer\Realtime_Settings::save(array('enabled' => true, 'public_url' => 'wss://school.test/edu-games-live'));
$change = end($gateway->siteChanges);
check($change['key'] === 'realtime' && $change['actorUserId'] === 1 && $change['after']['enabled'] === true && $change['before']['enabled'] === false && ! $change['sensitive'], 'realtime save recorded as a site change');
$count = count($gateway->siteChanges);
\EduGames\Multiplayer\Realtime_Settings::save(array('enabled' => true, 'public_url' => 'wss://school.test/edu-games-live'));
check(count($gateway->siteChanges) === $count, 'unchanged save not recorded');
check(! str_contains(json_encode($gateway->siteChanges), str_repeat('s', 40)), 'relay secret never in the change log');

// The SHORTINIT relay stops reading the site option once school values exist.
$relay = (string) file_get_contents(dirname(__DIR__) . '/binary-relay.php');
check(substr_count($relay, "!get_option('edu_games_visibility_per_school')&&in_array(\$game,(array)get_option('edu_games_closed_games'") === 2, 'relay honours the per-school flag');

echo "PASS: {$checks} school visibility, teacher version, change log and fallback checks.\n";
}
