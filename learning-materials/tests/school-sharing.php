<?php
declare(strict_types=1);

// D-013 phase 6b: shared-material rules for learning materials against a fake
// Addon API 1.14 school gateway (school 5: teachers 11, 12; school 6: teacher 20).

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use LearningMaterials\Materials\Material;
use LearningMaterials\Materials\Material_Access;
use LearningMaterials\Materials\Material_Sharing;

spl_autoload_register(static function (string $class): void {
    $prefix = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/AddonApi/V1/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
foreach (array('Support/Capabilities', 'Addon/Runtime_Bridge', 'Materials/Material', 'Materials/Material_Sharing', 'Materials/Material_Access') as $file) {
    require dirname(__DIR__) . '/src/' . $file . '.php';
}
$managers = array(11, 12, 20);
function is_user_logged_in(): bool { return true; }
function current_user_can(string $cap): bool {
    if ($cap === 'manage_options' && isset($GLOBALS['materialTestAdmin'])) return $GLOBALS['materialTestUser'] === $GLOBALS['materialTestAdmin'];
    return !isset($GLOBALS['materialTestUser']) || ($cap !== 'manage_options' && (in_array($GLOBALS['materialTestUser'], $GLOBALS['managers'], true) || str_ends_with($cap,'_view')));
}
function user_can(int $actor, string $cap): bool { return in_array($actor, $GLOBALS['managers'], true); }

$checks = 0;
function check(bool $ok, string $message): void { global $checks; ++$checks; if (! $ok) throw new RuntimeException($message); }

$gateway = new class implements Api\AddonSchoolGatewayV1 {
    public array $schools = array(11 => array(5), 12 => array(5), 30 => array(5), 20 => array(6));
    public array $shares = array();
    public array $calls = array();
    public function schoolKeysOf(int $userId): array { return $this->schools[$userId] ?? array(0); }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function isSchoolAdmin(int $userId, int $schoolKey): bool { return false; }
    public function isSiteOperator(int $userId): bool { return false; }
    public function schoolName(int $schoolKey): string { return ''; }
    public function belongsTo(int $userId, int $schoolKey): bool { return $userId > 0 && in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void {}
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
        if (null === $row) return null;
        if ($this->canEditShared($userId, $itemType, $itemId)) return true;
        return match ($row['scope']) { 'site' => true, 'school' => $this->belongsTo($userId, $row['school']), default => false };
    }
    public function canEditShared(int $userId, string $itemType, int $itemId): ?bool {
        $row = $this->shares["$itemType|$itemId"] ?? null;
        return null === $row ? null : ($userId > 0 && ($userId === $row['creator'] || in_array($userId, $row['editors'], true)));
    }
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array { return array(); }
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string {
        return null === $this->sharedItem($itemType, $itemId) ? '' : "<section data-panel=\"$itemType:$itemId\" data-return=\"$returnPath\"></section>";
    }
    public function forgetShared(string $itemType, int $itemId): void { $this->calls[] = "forget:$itemType:$itemId"; unset($this->shares["$itemType|$itemId"]); }
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void {}
};

$item = static fn (int $id, int $creator, string $status = 'published'): Material => Material::from_row(array(
    'id' => $id, 'title' => 'm' . $id, 'extension' => 'pdf', 'uploaded_by_user_id' => $creator, 'publication_status' => $status));

// Old platform (no school gateway): the pre-1.14 rule stays.
$old = new Material_Sharing(null, false);
check(! $old->available() && $old->can_edit(12, $item(1, 11), true) && ! $old->can_edit(12, $item(1, 11), false), 'Old platform: manage cap edits every material');
check($old->in_scope(20, $item(1, 11, 'draft'), array()), 'Old platform: no scope restriction');
check($old->panel_html(11, 1, '/x') === '', 'Old platform: no sharing panel');
check((new Material_Access($old))->can_view(20, array(), $item(1, 11, 'draft')), 'Old platform: ungrouped material visible as before');

$sharing = new Material_Sharing($gateway);
$access = new Material_Access($sharing);

// Legacy material (never registered): creator = uploaded_by_user_id.
$legacy = $item(1, 11);
check($sharing->can_edit(11, $legacy, true), 'Legacy: uploader edits');
check(! $sharing->can_edit(12, $legacy, true), 'Legacy: another manage-cap teacher no longer edits');
check($access->can_view(20, array(), $legacy), 'Legacy published without groups = 사이트 공개');
$legacyDraft = $item(2, 11, 'draft');
check($access->can_view(12, array(), $legacyDraft) && ! $access->can_view(20, array(), $legacyDraft), 'Legacy draft = 학교 내부');
check(! $access->can_view(20, array('group:1'), $item(3, 11)), 'Legacy grouped material is 학교 내부: other-school manager without membership is denied');
check($access->can_view(12, array('group:1'), $item(3, 11)), 'Same-school manager keeps staff view of grouped material');
$unknown = $item(4, 0);
check($sharing->can_edit(12, $unknown, true) && ! $sharing->can_edit(30, $unknown, false), 'Unknown uploader keeps the manage-cap rule');
check($sharing->panel_html(11, 1, '/oj-console/addons/learning-materials/1/edit') === '', 'Legacy material has no sharing panel');

// New upload: registered, default 학교 내부.
$sharing->register(11, 10);
$new = $item(10, 11);
check(in_array('register:material:10:11', $gateway->calls, true), 'New uploads are registered');
check($sharing->can_edit(11, $new) && ! $sharing->can_edit(12, $new, true), 'Registered: only creator edits');
check($access->can_view(12, array(), $new) && ! $access->can_view(20, array(), $new), 'Registered default scope is 학교 내부');
$gateway->shares['material|10']['editors'][] = 12;
check($sharing->can_edit(12, $new, true), 'Co-editor edits');
$gateway->shares['material|10']['scope'] = 'private';
check(! $access->can_view(30, array(), $new) && $access->can_view(12, array(), $new), 'Private: only creator and co-editors');
$gateway->shares['material|10']['scope'] = 'site';
check($access->can_view(20, array(), $new), 'Site scope reaches other schools');
check(str_contains($sharing->panel_html(11, 10, '/oj-console/addons/learning-materials/10/edit'), 'material:10'), 'Registered material shows the sharing panel');
$sharing->forget(10);
check(in_array('forget:material:10', $gateway->calls, true) && null === $gateway->sharedItem('material', 10), 'Deleting forgets the share');

echo "School sharing: $checks checks OK\n";
