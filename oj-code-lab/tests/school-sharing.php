<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

// D-013 phase 6b: templates and recommended datasets as shared materials, and
// the Kaggle credentials as a logged sensitive site policy, against a fake
// Addon API 1.14 school gateway. School 5: teachers 11, 12, student 30;
// school 6: teacher 20.

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use OjCodeLab\Projects\Project_Access;
use OjCodeLab\Rest\Controllers\Dataset_Controller;
use OjCodeLab\Rest\Controllers\Settings_Controller;
use OjCodeLab\Support\Shared_Content;

$platform = getenv('OJ_PLATFORM_PATH') ?: dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform';
spl_autoload_register(static function (string $class) use ($platform): void {
    foreach (array('CodingPanda\\OjPlatform\\' => rtrim($platform, '/\\') . '/src/', 'OjCodeLab\\' => dirname(__DIR__) . '/src/') as $prefix => $root) {
        if (str_starts_with($class, $prefix)) {
            $file = $root . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) { require $file; }
            return;
        }
    }
});

class WP_Error {
    public function __construct(public string $code = '', public string $message = '', public array $data = array()) {}
}
class WP_REST_Response {
    public function __construct(private mixed $data = null) {}
    public function get_data(): mixed { return $this->data; }
}
class WP_REST_Request {
    public function __construct(private array $params = array()) {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
}

$user = 11;
$caps = array('oj_code_lab_projects', 'oj_code_lab_manage_datasets');
$options = array('oj_code_lab_kaggle_credentials' => array('username' => 'teacher', 'key' => 'ENCRYPTED'));
function is_user_logged_in(): bool { return $GLOBALS['user'] > 0; }
function current_user_can(string $cap): bool { return in_array($cap, array_map(array(Api\AddonCapabilityKeyV1::class, 'wordpress'), $GLOBALS['caps']), true); }
function get_current_user_id(): int { return $GLOBALS['user']; }
function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['options'][$key] ?? $default; }
function update_option(string $key, mixed $value, mixed $autoload = null): bool { $GLOBALS['options'][$key] = $value; return true; }
function delete_option(string $key): bool { unset($GLOBALS['options'][$key]); return true; }
function do_action(string $hook, mixed ...$args): void {}
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function rest_ensure_response(mixed $value): WP_REST_Response { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response($value); }
function __(string $text, string $domain = ''): string { return $text; }

$checks = 0;
function check(bool $ok, string $message): void { global $checks; ++$checks; if (! $ok) { throw new RuntimeException($message); } }

$gateway = new class implements Api\AddonSchoolGatewayV1 {
    public array $schools = array(11 => array(5), 12 => array(5), 30 => array(5), 20 => array(6));
    public array $shares = array();
    public array $calls = array();
    public array $changes = array();
    public function schoolKeysOf(int $userId): array { return $this->schools[$userId] ?? array(0); }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function isSchoolAdmin(int $userId, int $schoolKey): bool { return false; }
    public function isSiteOperator(int $userId): bool { return false; }
    public function schoolName(int $schoolKey): string { return ''; }
    public function belongsTo(int $userId, int $schoolKey): bool { return $userId > 0 && in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void {
        if ($before !== $after) { $this->changes[] = compact('actorUserId', 'key', 'label', 'sensitive'); }
    }
    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void {}
    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): Api\AddonSchoolDefaultV1 { return new Api\AddonSchoolDefaultV1(0, $builtIn); }
    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): Api\AddonTeacherDefaultV1 { return new Api\AddonTeacherDefaultV1($builtIn, 0, null, false, false, 0, array()); }
    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int { return 1; }
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void {}
    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void {}
    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void {}
    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array { return array(); }
    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string { return ''; }
    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): Api\AddonSharedItemV1 {
        $this->calls[] = "register:$itemType:$itemId:$creatorUserId";
        $this->shares["$itemType|$itemId"] ??= array('creator' => $creatorUserId, 'school' => $schoolKey ?? $this->homeSchoolKey($creatorUserId), 'scope' => $scope ?? 'school', 'editors' => array());
        return $this->sharedItem($itemType, $itemId);
    }
    public function sharedItem(string $itemType, int $itemId): ?Api\AddonSharedItemV1 {
        $row = $this->shares["$itemType|$itemId"] ?? null;
        return null === $row ? null : new Api\AddonSharedItemV1($itemType, $itemId, $row['school'], $row['creator'], $row['scope']);
    }
    public function canViewShared(int $userId, string $itemType, int $itemId): ?bool {
        $row = $this->shares["$itemType|$itemId"] ?? null;
        if (null === $row) { return null; }
        if ($this->canEditShared($userId, $itemType, $itemId)) { return true; }
        return match ($row['scope']) { 'site' => true, 'school' => $this->belongsTo($userId, $row['school']), default => false };
    }
    public function canEditShared(int $userId, string $itemType, int $itemId): ?bool {
        $row = $this->shares["$itemType|$itemId"] ?? null;
        return null === $row ? null : ($userId > 0 && ($userId === $row['creator'] || in_array($userId, $row['editors'], true)));
    }
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array {
        $ids = array();
        foreach ($this->shares as $id => $row) {
            [$type, $itemId] = explode('|', $id);
            if ($type === $itemType && $this->canViewShared($userId, $type, (int) $itemId)) { $ids[] = (int) $itemId; }
        }
        return array_slice($ids, $offset, $limit);
    }
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string { return null === $this->sharedItem($itemType, $itemId) ? '' : "<section data-panel=\"$itemType:$itemId\"></section>"; }
    public function forgetShared(string $itemType, int $itemId): void { $this->calls[] = "forget:$itemType:$itemId"; unset($this->shares["$itemType|$itemId"]); }
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void {}
};

