<?php
// D-013 phase 6b: library items as platform shared materials (Addon API 1.14), with the legacy rule for
// unregistered items and the previous rule on older platforms. Run with PHP CLI and pdo_sqlite.
declare(strict_types=1);

namespace {
    const ARRAY_A = 'ARRAY_A';
    final class WP_Error
    {
        public function __construct(public string $code, public string $message, public array $data = []) {}
        public function get_error_message(): string { return $this->message; }
    }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function wp_json_encode($value, $flags = 0): string { return json_encode($value, $flags | JSON_THROW_ON_ERROR); }
    function home_url(string $path = ''): string { return 'https://school.test' . $path; }
    function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }

    final class LibraryDb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public PDO $db;
        public function __construct()
        {
            $this->db = new PDO('sqlite::memory:');
            $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $this->db->exec('CREATE TABLE wp_oj_essay_library (id INTEGER PRIMARY KEY, owner_id INTEGER, kind TEXT, title TEXT, payload TEXT, shared INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)');
        }
        public function prepare(string $sql, ...$args): string
        {
            $i = 0;
            return preg_replace_callback('/%[ds]/', function ($match) use (&$i, $args) {
                $value = $args[$i++];
                return $match[0] === '%d' ? (string) (int) $value : $this->db->quote((string) $value);
            }, $sql);
        }
        public function insert(string $table, array $data): int|false
        {
            $statement = $this->db->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')');
            $statement->execute(array_values($data));
            $this->insert_id = (int) $this->db->lastInsertId();
            return $statement->rowCount();
        }
        public function query(string $sql): int|false { return $this->db->exec($sql); }
        public function get_row(string $sql, $format): ?array { return $this->db->query($sql)->fetch() ?: null; }
        public function get_results(string $sql, $format): array { return $this->db->query($sql)->fetchAll(); }
    }
    function check(bool $passed, string $name): void
    {
        if (!$passed) {
            throw new RuntimeException('Failed: ' . $name);
        }
        echo 'OK ' . $name . "\n";
    }
}

namespace OJ\EssayInterview {
    /** Only the assessment lookup Library::save needs: assignment 50 belongs to teacher 11. */
    final class Authoring
    {
        public static function own(int $assignmentId, int $teacherId): array|\WP_Error
        {
            return $assignmentId === 50 && $teacherId === 11 ? ['id' => 50, 'topic' => '광합성'] : Store::missing();
        }
        public static function content(array $row): array { return ['materials' => [], 'units' => [['title' => '빛']], 'outOfScope' => '']; }
    }
    final class Store
    {
        public static function dbError(): \WP_Error { return new \WP_Error('essay_db', 'db', ['status' => 500]); }
        public static function missing(): \WP_Error { return new \WP_Error('essay_not_found', '배정된 평가를 찾을 수 없습니다.', ['status' => 404]); }
        public static function stamp(?string $value): ?string { return $value; }
        public static function policy(array $row): array { return ['helpEnabled' => false, 'criteria' => []]; }
    }
    final class AssignmentInput
    {
        public static function validText(mixed $value, int $max): bool { return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max; }
    }
}

namespace {
    use CodingPanda\OjPlatform\AddonApi\V1 as Api;
    use OJ\EssayInterview\Core\Plugin;
    use OJ\EssayInterview\Library;

