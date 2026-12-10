<?php
declare(strict_types=1);

// Author-only editing regression: actual repository and REST behavior against
// a fake Addon API 1.14 school gateway. School 5: teachers 11, 12, student 30;
// school 6: teacher 20. Memory-only WordPress doubles (same as archive.php).

spl_autoload_register(static function (string $class): void {
    $api = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\';
    $path = str_starts_with($class, $api)
        ? dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/AddonApi/V1/' . substr($class, strlen($api)) . '.php'
        : dirname(__DIR__) . '/src/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($path)) require $path;
});
use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\Rest\ContentRoutes;
use ReadContents\Library\Editor\Storage\ContentRepository;

$posts = $meta = $audit = $routes = [];
$sequence = 0; $canPublish = true; $canEdit = true; $user = 11;
#[AllowDynamicProperties]
class WP_Post { public function __construct(array $values) { foreach ($values as $key => $value) $this->$key = $value; } }
class WP_Query { public array $posts; public function __construct(array $args) { $this->posts = get_posts($args); } }
class WP_REST_Request extends ArrayObject { public function get_param($key) { return $this[$key] ?? null; } public function get_json_params() { return null; } public function get_params() { return $this->getArrayCopy(); } }
class WP_REST_Response { public function __construct(public array $data, public int $status) {} }
class WP_Error { public function __construct(public string $code, public string $message, public array $data) {} }
class WP_REST_Server { const READABLE = 'GET', CREATABLE = 'POST', EDITABLE = 'PUT', DELETABLE = 'DELETE'; }
class CapabilityDouble { public static function wordpress($key) { return $key; } }
class_alias(CapabilityDouble::class, 'CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonCapabilityKeyV1');
function current_user_can($cap) { return str_ends_with($cap, '_view') ? true : (str_ends_with($cap, '_publish') ? $GLOBALS['canPublish'] : $GLOBALS['canEdit']); }
function get_current_user_id() { return $GLOBALS['user']; }
function get_post_field($field, $id) { return $GLOBALS['posts'][$id]->$field ?? ''; }
function register_rest_route($namespace, $route, $config) { $GLOBALS['routes'][$route] = $config; }
function oj_log_audit_event(...$args) { $GLOBALS['audit'][] = $args; }
function __($text, ...$rest) { return $text; }
function absint($value) { return abs((int) $value); }
function sanitize_title($value) { return strtolower(trim($value)); }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = wp_unslash($value); return true; }
function get_post_meta($id, $key, ...$rest) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_the_title($post) { return $post->post_title; }
function is_wp_error($value) { return $value instanceof WP_Error; }
// Like WordPress: a new post belongs to the current user unless post_author is given.
function wp_insert_post($values, ...$rest) { $id = ++$GLOBALS['sequence']; $GLOBALS['posts'][$id] = new WP_Post(['ID' => $id, 'post_author' => $GLOBALS['user']] + wp_unslash($values)); return $id; }
function wp_update_post($values, ...$rest) { foreach (wp_unslash($values) as $key => $value) $GLOBALS['posts'][$values['ID']]->$key = $value; return $values['ID']; }
function wp_delete_post($id, $force = false) { $post = get_post($id); unset($GLOBALS['posts'][$id], $GLOBALS['meta'][$id]); return $post; }
function get_posts($args) {
    $result = array_filter($GLOBALS['posts'], static function ($post) use ($args) {
        if (isset($args['name']) && ($post->post_name ?? '') !== $args['name']) return false;
        if (isset($args['post_parent__in']) && !in_array($post->post_parent, $args['post_parent__in'], true)) return false;
        foreach (['post_type', 'post_parent'] as $key) if (isset($args[$key]) && $post->$key !== $args[$key]) return false;
        if (isset($args['post_status']) && !in_array($post->post_status, (array) $args['post_status'], true)) return false;
        foreach ($args['meta_query'] ?? [] as $filter) {
            if (!is_array($filter)) continue;
            $equal = get_post_meta($post->ID, $filter['key']) === $filter['value'];
            if (($filter['compare'] ?? '=') === '!=' ? $equal : !$equal) return false;
        }
        return true;
    });
    usort($result, static fn ($a, $b) => $a->menu_order <=> $b->menu_order);
    return ($args['posts_per_page'] ?? -1) > 0 ? array_slice($result, $args['offset'] ?? 0, $args['posts_per_page']) : $result;
}
$checks = 0;
function check(bool $condition, string $message): void { global $checks; ++$checks; if (!$condition) throw new RuntimeException($message); }
function ok($response): array { check($response instanceof WP_REST_Response, 'REST error: ' . ($response->message ?? '')); return $response->data; }
function denied($response): bool { return $response instanceof WP_Error && $response->data['status'] === 403; }