$template = static fn (int $id, int $owner, string $visibility): array => array('kind' => 'template', 'internalId' => $id, 'ownerUserId' => $owner, 'visibility' => $visibility);
$dataset = static fn (int $id, int $creator): array => array('id' => $id, 'createdBy' => $creator);

// Older platform: the previous rules (owner, shared, sample, operator).
Shared_Content::use_gateway(null);
$caps[] = 'oj_code_lab_settings';
check(Project_Access::can_edit_template($template(1, 11, 'private'), 12), 'Old platform: operator edits other templates');
check(Project_Access::can_view_template($template(1, 11, 'private'), 12), 'Old platform: operator views private templates');
check(Dataset_Controller::dataset_can_edit($dataset(1, 11), 12), 'Old platform: any curator deletes any dataset');
array_pop($caps);

Shared_Content::use_gateway($gateway);
$caps[] = 'oj_code_lab_settings';
// Legacy template: creator = owner; site = 사이트 공개, private = 나만; operator no longer edits.
check(! Project_Access::can_edit_template($template(2, 11, 'site'), 12), 'Operator cap no longer edits others\' templates');
check(! Project_Access::can_view_template($template(2, 11, 'private'), 12), 'Legacy private template = 나만');
check(Project_Access::can_view_template($template(2, 11, 'site'), 20), 'Legacy site template = 사이트 공개');
check(Project_Access::can_edit_template($template(2, 11, 'site'), 11), 'Legacy owner edits');
check(Project_Access::can_view_template($template(3, 0, 'sample'), 20) && ! Project_Access::can_edit_template($template(3, 0, 'sample'), 11), 'Samples stay visible and read-only');
array_pop($caps);

// Registered template: default 학교 내부, co-editors edit.
Shared_Content::register(11, Shared_Content::TEMPLATE, 4);
$new = $template(4, 11, 'private');
check(Project_Access::is_shared_template($new), 'New template is registered');
check(Project_Access::can_view_template($new, 12) && ! Project_Access::can_edit_template($new, 12), 'Same school views, does not edit');
check(! Project_Access::can_view_template($new, 20), 'Other school does not see 학교 내부');
check(Shared_Content::visible_ids(12, Shared_Content::TEMPLATE) === array(4) && Shared_Content::visible_ids(20, Shared_Content::TEMPLATE) === array(), 'Registered templates are listed by scope');
$gateway->shares['template|4']['editors'][] = 12;
check(Project_Access::can_edit_template($new, 12), 'Co-editor edits');
check(str_contains(Shared_Content::panel(11, Shared_Content::TEMPLATE, 4, '/oj-console/addons/oj-code-lab/projects/templates?view=editor&id=x'), 'template:4'), 'Editor page shows the sharing panel');

// Datasets: legacy = 사이트 공개, creator = created_by; samples (0) keep the curator rule.
check(Dataset_Controller::dataset_can_view($dataset(5, 11), 20), 'Legacy dataset = 사이트 공개');
check(! Dataset_Controller::dataset_can_edit($dataset(5, 11), 12) && Dataset_Controller::dataset_can_edit($dataset(5, 11), 11), 'Legacy dataset: only the creator deletes');
check(Dataset_Controller::dataset_can_edit($dataset(6, 0), 12), 'Bundled sample keeps the curator rule');
Shared_Content::register(11, Shared_Content::DATASET, 7);
check(Dataset_Controller::dataset_can_view($dataset(7, 11), 30) && ! Dataset_Controller::dataset_can_view($dataset(7, 11), 20), 'Registered dataset reaches its school only');
$caps = array('oj_code_lab_use');
$user = 11;
check(! Dataset_Controller::dataset_can_edit($dataset(7, 11), 11), 'Curator capability is still required');
$caps = array('oj_code_lab_projects', 'oj_code_lab_manage_datasets');
check(! Dataset_Controller::dataset_can_edit($dataset(7, 11), 12), 'Registered dataset: another curator cannot delete');
Shared_Content::forget(Shared_Content::DATASET, 7);
check(in_array('forget:dataset:7', $gateway->calls, true), 'Deleting forgets the share');

// Kaggle credentials: logged as a sensitive site change; no record without a change.
$user = 1;
$caps = array('oj_code_lab_settings');
Settings_Controller::save(new WP_REST_Request(array('clear' => true)));
check(count($gateway->changes) === 1 && $gateway->changes[0]['key'] === 'kaggle_credentials' && true === $gateway->changes[0]['sensitive'], 'Kaggle change recorded as sensitive');
Settings_Controller::save(new WP_REST_Request(array('clear' => true)));
check(count($gateway->changes) === 1, 'Unchanged value is not recorded again');

echo json_encode(array('suite' => 'school-sharing', 'assertions' => $checks, 'passed' => true)), "\n";
