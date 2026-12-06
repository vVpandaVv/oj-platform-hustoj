<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform/src/AddonApi/V1/' . substr($class, strlen($prefix)) . '.php';
    }
});
define('ARRAY_A', 'ARRAY_A');
foreach (array('Database/Installer', 'Materials/Material', 'Materials/Material_Catalog', 'Addon/Runtime_Bridge',
    'Materials/Material_Sharing', 'Materials/Material_Access', 'Materials/Material_Repository', 'Support/Capabilities', 'Addon/Material_Activity_Provider') as $class) {
    require dirname(__DIR__) . '/src/' . $class . '.php';
}
$role = 'learner';
function __(string $text, string $domain = ''): string { return $text; }
function wp_trim_words(string $text, int $count = 55, ?string $more = null): string { $words = preg_split('/\s+/u', strip_tags($text), -1, PREG_SPLIT_NO_EMPTY); return count($words) > $count ? implode(' ', array_slice($words, 0, $count)) . ($more ?? '…') : implode(' ', $words); }
function get_current_user_id(): int { return 2; }
function user_can(int $actor, string $key): bool { return $actor === get_current_user_id() && current_user_can($key); }
function is_user_logged_in(): bool { return $GLOBALS['role'] !== 'guest'; }
function current_user_can(string $key): bool {
    return $GLOBALS['role'] === 'manager' || ($GLOBALS['role'] === 'learner'
        && $key === CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('learning_materials_view'));
}
function admin_url(string $path): string { return 'https://school.test/wp-admin/' . $path; }
function add_query_arg(array $query, string $url): string { return $url . '?' . http_build_query($query); }
$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $queries = [];
    public SQLite3 $db;
    public function __construct() {
        $this->db = new SQLite3(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec("CREATE TABLE wp_learning_materials(id INTEGER PRIMARY KEY, title TEXT, description TEXT,
            original_filename TEXT, extension TEXT DEFAULT 'pdf', file_size INTEGER DEFAULT 300,
            uploaded_by_user_id INTEGER DEFAULT 1, created_at TEXT DEFAULT '2026-01-01 00:00:00', source_url TEXT,
            category TEXT DEFAULT '', tags_json TEXT, is_pinned INTEGER DEFAULT 0, publication_status TEXT DEFAULT 'published',
            publish_from TEXT, publish_until TEXT);
            CREATE TABLE wp_learning_material_groups(id INTEGER PRIMARY KEY, material_id INTEGER, group_id TEXT);
            INSERT INTO wp_learning_materials(id,title,description) VALUES (1,'공개 PDF','Full description'),(2,'그룹 PDF','Group');
            INSERT INTO wp_learning_materials(id,title,publication_status) VALUES (3,'초안 PDF','draft');
            INSERT INTO wp_learning_materials(id,title,publish_until) VALUES (4,'만료 PDF','2000-01-01 00:00:00');
            INSERT INTO wp_learning_material_groups VALUES (1,2,'secret');");
    }
    public function prepare(string $sql, mixed ...$args): string {
        return preg_replace_callback('/%[sd]/', static function ($m) use (&$args) {
            $v = array_shift($args);
            return $m[0] === '%d' ? (string)(int)$v : "'" . SQLite3::escapeString((string)$v) . "'";
        }, $sql);
    }
    public function get_results(string $sql, string $format): array {
        $this->queries[] = $sql;
        $result = $this->db->query($sql);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) $rows[] = $row;
        return $rows;
    }
};
$provider = new LearningMaterials\Addon\Material_Activity_Provider();
foreach (array('guest' => 0, 'denied' => 0, 'learner' => 1, 'manager' => 2) as $role => $count) {
    $page = $provider->search(new CodingPanda\OjPlatform\AddonApi\V1\AddonActivityQueryV1(2, '', array('material'), 100));
    if (!$page->isSuccessful() || count($page->items()) !== $count) { throw new RuntimeException('Catalog access mismatch: ' . $role); }
}
$page = $provider->search(new CodingPanda\OjPlatform\AddonApi\V1\AddonActivityQueryV1(99, '', array('material'), 100));
if ($page->items() !== array()) { throw new RuntimeException('Another actor must not be queried'); }
echo "Activity catalog checks passed: login, capability, actor, group and publication boundaries.\n";