$gateway = new class implements Api\AddonSchoolGatewayV1 {
    public array $schools = [11 => [5], 12 => [5], 30 => [5], 20 => [6]];
    public array $shares = [];
    public array $calls = [];
    public bool $unavailable = false;
    public function schoolKeysOf(int $userId): array { return $this->schools[$userId] ?? [0]; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function isSchoolAdmin(int $userId, int $schoolKey): bool { return false; }
    public function isSiteOperator(int $userId): bool { return false; }
    public function schoolName(int $schoolKey): string { return ''; }
    public function belongsTo(int $userId, int $schoolKey): bool { return $userId > 0 && in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void {}
    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void {}
    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): Api\AddonSchoolDefaultV1 { return new Api\AddonSchoolDefaultV1(0, $builtIn); }
    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): Api\AddonTeacherDefaultV1 { return new Api\AddonTeacherDefaultV1($builtIn, 0, null, false, false, 0, []); }
    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int { return 1; }
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void {}
    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void {}
    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void {}
    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array { return []; }
    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string { return ''; }
    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): Api\AddonSharedItemV1 {
        $this->calls[] = "register:$itemType:$itemId:$creatorUserId";
        $this->shares["$itemType|$itemId"] ??= ['creator' => $creatorUserId, 'school' => $schoolKey ?? $this->homeSchoolKey($creatorUserId), 'scope' => $scope ?? 'school', 'editors' => []];
        return $this->sharedItem($itemType, $itemId);
    }
    public function sharedItem(string $itemType, int $itemId): ?Api\AddonSharedItemV1 {
        if ($this->unavailable) throw new RuntimeException('공유 서비스 오류');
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
        if ($this->unavailable) throw new RuntimeException('공유 서비스 오류');
        $row = $this->shares["$itemType|$itemId"] ?? null;
        return null === $row ? null : ($userId > 0 && ($userId === $row['creator'] || in_array($userId, $row['editors'], true)));
    }
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array { return []; }
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string {
        return null === $this->sharedItem($itemType, $itemId) ? '' : "<section data-panel=\"$itemType:$itemId\"></section>";
    }
    public function forgetShared(string $itemType, int $itemId): void { $this->calls[] = "forget:$itemType:$itemId"; unset($this->shares["$itemType|$itemId"]); }
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void {}
};

$repo = new ContentRepository();
$find = static fn (string $id) => $repo->getNode($id);
$as = static function (int $id): void { $GLOBALS['user'] = $id; };
$plain = static fn (): TopicSharing => new TopicSharing($find, null, false);
$api = static fn (): ContentRoutes => new ContentRoutes($repo, $plain());
$shared = static fn (): TopicSharing => new TopicSharing($find, $gateway, false);
$sharedApi = static fn (): ContentRoutes => new ContentRoutes($repo, $shared());
$document = static fn (string $text, int $revision = 1): array => [
    'plateValue' => [['type' => 'p', 'children' => [['text' => $text]]]], 'revision' => $revision,
];
$book = static function (string $title, string $status = 'published', array $metadata = []) use ($repo): array {
    $nodes = []; $parent = null;
    foreach (['topic', 'chapter', 'section', 'lesson'] as $type) {
        $nodes[$type] = $repo->createNode(['type' => $type, 'title' => $title . '-' . $type,
            'slug' => $title . '-' . $type, 'parentId' => $parent, 'status' => $status,
            'metadata' => $type === 'lesson' ? $metadata : []]);
        $parent = $nodes[$type]->id;
    }
    return $nodes;
};

// No platform sharing gateway must still identify the actual WordPress author.
$as(11);
$mine = $book('author');
$repo->saveLessonDocument($mine['lesson']->id, $document('작성자 원문'));
$as(12);
$other = $book('other');
$repo->saveLessonDocument($other['lesson']->id, $document('다른 교사 원문'));
foreach (['topic', 'chapter', 'section', 'lesson'] as $type) {
    check($plain()->canEdit(11, $mine[$type]), "Gateway absent: author edits $type");
    check(!$plain()->canEdit(12, $mine[$type]), "Gateway absent: other teacher cannot edit $type");
    check(!$plain()->canEdit(0, $mine[$type]), "Gateway absent: anonymous cannot edit $type");
}
check(!$plain()->canEdit(11, null), 'Missing node has no owner and is not editable');
$unknown = $book('unknown');
$GLOBALS['posts'][(int)$unknown['topic']->id]->post_author = 0;
check(!$plain()->canEdit(11, $unknown['topic']), 'Unknown topic author is not claimed by an edit-capability holder');
check(!$plain()->canEdit(12, $unknown['lesson']), 'Unknown author does not allow descendant writes');

