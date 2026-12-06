<?php
declare(strict_types=1);

use ReadContents\Library\Addon\{CatalogChat, WorkspaceProvider};
use ReadContents\Library\Editor\Content\ContentPostType;
use ReadContents\Library\Editor\Storage\ContentRepository;

require __DIR__ . '/reader-wordpress.php';
function get_current_user_id(): int { return 7; }
function add_filter($hook, $fn, ...$args) {
    readerCheck($hook === 'posts_where', 'Unexpected filter');
    $GLOBALS['readerWhere'][spl_object_id($fn)] = $fn;
}
function remove_filter($hook, $fn) { unset($GLOBALS['readerWhere'][spl_object_id($fn)]); }
$wpdb = new class {
    public string $posts = 'wp_posts';
    public function prepare($sql, int $id): string { return sprintf($sql, $id); }
};
function fixture(int $id, string $type, int $parent, string $status = 'published', int $order = 0): void {
    $GLOBALS['readerPosts'][$id] = new WP_Post(['ID'=>$id,'post_type'=>ContentPostType::POST_TYPE,'post_status'=>'publish',
        'post_password'=>'','post_title'=>"Title $id",'post_name'=>"s$id",'post_parent'=>$parent,'menu_order'=>$order]);
    $GLOBALS['readerMeta'][$id] = ['_rcis_node_type'=>$type,'_rcis_node_status'=>$status];
}
$repo = new ContentRepository();
// The shared ancestors have larger IDs than every leaf. A per-leaf resolver would re-fetch all three.
fixture(501, 'topic', 0);
fixture(502, 'chapter', 501);
fixture(503, 'section', 502);
fixture(504, 'section', 502, 'draft');
fixture(505, 'section', 502, 'published', 1);
for ($i = 1; $i <= 160; ++$i) fixture($i, 'lesson', $i % 5 === 0 ? 504 : 503);
fixture(161, 'lesson', 505);
fixture(162, 'lesson', 9999); // missing
fixture(163, 'lesson', 502);  // wrong parent type
$readerPosts[2]->post_password = 'pw';
$readerPosts[3]->post_status = 'private';
$readerPosts[4]->post_title = ' ';
$readerMeta[6]['_rcis_node_status'] = 'archived';
$readerPosts[7]->menu_order = -1;
$readerExtraCapabilities['oj_access_console'] = true;
$choices = ['scope'=>'choices','actor_id'=>7,'teacher'=>true,'offset'=>87,'limit'=>8];
$resolve = ['scope'=>'resolve','actor_id'=>7];
$expected = [];
foreach ($readerPosts as $post) {
    $ref = 'rc:' . $readerMeta[$post->ID]['_rcis_node_type'] . ':' . $post->ID;
    foreach (WorkspaceProvider::query($resolve + ['ref'=>$ref]) as $row) $expected[$post->ID] = $row;
}
ksort($expected);
$readerQueries = [];
$page = WorkspaceProvider::query($choices);
readerCheck($page === array_slice(array_values($expected), 87, 8), 'Authorized offset, order, URL, ancestor context');
$ancestorReads = array_values(array_filter($readerQueries, static fn ($q) => isset($q['post__in'])));
$fetched = array_merge(...array_column($ancestorReads, 'post__in'));
readerCheck(count($fetched) === count(array_unique($fetched)) && count($readerQueries) <= 6,
    'One ancestor query per missing level, no repeated negative lookups');
readerCheck(empty($readerWhere) && max(array_column($readerQueries, 'afterID')) > 0, 'Keyset and filter cleanup');
$readerExtraCapabilities['oj_access_console'] = false;
readerCheck(WorkspaceProvider::query($choices) === [] && WorkspaceProvider::query($resolve + ['ref'=>'rc:lesson:7']) !== [], 'Non-admin resolver independent of console');
foreach ([2,3,6,10,162,163] as $id) readerCheck(WorkspaceProvider::query($resolve + ['ref'=>"rc:lesson:$id"]) === [], 'Hidden or invalid path');

$topic = $repo->getNode('501');
$readerQueries = [];
$cards = $repo->catalogCards([$topic]);
// This historical index uses domain publication, unlike the stricter workspace picker.
readerCheck($cards === [['title'=>'Title 501','slug'=>'s501','chapters'=>1,'lessons'=>128,'first'=>'7']], 'Index counts/order independent of picker rules');
readerCheck(count($readerQueries) === 4 && max(array_column($readerQueries,'posts_per_page')) === 128, 'Parent-scoped index batches');
$tree = $repo->buildTopicTree('501');
readerCheck(CatalogChat::marker([$tree], true) === CatalogChat::selection(array_column($cards, 'first'), true), 'Same first published leaf for chat');
echo "Reading catalog: ordered cards, 128 leaves, deep picker page, shared/invalid ancestors and non-admin resolution passed.\n";
