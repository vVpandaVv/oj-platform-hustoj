<?php
declare(strict_types=1);

// D-013 phase 6b: teaching defaults per school with teacher versions, site
// policy changes in the platform change log, and the unchanged behaviour on a
// platform without the school gateway. Uses an in-memory AddonSchoolGatewayV1.

require __DIR__ . '/test-bootstrap.php';

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use FocusTracker\Addon\Console_Defaults_Page_Handler;
use FocusTracker\Addon\Console_Settings_Page_Handler;
use FocusTracker\Addon\Runtime_Bridge;
use FocusTracker\Support\School_Defaults;
use FocusTracker\Support\Settings;

$checks = 0;
function school_assert(bool $value, string $message): void {
    global $checks;
    if (! $value) { throw new RuntimeException($message); }
    $checks++;
}

/** School 5: admin 7, teachers 11 and 12, student 30. Site operator 1 (school 0). */
final class Focus_Fake_Schools implements Api\AddonSchoolGatewayV1 {
    public array $schoolValues = array();
    public array $own = array();
    public array $using = array();
    public array $siteChanges = array();
    private array $members = array(1 => array(0), 7 => array(5), 11 => array(5), 12 => array(5), 30 => array(5));
    public function schoolKeysOf(int $userId): array { return $this->members[$userId] ?? array(0); }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function isSchoolAdmin(int $userId, int $schoolKey): bool { return $userId === 1 || ($userId === 7 && $schoolKey === 5); }
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolName(int $schoolKey): string { return $schoolKey === 5 ? '한빛중학교' : ''; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void {
        if ($before !== $after) { $this->siteChanges[] = compact('actorUserId', 'key', 'label', 'before', 'after', 'sensitive'); }
    }
    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void {}
    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): Api\AddonSchoolDefaultV1 {
        $saved = $this->schoolValues[$key][$schoolKey] ?? null;
        return $saved === null ? new Api\AddonSchoolDefaultV1(0, $builtIn) : new Api\AddonSchoolDefaultV1($saved[0], $saved[1]);
    }
    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): Api\AddonTeacherDefaultV1 {
        $school = $this->schoolDefault($key, $schoolKey, $builtIn);
        $own = $this->own[$key][$userId] ?? null;
        $using = $own !== null && ($this->using[$key][$userId] ?? false);
        return new Api\AddonTeacherDefaultV1($school->value(), $school->revision(), $own, $own !== null, $using, $own === null ? 0 : $school->revision(), array());
    }
    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int {
        if (! $this->isSchoolAdmin($actorUserId, $schoolKey)) { throw new Api\AddonSchoolExceptionV1(new Api\AddonApiProblemV1('addon_access_denied', '학교 관리자가 아닙니다.', 'school-test', false)); }
        $revision = ($this->schoolValues[$key][$schoolKey][0] ?? 0) + 1;
        $this->schoolValues[$key][$schoolKey] = array($revision, $value);
        return $revision;
    }
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void {
        if (! $this->belongsTo($actorUserId, $schoolKey) || $actorUserId === 13) { throw new Api\AddonSchoolExceptionV1(new Api\AddonApiProblemV1('addon_access_denied', '소속 학교가 아닙니다.', 'school-test', false)); }
        $this->own[$key][$actorUserId] = $value;
        $this->using[$key][$actorUserId] = true;
    }
    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void { $this->using[$key][$actorUserId] = false; }
    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void { $this->using[$key][$actorUserId] = isset($this->own[$key][$actorUserId]); }
    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array {
        $rows = array();
        foreach ($this->using[$key] ?? array() as $userId => $using) { if ($using) { $rows[] = array('userId' => $userId, 'baseRevision' => 0, 'changedKeys' => array(), 'updatedAt' => ''); } }
        return $rows;
    }
    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string {
        return '<div class="ojp-fork-banner" data-test-banner="' . $userId . '">' . (($this->using[$key][$userId] ?? false) ? '내 버전 사용 중' : '학교 기본값을 따르는 중') . '</div>';
    }
    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): Api\AddonSharedItemV1 { throw new LogicException('unused'); }
    public function sharedItem(string $itemType, int $itemId): ?Api\AddonSharedItemV1 { return null; }
    public function canViewShared(int $userId, string $itemType, int $itemId): ?bool { return null; }
    public function canEditShared(int $userId, string $itemType, int $itemId): ?bool { return null; }
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array { return array(); }
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string { return ''; }
    public function forgetShared(string $itemType, int $itemId): void {}
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void {}
}