// A corrupt hierarchy must not convert capability possession into ownership.
$orphan = new \ReadContents\Library\Editor\Content\ContentNode('900', 'orphan', 'orphan',
    \ReadContents\Library\Editor\Content\ContentNodeType::LESSON,
    \ReadContents\Library\Editor\Content\ContentStatus::PUBLISHED, '999');
check(!$plain()->canEdit(11, $orphan), 'Orphan node fails closed');
$cycleA = new \ReadContents\Library\Editor\Content\ContentNode('901', 'cycle-a', 'cycle a',
    \ReadContents\Library\Editor\Content\ContentNodeType::SECTION,
    \ReadContents\Library\Editor\Content\ContentStatus::PUBLISHED, '902');
$cycleB = new \ReadContents\Library\Editor\Content\ContentNode('902', 'cycle-b', 'cycle b',
    \ReadContents\Library\Editor\Content\ContentNodeType::SECTION,
    \ReadContents\Library\Editor\Content\ContentStatus::PUBLISHED, '901');
$cyclic = new TopicSharing(static fn (string $id) => ['901' => $cycleA, '902' => $cycleB][$id] ?? null,
    null, false, static fn (int $id) => 11);
check(!$cyclic->canEdit(11, $cycleA), 'Parent cycle fails closed even when each post belongs to the actor');

// A forged API call must be rejected before changing content, structure or state.
$as(12);
$before = serialize([$GLOBALS['posts'], $GLOBALS['meta']]);
foreach ([
    fn () => $api()->updateNode(new WP_REST_Request(['id' => $mine['lesson']->id, 'title' => '변조', 'order' => 99])),
    fn () => $api()->createNode(new WP_REST_Request(['type' => 'lesson', 'title' => '몰래 추가', 'parentId' => $mine['section']->id])),
    fn () => $api()->saveLessonDocument(new WP_REST_Request(['id' => $mine['lesson']->id] + $document('변조', 2))),
    fn () => $api()->resetLessonDocument(new WP_REST_Request(['id' => $mine['lesson']->id])),
    fn () => $api()->archiveNode(new WP_REST_Request(['id' => $mine['topic']->id])),
    fn () => $api()->restoreNode(new WP_REST_Request(['id' => $mine['topic']->id])),
    fn () => $api()->deleteNode(new WP_REST_Request(['id' => $mine['topic']->id])),
    fn () => $api()->exportTopicPackage(new WP_REST_Request(['id' => $mine['topic']->id])),
    fn () => $api()->exportNodePackage(new WP_REST_Request(['id' => $mine['lesson']->id])),
] as $i => $mutation) {
    check(denied($mutation()), "Non-author mutation $i returns forbidden");
    check(serialize([$GLOBALS['posts'], $GLOBALS['meta']]) === $before, "Non-author mutation $i has no side effect");
}
// Merely holding the publish capability cannot bypass item ownership.
check($GLOBALS['canPublish'] && denied($api()->bulkUpdateNodeStatus(new WP_REST_Request([
    'nodeIds' => [$other['lesson']->id, $mine['lesson']->id], 'status' => 'draft',
]))), 'Mixed-owner bulk publish is rejected');
check(serialize([$GLOBALS['posts'], $GLOBALS['meta']]) === $before, 'Bulk preflight does not partially modify the actor-owned first row');
check(denied($api()->updateNode(new WP_REST_Request([
    'id' => $other['lesson']->id, 'parentId' => $mine['section']->id,
]))), 'Actor-owned source cannot be moved into another author topic');
check(serialize([$GLOBALS['posts'], $GLOBALS['meta']]) === $before, 'Denied destination move preserves both trees');
$as(11);
$package = ok($api()->exportTopicPackage(new WP_REST_Request(['id' => $mine['topic']->id])));
$as(12);
check(denied($api()->importPackage(new WP_REST_Request(['package' => $package]))), 'A package cannot replace another author book');
check(serialize([$GLOBALS['posts'], $GLOBALS['meta']]) === $before, 'Denied package replacement preserves all content');