    $platform = dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform';
    require_once $platform . '/src/Kernel/Autoloader.php';
    \CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);
    require_once dirname(__DIR__) . '/src/Core/Plugin.php';
    require_once dirname(__DIR__) . '/src/Library.php';
    require_once __DIR__ . '/school-gateway.php';
    $wpdb = new LibraryDb();
    $now = '2026-11-01 00:00:00';
    // Legacy rows from before the upgrade: 1 shared by teacher 11, 2 private to teacher 11, 3 private to teacher 12.
    foreach ([[11, 1, '공유 루브릭'], [11, 0, '내 루브릭'], [12, 0, '다른 교사 루브릭']] as [$owner, $shared, $title]) {
        $wpdb->insert('wp_oj_essay_library', ['owner_id' => $owner, 'kind' => 'rubric', 'title' => $title,
            'payload' => '{"rubric":[{"label":"a","levels":[{"score":0},{"score":10}]}]}', 'shared' => $shared, 'created_at' => $now, 'updated_at' => $now]);
    }
    $ids = static fn (array $items): array => array_values(array_map(static fn ($i) => $i['id'], array_filter($items, static fn ($i) => !$i['builtin'])));
    $runtime = new ReflectionProperty(Plugin::class, 'runtime');

    // Older platform: the previous rule (owner or shared flag) unchanged.
    check(Plugin::schools() === null, 'older platform has no school gateway');
    check($ids(Library::listing(12)) === [3, 1], 'old platform: own items and shared items');
    check(is_wp_error(Library::sharing(11, 1)), 'old platform: no sharing panel');
    check(Library::remove(12, 1) !== [] && $wpdb->get_row('SELECT id FROM wp_oj_essay_library WHERE id = 1', ARRAY_A) !== null, 'old platform: only the owner deletes');

    $schools = new FakeSchoolGateway();
    $schools->members = [11 => [5], 12 => [5], 13 => [5], 20 => [6]];
    $runtime->setValue(null, new class($schools) implements Api\AddonSchoolRuntimeContextV1 {
        public function __construct(private Api\AddonSchoolGatewayV1 $gateway) {}
        public function snapshot(): Api\AddonRuntimeSnapshotV1 { throw new LogicException(); }
        public function contexts(): Api\AddonContextGatewayV1 { throw new LogicException(); }
        public function aiTasks(): Api\AddonAiTaskGatewayV1 { throw new LogicException(); }
        public function schools(): Api\AddonSchoolGatewayV1 { return $this->gateway; }
    });

    // Legacy rule on the new platform: shared → 사이트 공개, private → 나만, creator = owner_id.
    $listing = Library::listing(20);
    check($ids($listing) === [1] && $listing[0]['scope'] === 'site' && !$listing[0]['owner'], 'legacy shared item acts as 사이트 공개 for another school');
    check(is_wp_error(Library::item(20, '2')) && is_wp_error(Library::item(12, '2')), 'legacy private item acts as 나만');
    check(is_wp_error(Library::remove(20, 1)), 'legacy item: other teachers cannot delete');

    // New items: registered with the chosen scope (default 학교 내부).
    $items = Library::save(11, ['kind' => 'content', 'title' => '광합성 자료', 'assignment' => 50]);
    $new = max($ids($items));
    check($schools->sharedItem(Library::ITEM_TYPE, $new)?->scope() === 'school' && $schools->sharedItem(Library::ITEM_TYPE, $new)->creatorUserId() === 11,
        'new item registered as 학교 내부 with its creator');
    check((int) $wpdb->get_row('SELECT shared FROM wp_oj_essay_library WHERE id = ' . $new, ARRAY_A)['shared'] === 0, 'school scope never sets the legacy site flag');
    check(in_array($new, $ids(Library::listing(12)), true) && !in_array($new, $ids(Library::listing(20)), true), '학교 내부: same school sees it, other school does not');
    check(!is_wp_error(Library::item(12, (string) $new)) && is_wp_error(Library::item(20, (string) $new)), 'import follows the visibility');
    check(is_wp_error(Library::save(11, ['kind' => 'content', 'title' => 'x', 'assignment' => 50, 'scope' => 'world'])), 'unknown scope rejected');
    $private = max($ids(Library::save(11, ['kind' => 'content', 'title' => '나만 자료', 'assignment' => 50, 'scope' => 'private'])));
    check(!in_array($private, $ids(Library::listing(12)), true), '나만: hidden from colleagues');

    // Only the creator and co-editors delete or open the full panel.
    $row = array_values(array_filter(Library::listing(12), static fn ($i) => $i['id'] === $new))[0];
    check(!$row['owner'], 'a colleague of the same school cannot delete');
    $denied = Library::remove(12, $new);
    check(is_wp_error($denied) && $denied->data['status'] === 403, 'colleague delete refused');
    $schools->shared[Library::ITEM_TYPE][$new]['editors'][] = 13;
    $panel = Library::sharing(11, $new);
    check(is_array($panel) && str_contains($panel['html'], 'library_item:' . $new), 'creator opens the sharing panel');
    check(array_values(array_filter(Library::listing(13), static fn ($i) => $i['id'] === $new))[0]['owner'], 'co-editor may delete');
    Library::remove(13, $new);
    check($wpdb->get_row('SELECT id FROM wp_oj_essay_library WHERE id = ' . $new, ARRAY_A) === null && in_array('library_item:' . $new, $schools->forgotten, true),
        'co-editor delete removes the row and forgets the registration');

    // Legacy item: the owner registers it with its legacy scope when opening the sharing settings.
    check(is_wp_error(Library::sharing(20, 1)) && $schools->sharedItem(Library::ITEM_TYPE, 1) === null, 'only the saving teacher registers a legacy item');
    Library::sharing(11, 1);
    Library::sharing(11, 2);
    check($schools->sharedItem(Library::ITEM_TYPE, 1)?->scope() === 'site' && $schools->sharedItem(Library::ITEM_TYPE, 2)?->scope() === 'private',
        'legacy shared → 사이트 공개, private → 나만 on registration');
    check(count(array_filter(Library::listing(11), static fn ($i) => $i['builtin'])) === 2, 'built-in rubrics stay global');
    echo "Library sharing OK\n";
}