function verify(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$role = 'learner';
$wpdb->queries = [];
$item = $provider->search(new CodingPanda\OjPlatform\AddonApi\V1\AddonActivityQueryV1(2, '', ['material'], 1))->items()[0];
verify($item->description() === 'Full description' && $item->contentType() === 'application/pdf', 'Empty search must hydrate DTO');
verify(count($wpdb->queries) === 4 && !str_contains($wpdb->queries[0], 'description')
    && str_contains($wpdb->queries[2], 'WHERE id IN (1)'), 'Hydrate selected IDs only');

$repo = new LearningMaterials\Materials\Material_Repository();
$wpdb->db->exec("UPDATE wp_learning_materials SET category='hidden' WHERE id=2");
for ($i = 5; $i <= 174; ++$i) {
    $pin = (int)($i % 7 === 0);
    $wpdb->db->exec("INSERT INTO wp_learning_materials(id,title,description,original_filename,is_pinned,category)
        VALUES ($i,'Doc $i','Body $i','File $i',$pin,'visible')");
}
$wpdb->db->exec("UPDATE wp_learning_materials SET source_url='https://docs.google.com/document/d/A/edit' WHERE id=168");
$allowed = static fn (array $groups) => !in_array('secret', $groups, true);
$expected = array_merge([1], range(5, 174));
usort($expected, static fn ($a,$b) => (($b % 7 === 0) <=> ($a % 7 === 0)) ?: ($b <=> $a));
foreach ([1, 7, 99999] as $requested) {
    $wpdb->queries = [];
    $page = LearningMaterials\Materials\Material_Catalog::listing($repo, ['lmt_page'=>$requested], $allowed);
    $number = min(15, $requested);
    verify($page['total'] === 171 && $page['page'] === $number && $page['categories'] === ['visible']
        && $page['groups'] === [] && array_column($page['items'],'id') === array_slice($expected, ($number-1)*12, 12), 'ACL facets, page clamp or pin order');
    verify(count($wpdb->queries) === 8 && str_contains($wpdb->queries[0], 'LIMIT 64')
        && !str_contains($wpdb->queries[0], 'description') && str_contains($wpdb->queries[6], 'WHERE id IN ('), 'Three candidate/group batches plus page hydration');
}
foreach ([['type'=>'google'],['q'=>'File 168'],['q'=>'Body 168']] as $filter) {
    $page = LearningMaterials\Materials\Material_Catalog::listing($repo, $filter, $allowed);
    verify($page['total'] === 1 && $page['items'][0]->id === 168 && $page['items'][0]->is_google_link()
        && $page['items'][0]->file_size === 300, 'Filtered cards must be fully hydrated');
}
$console = LearningMaterials\Materials\Material_Catalog::listing($repo, ['status'=>'draft'], $allowed, true, 20);
verify(array_column($console['items'],'id') === [3] && $console['groups'] === [], 'Teacher list retains ACL before draft filter');
require dirname(__DIR__) . '/src/Addon/Workspace_Provider.php';
$role = 'manager';
$wpdb->queries = [];
$choices = LearningMaterials\Addon\Workspace_Provider::query(['actor_id'=>2,'scope'=>'choices','teacher'=>true,'offset'=>80,'limit'=>2]);
verify(array_column($choices, 'ref') === ['material:84','material:85'] && count($wpdb->queries) === 4,
    'Two ID/group batches; offset counts only visible targets');
echo "Catalog SQL: 171 visible materials, exact pages/facets, bounded hydration and workspace batches passed.\n";

function home_url(string $path): string { return 'https://school.test' . $path; }
function esc_html(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_attr(string $s): string { return esc_html($s); }
function esc_url(string $s): string { return esc_html($s); }
function esc_html_e(string $s, string $domain): void { echo esc_html($s); }
function esc_attr_e(string $s, string $domain): void { echo esc_attr($s); }
function wp_nonce_field(string $action): void {}
function nocache_headers(): void {}
function wp_json_encode(array $data): string { return json_encode($data, JSON_THROW_ON_ERROR); }
function selected($a, $b): void { if ($a === $b) echo 'selected'; }
foreach (['Material_List_Ui', 'Page_Response', 'Console_List_Page_Handler', 'Public_List_Page_Handler'] as $class) {
    require dirname(__DIR__) . '/src/Addon/' . $class . '.php';
}
foreach (['learner', 'manager'] as $role) {
    $teacher = $role === 'manager';
    $pageHandler = $teacher ? new LearningMaterials\Addon\Console_List_Page_Handler() : new LearningMaterials\Addon\Public_List_Page_Handler();
    $q = $teacher ? ['status'=>'draft'] : ['q'=>'PDF'];
    $request = new CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1('addon.learning_materials.index', 2, [], $q, 'ko_KR', 'test');
    $html = $pageHandler->handle($request)->body();
    verify(substr_count($html, 'data-ojp-workbar') === 1 && str_contains($html, 'popovertarget="lmt-filter-panel"'), 'One real filter workbar');
    verify(str_contains($html, '/new') === $teacher && str_contains($html, 'name="status"') === $teacher, 'Teacher-only actions');
    verify(str_contains($html, '초안 PDF') === $teacher, 'Draft boundary on actual list');
    verify($teacher || (str_contains($html, '공개 PDF') && !str_contains($html, '그룹 PDF') && !str_contains($html, '만료 PDF')), 'Private titles in public response');
    if (($argv[1] ?? '') === $role) { echo $html; }
}
$ui = LearningMaterials\Addon\Material_List_Ui::class;
parse_str((string)parse_url($ui::url($ui::list_args(['q'=>'C++ & #1', 'return'=>'//outside']), '/list'), PHP_URL_QUERY), $roundTrip);
verify($roundTrip === ['q'=>'C++ & #1'], 'Return query must round-trip without accepting a destination');
echo "Workbar: teacher draft/edit vs learner filtered list and return state passed.\n";
