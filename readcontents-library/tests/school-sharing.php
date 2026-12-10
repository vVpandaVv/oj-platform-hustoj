<?php
declare(strict_types=1);

// D-013 phase 6b: reading topics as shared materials (item type "topic") against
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
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array { return []; }
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string {
        return null === $this->sharedItem($itemType, $itemId) ? '' : "<section data-panel=\"$itemType:$itemId\"></section>";
    }
    public function forgetShared(string $itemType, int $itemId): void { $this->calls[] = "forget:$itemType:$itemId"; unset($this->shares["$itemType|$itemId"]); }
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void {}
};

$repo = new ContentRepository();
$find = static fn (string $id) => $repo->getNode($id);
// A fresh TopicSharing per request, as in production (decisions are cached per request).
$api = static fn (): ContentRoutes => new ContentRoutes($repo, new TopicSharing($find, $gateway));
$as = static function (int $id) { $GLOBALS['user'] = $id; };

// Without the school gateway, the recorded author still owns the topic.
$as(11);
$legacy = $repo->createNode(['type' => 'topic', 'title' => 'legacy', 'status' => 'published']);
$legacyLesson = $repo->createNode(['type' => 'chapter', 'title' => 'c', 'parentId' => $legacy->id, 'status' => 'published']);
$as(12);
$old = new ContentRoutes($repo, new TopicSharing($find, null, false));
check(denied($old->updateNode(new WP_REST_Request(['id' => $legacyLesson->id, 'title' => 'other teacher']))), 'No gateway does not grant editing another teacher\'s topic');
$as(11);
ok($old->updateNode(new WP_REST_Request(['id' => $legacyLesson->id, 'title' => 'author without gateway'])));
$as(12);
check(! (new TopicSharing($find, null, false))->available(), 'Old platform: no school gateway');

// Legacy topic (never registered): creator = post_author 11.
check(denied($api()->updateNode(new WP_REST_Request(['id' => $legacyLesson->id, 'title' => 'x']))), 'Legacy: another teacher no longer edits');
$as(11);
ok($api()->updateNode(new WP_REST_Request(['id' => $legacyLesson->id, 'title' => 'by author'])));
$as(20);
check(count(ok($api()->listTopics(new WP_REST_Request([])))) === 1, 'Legacy published topic = 사이트 공개');
$as(11);
$legacyDraft = $repo->createNode(['type' => 'topic', 'title' => 'legacy draft']);
$as(12);
check(! in_array($legacyDraft->id, array_column(ok($api()->listTopics(new WP_REST_Request([]))), 'id'), true), 'Legacy draft = 나만');
$GLOBALS['posts'][(int) $legacy->id]->post_author = 0;
check(denied($api()->updateNode(new WP_REST_Request(['id' => $legacyLesson->id, 'title' => 'unknown author']))), 'Unknown author does not grant editing to every teacher');

// New topic through REST: registered, default 학교 내부.
$as(11);
$topic = ok($api()->createTopic(new WP_REST_Request(['title' => 'new', 'status' => 'published'])));
check(in_array('register:topic:' . $topic['id'] . ':11', $gateway->calls, true), 'New topics are registered');
$chapter = ok($api()->createNode(new WP_REST_Request(['type' => 'chapter', 'title' => 'ch', 'parentId' => $topic['id'], 'status' => 'published'])));
$section = ok($api()->createNode(new WP_REST_Request(['type' => 'section', 'title' => 'se', 'parentId' => $chapter['id'], 'status' => 'published'])));
$lesson = ok($api()->createNode(new WP_REST_Request(['type' => 'lesson', 'title' => 'le', 'parentId' => $section['id']])));
$as(12);
check(denied($api()->createNode(new WP_REST_Request(['type' => 'lesson', 'title' => 'x', 'parentId' => $section['id']]))), 'Only editors add lessons');
check(denied($api()->saveLessonDocument(new WP_REST_Request(['id' => $lesson['id'], 'plateValue' => []]))), 'Only editors save documents');
check(denied($api()->deleteNode(new WP_REST_Request(['id' => $topic['id']]))), 'Only editors delete');
check(denied($api()->bulkUpdateNodeStatus(new WP_REST_Request(['nodeIds' => [$lesson['id']], 'status' => 'published']))), 'Publish capability alone does not change other topics');
check(denied($api()->exportTopicPackage(new WP_REST_Request(['id' => $topic['id']]))), 'Export (with drafts) is for editors');
check($api()->getNode(new WP_REST_Request(['id' => $lesson['id']])) instanceof WP_Error, 'Draft lesson hidden from non-editors');
check(ok($api()->getNode(new WP_REST_Request(['id' => $chapter['id']])))['id'] === $chapter['id'], 'Published node visible within 학교 내부');
$as(20);
check($api()->getNode(new WP_REST_Request(['id' => $chapter['id']])) instanceof WP_Error, '학교 내부 hidden from another school');
$trees = ok($api()->listTopics(new WP_REST_Request(['includeTree'=>true])));
check(!in_array($topic['id'], array_column(array_column($trees, 'topic'), 'id'), true), 'Foreign topic excluded before batched tree expansion');
$gateway->shares['topic|' . $topic['id']]['scope'] = 'site';
$trees = ok($api()->listTopics(new WP_REST_Request(['includeTree'=>true])));
$visible = array_values(array_filter($trees, static fn ($tree) => $tree['topic']['id'] === $topic['id']));
check(count($visible) === 1 && empty($visible[0]['chapters'][0]['sections'][0]['lessons']), 'Site scope does not expose draft leaves');
check(ok($api()->getNode(new WP_REST_Request(['id' => $chapter['id']])))['id'] === $chapter['id'], '사이트 공개 reaches other schools');
$gateway->shares['topic|' . $topic['id']]['editors'][] = 12;
$as(12);
ok($api()->saveLessonDocument(new WP_REST_Request(['id' => $lesson['id'], 'plateValue' => [], 'revision' => 1])));
check(true, 'Co-editor saves');

// Import into someone else's topic is refused; an export by the creator round-trips.
$as(11);
$package = ok($api()->exportTopicPackage(new WP_REST_Request(['id' => $topic['id']])));
$as(20);
check(denied($api()->importPackage(new WP_REST_Request(['package' => $package]))), 'Import cannot overwrite another teacher\'s topic');
$as(11);
ok($api()->importPackage(new WP_REST_Request(['package' => $package])));

// Deleting forgets the share.
$canPublish = true;
ok($api()->deleteNode(new WP_REST_Request(['id' => $topic['id']])));
check(in_array('forget:topic:' . $topic['id'], $gateway->calls, true), 'Deleted topics are forgotten');
check((new TopicSharing($find, $gateway))->panelHtml(11, $repo->getNode($legacy->id), '/x') === '', 'Legacy topic has no sharing panel');

echo "PASS: school sharing ($checks checks): legacy author rule, registration, co-editors, scopes, drafts, import guard, forget, old platform.\n";