$render = static function (object $handler, string $route, int $user, array $query = array()): string {
    $GLOBALS['focus_test_user_id'] = $user;
    $response = $handler->handle(new Api\AddonPageRequestV1($route, $user, array(), $query, 'ko_KR', 'school-defaults-test'));
    return (string) (method_exists($response, 'body') ? $response->body() : json_encode($response));
};

// 1. Older platform: the site option is everything, nothing is logged.
Runtime_Bridge::use_schools(null);
update_option('focus_tracker_settings', array('weight_focus' => 9.0, 'weight_selfreg' => 5.0, 'checks_enabled' => false, 'check_daily_limit' => 4));
School_Defaults::forget();
school_assert(! School_Defaults::available(), 'Without the API 1.14 gateway school defaults are off');
$site = School_Defaults::for_teacher(11);
school_assert($site['weight_focus'] === 9.0 && $site['weight_selfreg'] === 5.0 && $site['weight_activity'] === 6.0, 'Older platforms keep the site weights');
school_assert($site['checks_enabled'] === false && $site['check_daily_limit'] === 4 && $site['activity_window_seconds'] === 30, 'Older platforms keep the site check settings');
school_assert(School_Defaults::for_student(30) === $site, 'Students also read the site option on older platforms');
school_assert(School_Defaults::check_policy(array(array('owner_user_id' => 11)))['enabled'] === false, 'Site check switch applies without the gateway');
school_assert(Console_Defaults_Page_Handler::save(7, array('weight_focus' => 1)) === 'failed', 'Nothing is saved as a school default without the gateway');
$old_settings = $render(new Console_Settings_Page_Handler(), 'addon.focus_tracker.settings', 1);
school_assert(str_contains($old_settings, 'name="weight_focus"') && str_contains($old_settings, 'name="check_daily_limit"'), 'Older platforms keep the teaching fields on 설정');
$old_defaults = $render(new Console_Defaults_Page_Handler(), 'addon.focus_tracker.defaults', 11);
school_assert(str_contains($old_defaults, '수업 기본값을 열 수 없습니다'), 'The 기본값 page explains the older platform');

// 2. API 1.14: the site option is the built-in fallback until somebody saves.
$schools = new Focus_Fake_Schools();
Runtime_Bridge::use_schools($schools);
School_Defaults::forget();
school_assert(School_Defaults::available(), 'The school gateway switches school defaults on');
school_assert(School_Defaults::for_teacher(11) === $site && School_Defaults::for_student(30) === $site, 'No save: every school sees the former site values');
school_assert($schools->schoolValues === array() && $schools->own === array(), 'Reading defaults writes nothing (no boot migration)');

// 3. The school admin saves the school default.
$GLOBALS['focus_test_user_id'] = 7;
school_assert(Console_Defaults_Page_Handler::save(7, array('weight_focus' => '10', 'weight_selfreg' => '4', 'weight_activity' => '6', 'activity_window_seconds' => '45', 'checks_enabled' => '1', 'check_cooldown_seconds' => '600', 'check_daily_limit' => '2')) === 'saved_school', 'A school admin saves the school default');
$school_value = $schools->schoolValues[School_Defaults::KEY][5][1];
school_assert($school_value['weight_focus'] === 10.0 && $school_value['checks_enabled'] === true && $school_value['activity_window_seconds'] === 45, 'The school default holds the sanitised values');
school_assert(School_Defaults::for_teacher(11)['weight_focus'] === 10.0 && School_Defaults::for_teacher(12)['check_daily_limit'] === 2, 'Teachers of the school follow the school default');
school_assert(School_Defaults::for_student(30)['activity_window_seconds'] === 45, 'Students without teacher context use their school default');
school_assert(School_Defaults::for_teacher(1)['weight_focus'] === 9.0, 'Another school keeps the built-in fallback');
school_assert(get_option('focus_tracker_settings')['weight_focus'] === 9.0, 'The site option is untouched by school saves');

// 4. A teacher saves their own version; the school default stays.
$GLOBALS['focus_test_user_id'] = 11;
school_assert(Console_Defaults_Page_Handler::save(11, array('weight_focus' => '500', 'weight_selfreg' => '-3', 'weight_activity' => 'x', 'activity_window_seconds' => '1', 'check_cooldown_seconds' => '5', 'check_daily_limit' => '99')) === 'saved_own', 'A teacher saves their own version');
$own = School_Defaults::for_teacher(11);
school_assert($own['weight_focus'] === 100.0 && $own['weight_selfreg'] === 0.0 && $own['weight_activity'] === 6.0, 'Weights are clamped; malformed values keep the base');
school_assert($own['activity_window_seconds'] === 5 && $own['check_cooldown_seconds'] === 60 && $own['check_daily_limit'] === 20, 'Window and check frequency are clamped');
school_assert($own['checks_enabled'] === false, 'An unchecked box turns learning checks off');
school_assert($schools->schoolValues[School_Defaults::KEY][5][0] === 1 && School_Defaults::for_teacher(12)['weight_focus'] === 10.0, 'The school default and other teachers are unchanged');