// Explicit grants and ownership transfer come from the platform; no WP admin bypass.
$as(11);
$gateway->registerShared(11, TopicSharing::ITEM_TYPE, (int)$mine['topic']->id, 'site');
check(!$shared()->canEdit(12, $mine['lesson']), 'Site visibility does not grant editing');
$gateway->shares['topic|' . $mine['topic']->id]['editors'] = [12];
check($shared()->canEdit(12, $mine['lesson']), 'A named co-editor may edit the whole book');
check(!$shared()->canManageEditors(12, $mine['topic']), 'A co-editor cannot delegate or revoke another editor');
check($shared()->canManageEditors(11, $mine['topic']), 'The creator retains editor management');
$as(12);
ok($sharedApi()->saveLessonDocument(new WP_REST_Request(['id' => $mine['lesson']->id] + $document('위임 편집', 2))));
check($repo->getLessonDocument($mine['lesson']->id)->revision === 3, 'Granted editor writes through the actual save route');
// "기준본으로 되돌리기" is a registered route that resets to title + empty paragraph and advances the revision.
$api()->register();
check(isset($GLOBALS['routes']['/lessons/(?P<id>[\d]+)/document/reset']['callback']), 'Editor reset route is registered');
$reset = ok($sharedApi()->resetLessonDocument(new WP_REST_Request(['id' => $mine['lesson']->id])));
check($reset['revision'] === 4 && $reset['plateValue'] === [
    ['type' => 'h1', 'children' => [['text' => $mine['lesson']->title]]],
    ['type' => 'p', 'children' => [['text' => '']]],
] && $repo->getLessonDocument($mine['lesson']->id)->toArray() === $reset, 'Granted editor resets the lesson to the baseline document');
$gateway->shares['topic|' . $mine['topic']->id]['editors'] = [];
$revision = $repo->getLessonDocument($mine['lesson']->id)->revision;
check(denied($sharedApi()->resetLessonDocument(new WP_REST_Request(['id' => $mine['lesson']->id]))), 'Revoked editor cannot reset the lesson');
check(denied($sharedApi()->saveLessonDocument(new WP_REST_Request(['id' => $mine['lesson']->id] + $document('회수 후 변조', $revision)))), 'Revocation is effective on the next request');
check($repo->getLessonDocument($mine['lesson']->id)->revision === $revision, 'Revoked writer cannot advance revision');
$gateway->shares['topic|' . $mine['topic']->id]['creator'] = 12;
check($shared()->canEdit(12, $mine['topic']), 'Transferred platform creator is the current owner');
check(!$shared()->canEdit(11, $mine['topic']), 'Original post author does not regain editing after ownership transfer');
$gateway->unavailable = true;
check(!$shared()->canEdit(11, $mine['topic']), 'Sharing service failure cannot fall back to obsolete post author');
check(!$shared()->canEdit(12, $mine['lesson']), 'Sharing service failure cannot open the item');
$gateway->unavailable = false;

// Addon edit/publish capabilities stay independent of the per-item grant.
$GLOBALS['canEdit'] = false;
$GLOBALS['canPublish'] = true;
$reimportApi = $sharedApi();
$reimportApi->register();
$reimportCallbacks = [];
foreach (['/nodes/(?P<id>[\d]+)/reimport-from-json', '/nodes/reimport-all-from-json'] as $path) {
    $reimportCallbacks[$path] = $GLOBALS['routes'][$path]['permission_callback'];
    check($reimportCallbacks[$path]() === false, "Publish-only capability cannot enter $path");
}
check(!$sharedApi()->canManageContent(), 'An item grant alone does not enable the addon edit route');
check(denied($sharedApi()->saveLessonDocument(new WP_REST_Request([
    'id' => $mine['lesson']->id,
] + $document('기능 권한 없는 변조', $revision)))), 'A grant cannot bypass the edit capability in a forged save call');
$GLOBALS['canEdit'] = true;
foreach ($reimportCallbacks as $path => $callback) {
    check($callback() === true, "Edit and publish capabilities may enter $path");
}
$GLOBALS['canPublish'] = false;
check(!$sharedApi()->canPublishContent(), 'An item grant alone does not enable publishing');
$GLOBALS['canPublish'] = true;