school_assert(Console_Defaults_Page_Handler::save(13, array('weight_focus' => 1)) === 'denied', 'A platform refusal becomes the denied notice');

// 5. Running activities use their owners' values.
school_assert(School_Defaults::for_activity(array('owner_user_id' => 11))['activity_window_seconds'] === 5, 'An activity uses its owner\'s window');
$policy = School_Defaults::check_policy(array(array('owner_user_id' => 11), array('owner_user_id' => 12)));
school_assert($policy === array('enabled' => true, 'cooldown' => 600, 'limit' => 2), 'Overlapping activities: on when any owner enables, strictest of the enabling owners');
school_assert(School_Defaults::check_policy(array(array('owner_user_id' => 11)))['enabled'] === false, 'A teacher who turned checks off stops them for their activities');
school_assert(School_Defaults::check_policy(array())['enabled'] === false, 'No running activity means no checks');

// 6. Screens: teacher banner and fork-only save label, admin school label, settings page site policy only.
$teacher_page = $render(new Console_Defaults_Page_Handler(), 'addon.focus_tracker.defaults', 11, array('ftk_notice' => 'saved_own'));
school_assert(str_contains($teacher_page, 'data-test-banner="11"') && strpos($teacher_page, 'data-test-banner') < strpos($teacher_page, '<form'), 'The fork banner sits under the header, before the form');
school_assert(str_contains($teacher_page, '내 버전 저장') && str_contains($teacher_page, '학교 기본값은 바뀌지 않았습니다'), 'Teachers save their own version');
school_assert(str_contains($teacher_page, 'value="100"'), 'The teacher edits their effective value');
$admin_page = $render(new Console_Defaults_Page_Handler(), 'addon.focus_tracker.defaults', 7);
school_assert(str_contains($admin_page, '학교 기본값 저장') && str_contains($admin_page, '한빛중학교') && ! str_contains($admin_page, 'data-test-banner'), 'The school admin edits the school default without a banner');
school_assert(str_contains($admin_page, '교사 1명이 자기 버전을'), 'The school admin sees how many teachers forked');
$GLOBALS['focus_test_allowed'] = false;
school_assert(str_contains($render(new Console_Defaults_Page_Handler(), 'addon.focus_tracker.defaults', 11), '권한이 없습니다'), 'Without the activity-management capability the page is closed');
unset($GLOBALS['focus_test_allowed']);
$settings_page = $render(new Console_Settings_Page_Handler(), 'addon.focus_tracker.settings', 1);
school_assert(! str_contains($settings_page, 'name="weight_focus"') && ! str_contains($settings_page, 'name="checks_enabled"') && ! str_contains($settings_page, 'name="activity_window_seconds"'), '설정 shows no teaching fields with the gateway');
school_assert(str_contains($settings_page, 'name="retention_days"') && str_contains($settings_page, 'name="tracked_url_patterns"') && str_contains($settings_page, '/defaults'), '설정 keeps site policy and links to 기본값');

// 7. Site policy saves are logged; teaching keys and unchanged keys are not.
$GLOBALS['focus_test_user_id'] = 1;
$schools->siteChanges = array();
Settings::update(array('retention_days' => 61, 'check_retention_days' => 60, 'weight_focus' => 7.0));
school_assert(count($schools->siteChanges) === 1, 'Only the changed site-policy key is logged');
$change = $schools->siteChanges[0];
school_assert($change['key'] === 'retention_days' && $change['before'] === 60 && $change['after'] === 61 && $change['actorUserId'] === 1 && $change['sensitive'] === false, 'The log has key, actor and before/after');
Settings::update(array('tracked_url_patterns' => array('#^/problems(/|$)#')));
school_assert(end($schools->siteChanges)['key'] === 'tracked_url_patterns' && end($schools->siteChanges)['after'] === array('#^/problems(/|$)#'), 'Tracked URL pattern changes are logged');
Settings::update(array('tracked_url_patterns' => array('#^/problems(/|$)#')));
school_assert(count($schools->siteChanges) === 2, 'Saving the same value logs nothing');

Runtime_Bridge::use_schools(null);
echo "school-defaults: {$checks} checks passed\n";