// The permissions endpoint cannot reveal private ownership/panel information.
$as(11);
$private = $book('private', 'draft');
$as(12);
$permissionsRoute = new ContentRoutes($repo, $shared());
$permissionsRoute->register();
$permissionConfig = $GLOBALS['routes']['/topics/(?P<id>[\d]+)/permissions'] ?? null;
check(is_array($permissionConfig), 'Permissions endpoint is registered');
$permissionCallback = $permissionConfig['callback'] ?? $permissionConfig[0]['callback'] ?? null;
check(is_callable($permissionCallback), 'Permissions endpoint has a real callback');
$permissionRead = static function (string $id) use ($sharedApi) {
    $routes = $sharedApi();
    $routes->register();
    $config = $GLOBALS['routes']['/topics/(?P<id>[\d]+)/permissions'];
    $callback = $config['callback'] ?? $config[0]['callback'];
    return $callback(new WP_REST_Request(['id' => $id]));
};
check($permissionRead($private['topic']->id) instanceof WP_Error, 'Private book permissions are not disclosed to unrelated teachers');
$publishedPermission = ok($permissionRead($other['topic']->id));
check(($publishedPermission['canEdit'] ?? false) === true, 'Author permissions identify editing access');
check(($publishedPermission['canManageEditors'] ?? false) === true, 'Author alone manages editor membership');
check(($publishedPermission['owner']['id'] ?? null) === 12, 'Permissions show the author without changing ownership');
$as(20);
$otherPermission = ok($permissionRead($other['topic']->id));
check(($otherPermission['canEdit'] ?? true) === false, 'Published read access still reports no editing rights');
check(($otherPermission['canManageEditors'] ?? true) === false, 'Read access cannot manage editors');
check(!str_contains((string)($otherPermission['sharingHtml'] ?? ''), '<form'), 'Read-only permissions do not expose editor mutation forms');

// Legacy registration is an author action and preserves previous reading scope.
$as(12);
$unregistered = $book('legacy-unregistered');
$as(11);
$unrelated = ok($permissionRead($unregistered['topic']->id));
check(!isset($gateway->shares['topic|' . $unregistered['topic']->id]), 'An unrelated reader cannot register or claim a legacy book');
check(($unrelated['canManageEditors'] ?? true) === false, 'An unrelated legacy reader cannot administer editors');
$as(12);
$permissionRead($unregistered['topic']->id);
$registered = $gateway->shares['topic|' . $unregistered['topic']->id] ?? null;
check(($registered['creator'] ?? null) === 12, 'Legacy owner is the real post author');
check(($registered['scope'] ?? null) === 'site', 'Registering legacy published book preserves site visibility');
$forgedOwner = ok($api()->createTopic(new WP_REST_Request([
    'title' => '작성자 위조 요청', 'post_author' => 11, 'authorId' => 11, 'creatorUserId' => 11,
])));
check((int)get_post_field('post_author', (int)$forgedOwner['id']) === 12, 'Create payload cannot choose another author');

// Old bulk-reimport endpoint must not overwrite another teacher's live document.
$temporaryRoot = sys_get_temp_dir() . '/rc-author-editing-' . bin2hex(random_bytes(6)) . '/';
mkdir($temporaryRoot . 'data/lessons', 0777, true);
file_put_contents($temporaryRoot . 'data/lessons/security-fixture.json', '{"blocks":[]}');
define('READCONTENTS_LIBRARY_PATH', $temporaryRoot);
try {
    $as(12); $legacyOther = $book('legacy-other', 'published', ['legacyTopicId' => 'security-fixture']);
    $repo->saveLessonDocument($legacyOther['lesson']->id, $document('타인 원문'));
    $as(11); $legacyMine = $book('legacy-mine', 'published', ['legacyTopicId' => 'security-fixture']);
    $repo->saveLessonDocument($legacyMine['lesson']->id, $document('내 원문'));
    $as(12);
    $foreignBefore = $repo->getLessonDocument($legacyMine['lesson']->id)->toArray();
    $ownBefore = $repo->getLessonDocument($legacyOther['lesson']->id)->toArray();
    check(denied($api()->reimportAllLessonsFromJson(new WP_REST_Request([]))), 'Mixed-owner bulk reimport is rejected before writes');
    check($repo->getLessonDocument($legacyMine['lesson']->id)->toArray() === $foreignBefore,
        'Bulk legacy reimport never rewrites a foreign author document');
    check($repo->getLessonDocument($legacyOther['lesson']->id)->toArray() === $ownBefore,
        'Bulk reimport preflight does not overwrite the actor-owned first target');
} finally {
    unlink($temporaryRoot . 'data/lessons/security-fixture.json');
    rmdir($temporaryRoot . 'data/lessons'); rmdir($temporaryRoot . 'data'); rmdir($temporaryRoot);
}

echo "PASS: author editing ($checks checks): creator fallback, fail-closed hierarchy, API mutations, move/bulk/import, grants/revocation/transfer, permissions and bulk reimport.\n";
