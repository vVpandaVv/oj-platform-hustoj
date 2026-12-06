<?php
/**
 * Storage layer for content hierarchy and Plate lesson documents.
 *
 * @package ReadContentsLibrary\Storage
 */

declare(strict_types=1);

namespace ReadContents\Library\Editor\Storage;

use ReadContents\Library\Editor\Content\ContentNode;
use ReadContents\Library\Editor\Content\ContentRevisionPolicy;
use ReadContents\Library\Editor\Content\ContentNodeType;
use ReadContents\Library\Editor\Content\ContentPostType;
use ReadContents\Library\Editor\Content\ContentStatus;
use ReadContents\Library\Editor\Content\LessonDocument;
use InvalidArgumentException;
use RuntimeException;
use WP_Post;
use WP_Query;

final class ContentRepository
{
    private const META_TYPE = '_rcis_node_type';
    private const META_STATUS = '_rcis_node_status';
    private const META_CONTENT_TYPE = '_rcis_content_type';
    private const META_SCHEMA_VERSION = '_rcis_schema_version';
    private const META_METADATA = '_rcis_metadata';
    private const META_LESSON_DOCUMENT = '_rcis_lesson_document';

    /**
     * @param array<string, mixed> $filters
     * @return array<int, ContentNode>
     */
    public function listNodes(array $filters = [], bool $publishedOnly = false): array
    {
        return $this->queryNodes($filters, $publishedOnly);
    }

    public function catalogNodes(array $filters): iterable
    {
        yield from $this->orderedNodes($filters, false);
    }

    private function orderedNodes(array $filters, bool $publishedOnly, array $scope = []): iterable
    {
        for ($offset = 0; ; $offset += 128) {
            $nodes = $this->queryNodes($filters, $publishedOnly, $scope + ['posts_per_page' => 128, 'offset' => $offset,
                'orderby' => ['menu_order' => 'ASC', 'date' => 'ASC', 'ID' => 'ASC']]);
            yield from $nodes;
            if (count($nodes) < 128) break;
        }
    }

    private function queryNodes(array $filters, bool $publishedOnly, array $queryScope = []): array
    {
        $meta_query = ['relation' => 'AND'];
        if ($publishedOnly) $filters['status'] = ContentStatus::PUBLISHED->value;

        if (! empty($filters['type'])) {
            $type = $this->readType($filters['type']);
            $meta_query[] = [
                'key' => self::META_TYPE,
                'value' => $type->value,
            ];
        }

        if (! empty($filters['status'])) {
            $status = $this->readStatus($filters['status']);
            $meta_query[] = [
                'key' => self::META_STATUS,
                'value' => $status->value,
            ];
        } elseif (! array_key_exists('includeArchived', $filters) || ! $filters['includeArchived']) {
            $meta_query[] = [
                'key' => self::META_STATUS,
                'value' => ContentStatus::ARCHIVED->value,
                'compare' => '!=',
            ];
        }

        $query_args = [
            'post_type' => ContentPostType::POST_TYPE,
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => -1,
            'orderby' => [
                'menu_order' => 'ASC',
                'date' => 'ASC',
            ],
            'order' => 'ASC',
            'meta_query' => $meta_query,
            'no_found_rows' => true,
        ];

        if ($publishedOnly) {
            $query_args['post_status'] = 'publish';
            $query_args['has_password'] = false;
        }
        if (array_key_exists('parentId', $filters)) {
            $query_args['post_parent'] = $this->toPostId($filters['parentId']);
        }

        $query = new WP_Query($queryScope + $query_args);

        return array_values(
            array_map(
                fn (WP_Post $post): ContentNode => $this->nodeFromPost($post),
                $query->posts
            )
        );
    }

    public function getNode(string $id): ?ContentNode
    {
        $post = get_post($this->toPostId($id));

        if (! $post instanceof WP_Post || ContentPostType::POST_TYPE !== $post->post_type) {
            return null;
        }

        return $this->nodeFromPost($post);
    }

    public function publishedNode(string $id): ?ContentNode
    {
        $post = get_post($this->toPostId($id));
        return $post instanceof WP_Post ? $this->workspaceNode($post) : null;
    }

    /** One source window in book order. Read labels only, never lesson documents or the whole list of sections. */
    public function workspaceBranch(ContentNodeType $type, int $parent, int $offset, int $limit): array
    {
        global $wpdb;
        $lessons = $type === ContentNodeType::LESSON;
        $posts = $wpdb->posts;
        $meta = $wpdb->postmeta;
        // EXISTS keeps duplicate historical meta rows from multiplying a page.
        $published = static fn (string $alias, string $kind): string => $wpdb->prepare(
            "{$alias}.post_type = %s AND {$alias}.post_status = 'publish' AND {$alias}.post_password = ''
             AND EXISTS (SELECT 1 FROM {$meta} m WHERE m.post_id = {$alias}.ID AND m.meta_key = %s AND m.meta_value = %s)
             AND EXISTS (SELECT 1 FROM {$meta} m WHERE m.post_id = {$alias}.ID AND m.meta_key = %s AND m.meta_value = %s)",
            ContentPostType::POST_TYPE, self::META_TYPE, $kind, self::META_STATUS, ContentStatus::PUBLISHED->value
        );
        $sectionFields = $lessons ? ', s.ID AS section_id, s.post_title AS section_title' : '';
        $join = $lessons ? " JOIN {$posts} s ON s.ID = n.post_parent" : '';
        $where = $published('n', $type->value);
        if ($lessons) $where .= ' AND '.$published('s', 'section');
        $branch = $lessons ? 's' : 'n';
        $order = $lessons ? 's.menu_order, s.post_date, s.ID, ' : '';
        $tail = $wpdb->prepare(" AND {$branch}.post_parent = %d ORDER BY {$order}n.menu_order, n.post_date, n.ID LIMIT %d OFFSET %d",
            $parent, min(100, max(1, $limit)), max(0, $offset));
        $rows = $wpdb->get_results("SELECT n.ID, n.post_parent, n.post_name, n.post_title{$sectionFields} FROM {$posts} n{$join} WHERE {$where}{$tail}");
        if (!is_array($rows) || $wpdb->last_error !== '') throw new RuntimeException('Reading branch query failed.');
        $nodes = $sections = [];
        foreach ($rows as $r) {
            $nodes[] = new ContentNode((string)$r->ID, $r->post_name, (string)apply_filters('the_title', $r->post_title, (int)$r->ID),
                $type, ContentStatus::PUBLISHED, $r->post_parent ? (string)$r->post_parent : null);
            if ($lessons && !isset($sections[$r->section_id])) {
                $sections[$r->section_id] = new ContentNode((string)$r->section_id, '', (string)apply_filters('the_title', $r->section_title, (int)$r->section_id),
                    ContentNodeType::SECTION, ContentStatus::PUBLISHED, (string)$parent);
            }
        }
        return [$nodes, $sections];
    }

    /** Return a keyset batch of posts, or just the requested ancestor posts. WP primes their metadata together. */
    public function workspacePosts(int $after, ?array $ids = null): array
    {
        if ($ids === []) return [];
        $args = ['post_type' => ContentPostType::POST_TYPE, 'post_status' => 'publish',
            'has_password' => false, 'orderby' => 'ID', 'order' => 'ASC', 'posts_per_page' => 64,
            'no_found_rows' => true, 'update_post_term_cache' => false,
            'meta_key' => self::META_STATUS, 'meta_value' => ContentStatus::PUBLISHED->value];
        if ($ids !== null) $args['post__in'] = array_map('intval', $ids);
        if (!$after) return (new WP_Query($args))->posts;

        global $wpdb;
        $query = new WP_Query();
        $cursor = static fn (string $where, WP_Query $q): string => $q === $query
            ? $where . $wpdb->prepare(" AND {$wpdb->posts}.ID > %d", $after) : $where;
        add_filter('posts_where', $cursor, 10, 2);
        try {
            return $query->query($args);
        } finally {
            remove_filter('posts_where', $cursor);
        }
    }

    public function workspaceNode(WP_Post $post): ?ContentNode
    {
        if ($post->post_type !== ContentPostType::POST_TYPE || $post->post_status !== 'publish' || $post->post_password !== '') return null;
        $node = $this->nodeFromPost($post);
        return $node->status === ContentStatus::PUBLISHED ? $node : null;
    }

    public function getNodeBySlug(string $slug): ?ContentNode
    {
        $nodes = $this->getNodesBySlug($slug);

        return count($nodes) === 1 ? $nodes[0] : null;
    }

    /** @return list<ContentNode> */
    public function getNodesBySlug(string $slug): array
    {
        $slug = sanitize_title($slug);

        if ('' === $slug) {
            return [];
        }

        $posts = get_posts(
            [
                'name' => $slug,
                'post_type' => ContentPostType::POST_TYPE,
                'post_status' => ['publish', 'draft', 'pending', 'private'],
                'posts_per_page' => -1,
                'no_found_rows' => true,
            ]
        );
        return array_values(array_map(fn (WP_Post $post): ContentNode => $this->nodeFromPost($post), $posts));
    }

    public function hasTopics(): bool
    {
        return [] !== $this->queryNodes(
            [
                'type' => ContentNodeType::TOPIC->value,
                'includeArchived' => true,
            ], false, ['posts_per_page' => 1]
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function createNode(array $payload): ContentNode
    {
        $type = $this->readType($payload['type'] ?? '');
        $title = $this->readTitle($payload['title'] ?? '');
        $status = $this->readStatus($payload['status'] ?? ContentStatus::DRAFT->value);
        $parent_id = $this->readNullableId($payload['parentId'] ?? null);
        $order = $this->readOrder($payload['order'] ?? 0);
        $slug = sanitize_title((string) ($payload['slug'] ?? $title));
        $content_type = $this->readString($payload['contentType'] ?? 'default', 'default');
        $schema_version = $this->readString($payload['schemaVersion'] ?? '1.0.0', '1.0.0');
        $metadata = $this->readArray($payload['metadata'] ?? []);

        $this->assertParentAllowed($type, $parent_id);

        $post_id = wp_insert_post(
            [
                'post_type' => ContentPostType::POST_TYPE,
                'post_status' => $this->mapDomainStatusToPostStatus($status),
                'post_title' => $title,
                'post_name' => $slug,
                'post_parent' => $parent_id ? (int) $parent_id : 0,
                'menu_order' => $order,
            ],
            true
        );

        if (is_wp_error($post_id)) {
            throw new RuntimeException($post_id->get_error_message());
        }

        $this->writeNodeMeta((int) $post_id, $type, $status, $content_type, $schema_version, $metadata);

        $node = $this->getNode((string) $post_id);

        if (! $node) {
            throw new RuntimeException(__('Created content node could not be loaded.', 'readcontents-library'));
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function updateNode(string $id, array $payload): ContentNode
    {
        $existing = $this->getNode($id);

        if (! $existing) {
            throw new InvalidArgumentException(__('Content node was not found.', 'readcontents-library'));
        }

        if (isset($payload['type']) && $payload['type'] !== $existing->type->value) {
            throw new InvalidArgumentException(__('Content node type cannot be changed after creation.', 'readcontents-library'));
        }

        $title = array_key_exists('title', $payload) ? $this->readTitle($payload['title']) : $existing->title;
        $status = array_key_exists('status', $payload) ? $this->readStatus($payload['status']) : $existing->status;
        $parent_id = array_key_exists('parentId', $payload) ? $this->readNullableId($payload['parentId']) : $existing->parentId;
        $order = array_key_exists('order', $payload) ? $this->readOrder($payload['order']) : $existing->order;
        $slug = array_key_exists('slug', $payload) ? sanitize_title((string) $payload['slug']) : $existing->slug;
        $content_type = array_key_exists('contentType', $payload) ? $this->readString($payload['contentType'], 'default') : $existing->contentType;
        $schema_version = array_key_exists('schemaVersion', $payload) ? $this->readString($payload['schemaVersion'], '1.0.0') : $existing->schemaVersion;
        $metadata = array_key_exists('metadata', $payload) ? $this->readArray($payload['metadata']) : $existing->metadata;

        if ((string) $id === (string) $parent_id) {
            throw new InvalidArgumentException(__('Content node cannot be its own parent.', 'readcontents-library'));
        }

        $this->assertParentAllowed($existing->type, $parent_id);
        $this->assertNoParentCycle($id, $parent_id);

        $updated = wp_update_post(
            [
                'ID' => (int) $id,
                'post_status' => $this->mapDomainStatusToPostStatus($status),
                'post_title' => $title,
                'post_name' => $slug,
                'post_parent' => $parent_id ? (int) $parent_id : 0,
                'menu_order' => $order,
            ],
            true
        );

        if (is_wp_error($updated)) {
            throw new RuntimeException($updated->get_error_message());
        }

        $this->writeNodeMeta((int) $id, $existing->type, $status, $content_type, $schema_version, $metadata);

        $node = $this->getNode($id);

        if (! $node) {
            throw new RuntimeException(__('Updated content node could not be loaded.', 'readcontents-library'));
        }

        return $node;
    }

    public function archiveNode(string $id): ContentNode
    {
        return $this->updateNode(
            $id,
            [
                'status' => ContentStatus::ARCHIVED->value,
            ]
        );
    }

    public function restoreNode(string $id): ContentNode
    {
        $node = $this->getNode($id);
        if (!$node || $node->status !== ContentStatus::ARCHIVED) {
            throw new InvalidArgumentException('보관된 항목만 복원할 수 있습니다. 목록을 새로고침해 주세요.');
        }
        $parent_id = $node->parentId;
        $seen = [$id => true];
        while ($parent_id) {
            if (isset($seen[$parent_id])) throw new InvalidArgumentException('목차의 상위 항목 연결을 확인해 주세요.');
            $seen[$parent_id] = true;
            $parent = $this->getNode($parent_id);
            if (!$parent || $parent->status === ContentStatus::ARCHIVED) {
                throw new InvalidArgumentException('상위 항목을 먼저 복원해 주세요.');
            }
            $parent_id = $parent->parentId;
        }
        return $this->updateNode(
            $id,
            [
                'status' => ContentStatus::DRAFT->value,
            ]
        );
    }

    /**
     * Permanently delete a node and all descendant nodes.
     *
     * @return array{node: array<string, mixed>, deleted: array{topics: int, chapters: int, sections: int, lessons: int}}
     */
    public function deleteNode(string $id): array
    {
        $node = $this->getNode($id);

        if (! $node) {
            throw new InvalidArgumentException(__('Content node was not found.', 'readcontents-library'));
        }

        $deleted = [
            'topics' => 0,
            'chapters' => 0,
            'sections' => 0,
            'lessons' => 0,
        ];
        $deleted_node = $node->toArray();

        $this->deleteNodeRecursive($node, $deleted);

        return [
            'node' => $deleted_node,
            'deleted' => $deleted,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildTopicTree(string $topic_id, bool $publishedOnly = false): array
    {
        $topic = $this->getNode($topic_id);

        if (! $topic || ContentNodeType::TOPIC !== $topic->type) {
            throw new InvalidArgumentException(__('Topic was not found.', 'readcontents-library'));
        }

        return $this->buildTopicTrees([$topic], $publishedOnly)[0];
    }

    /** Expand only the supplied topics. Each sibling list keeps the listNodes ordering and visibility. */
    public function buildTopicTrees(array $topics, bool $publishedOnly = false): array
    {
        $parents = array_column($topics, 'id');
        $children = [];
        foreach (['chapter', 'section', 'lesson'] as $type) {
            $next = [];
            foreach (array_chunk($parents, 64) as $ids) {
                $nodes = $this->orderedNodes(['type' => $type], $publishedOnly, ['post_parent__in' => array_map('intval', $ids)]);
                foreach ($nodes as $node) {
                    $children[$node->parentId][] = $node;
                    if ($type !== 'lesson') $next[] = $node->id;
                }
            }
            $parents = $next;
        }
        $trees = [];
        foreach ($topics as $topic) {
            $chapters = [];
            foreach ($children[$topic->id] ?? [] as $chapter) {
                $sections = [];
                foreach ($children[$chapter->id] ?? [] as $section) {
                    $sections[] = ['section' => $section->toArray(), 'lessons' => $this->nodesToArray($children[$section->id] ?? [])];
                }
                $chapters[] = ['chapter' => $chapter->toArray(), 'sections' => $sections];
            }
            $trees[] = ['topic' => $topic->toArray(), 'chapters' => $chapters];
        }
        return $trees;
    }

    /** The public index needs counts and the first published leaf in tree order, not lesson documents. */
    public function catalogCards(array $topics): array
    {
        $cards = $chapterTopic = $sectionChapter = $sectionCounts = $firstLesson = [];
        foreach ($topics as $topic) {
            $cards[$topic->id] = ['title' => $topic->title, 'slug' => $topic->slug,
                'chapters' => 0, 'lessons' => 0, 'first' => null];
        }
        foreach ($this->catalogChildren(array_keys($cards), 'chapter') as $node) $chapterTopic[$node->id] = $node->parentId;
        foreach ($this->catalogChildren(array_keys($chapterTopic), 'section') as $node) $sectionChapter[$node->id] = $node->parentId;
        foreach ($this->catalogChildren(array_keys($sectionChapter), 'lesson') as $node) {
            $sectionCounts[$node->parentId] = 1 + ($sectionCounts[$node->parentId] ?? 0);
            $firstLesson[$node->parentId] ??= $node->id;
        }
        $chapterFirst = [];
        foreach ($sectionChapter as $section => $chapter) {
            if (!isset($firstLesson[$section])) continue;
            $cards[$chapterTopic[$chapter]]['lessons'] += $sectionCounts[$section];
            $chapterFirst[$chapter] ??= $firstLesson[$section];
        }
        foreach ($chapterTopic as $chapter => $topic) {
            if (!isset($chapterFirst[$chapter])) continue;
            ++$cards[$topic]['chapters'];
            $cards[$topic]['first'] ??= $chapterFirst[$chapter];
        }
        return array_values(array_filter($cards, static fn ($card) => $card['lessons'] > 0));
    }

    private function catalogChildren(array $parents, string $type): iterable
    {
        foreach (array_chunk($parents, 64) as $ids) {
            // As in buildTopicTree(false), WP status is distinct from domain publication.
            $nodes = $this->orderedNodes(['type' => $type], false, ['post_parent__in' => $ids]);
            foreach ($nodes as $node) if ($node->status === ContentStatus::PUBLISHED) yield $node;
        }
    }

    public function getLessonDocument(string $lesson_id): LessonDocument
    {
        $lesson = $this->requireLesson($lesson_id);
        $stored = get_post_meta((int) $lesson->id, self::META_LESSON_DOCUMENT, true);

        if (is_array($stored) && isset($stored['plateValue']) && is_array($stored['plateValue'])) {
            return new LessonDocument(
                $lesson->id,
                array_values($stored['plateValue']),
                $this->readArray($stored['assets'] ?? []),
                $this->readArray($stored['visuals'] ?? []),
                $this->readString($stored['schemaVersion'] ?? '1.0.0', '1.0.0'),
                max(1, (int) ($stored['revision'] ?? 1))
            );
        }

        return new LessonDocument(
            $lesson->id,
            [
                [
                    'type' => 'h1',
                    'children' => [
                        [
                            'text' => $lesson->title,
                        ],
                    ],
                ],
                [
                    'type' => 'p',
                    'children' => [
                        [
                            'text' => '',
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function saveLessonDocument(string $lesson_id, array $payload): LessonDocument
    {
        $lesson = $this->requireLesson($lesson_id);

        if (! isset($payload['plateValue']) || ! is_array($payload['plateValue'])) {
            throw new InvalidArgumentException(__('Plate editor value must be an array.', 'readcontents-library'));
        }

        $previous = $this->getLessonDocument($lesson->id);
        ContentRevisionPolicy::assertExpected($previous->revision, $payload['revision'] ?? null);
        $document = new LessonDocument(
            $lesson->id,
            array_values($payload['plateValue']),
            $this->readArray($payload['assets'] ?? []),
            $this->readArray($payload['visuals'] ?? []),
            $this->readString($payload['schemaVersion'] ?? $previous->schemaVersion, $previous->schemaVersion),
            $previous->revision + 1
        );

        update_post_meta((int) $lesson->id, self::META_LESSON_DOCUMENT, wp_slash($document->toArray()));

        return $document;
    }

    /**
     * @param array<int, ContentNode> $nodes
     * @return array<int, array<string, mixed>>
     */
    public function nodesToArray(array $nodes): array
    {
        return array_values(
            array_map(
                static fn (ContentNode $node): array => $node->toArray(),
                $nodes
            )
        );
    }

    private function nodeFromPost(WP_Post $post): ContentNode
    {
        $type = ContentNodeType::tryFrom((string) get_post_meta($post->ID, self::META_TYPE, true)) ?? ContentNodeType::TOPIC;
        $status = ContentStatus::tryFrom((string) get_post_meta($post->ID, self::META_STATUS, true)) ?? ContentStatus::DRAFT;
        $metadata = get_post_meta($post->ID, self::META_METADATA, true);

        return new ContentNode(
            (string) $post->ID,
            $post->post_name,
            get_the_title($post),
            $type,
            $status,
            $post->post_parent > 0 ? (string) $post->post_parent : null,
            (int) $post->menu_order,
            $this->readString(get_post_meta($post->ID, self::META_CONTENT_TYPE, true), 'default'),
            $this->readString(get_post_meta($post->ID, self::META_SCHEMA_VERSION, true), '1.0.0'),
            is_array($metadata) ? $metadata : []
        );
    }

    private function writeNodeMeta(
        int $post_id,
        ContentNodeType $type,
        ContentStatus $status,
        string $content_type,
        string $schema_version,
        array $metadata
    ): void {
        update_post_meta($post_id, self::META_TYPE, $type->value);
        update_post_meta($post_id, self::META_STATUS, $status->value);
        update_post_meta($post_id, self::META_CONTENT_TYPE, $content_type);
        update_post_meta($post_id, self::META_SCHEMA_VERSION, $schema_version);
        update_post_meta($post_id, self::META_METADATA, $metadata);
    }

    private function requireLesson(string $lesson_id): ContentNode
    {
        $lesson = $this->getNode($lesson_id);

        if (! $lesson || ContentNodeType::LESSON !== $lesson->type) {
            throw new InvalidArgumentException(__('Lesson was not found.', 'readcontents-library'));
        }

        return $lesson;
    }

    /**
     * @param array{topics: int, chapters: int, sections: int, lessons: int} $deleted
     */
    private function deleteNodeRecursive(ContentNode $node, array &$deleted): void
    {
        $children = $this->listNodes(
            [
                'parentId' => $node->id,
                'includeArchived' => true,
            ]
        );

        foreach ($children as $child) {
            $this->deleteNodeRecursive($child, $deleted);
        }

        // WordPress removes the document metadata only when post deletion succeeds.
        $result = wp_delete_post((int) $node->id, true);

        if (! $result) {
            throw new RuntimeException(__('Content node could not be deleted.', 'readcontents-library'));
        }

        match ($node->type) {
            ContentNodeType::TOPIC => ++$deleted['topics'],
            ContentNodeType::CHAPTER => ++$deleted['chapters'],
            ContentNodeType::SECTION => ++$deleted['sections'],
            ContentNodeType::LESSON => ++$deleted['lessons'],
        };
    }

    private function readType(mixed $value): ContentNodeType
    {
        $type = ContentNodeType::tryFrom((string) $value);

        if (! $type) {
            throw new InvalidArgumentException(__('Invalid content node type.', 'readcontents-library'));
        }

        return $type;
    }

    private function readStatus(mixed $value): ContentStatus
    {
        $status = ContentStatus::tryFrom((string) $value);

        if (! $status) {
            throw new InvalidArgumentException(__('Invalid content status.', 'readcontents-library'));
        }

        return $status;
    }

    private function readNullableId(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        $id = $this->toPostId($value);

        if ($id <= 0) {
            throw new InvalidArgumentException(__('Invalid parent content node.', 'readcontents-library'));
        }

        return (string) $id;
    }

    private function readTitle(mixed $value): string
    {
        $title = trim(sanitize_text_field((string) $value));

        if ('' === $title) {
            throw new InvalidArgumentException(__('Content title is required.', 'readcontents-library'));
        }

        return $title;
    }

    private function readOrder(mixed $value): int
    {
        return max(0, (int) $value);
    }

    private function readString(mixed $value, string $fallback): string
    {
        $string = trim(sanitize_text_field((string) $value));

        return '' !== $string ? $string : $fallback;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function readArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function toPostId(mixed $value): int
    {
        return max(0, absint($value));
    }

    private function mapDomainStatusToPostStatus(ContentStatus $status): string
    {
        return ContentStatus::PUBLISHED === $status ? 'publish' : 'draft';
    }

    private function assertParentAllowed(ContentNodeType $type, ?string $parent_id): void
    {
        $expected_parent = match ($type) {
            ContentNodeType::TOPIC => null,
            ContentNodeType::CHAPTER => ContentNodeType::TOPIC,
            ContentNodeType::SECTION => ContentNodeType::CHAPTER,
            ContentNodeType::LESSON => ContentNodeType::SECTION,
        };

        if (null === $expected_parent) {
            if (null !== $parent_id) {
                throw new InvalidArgumentException(__('Topic cannot have a parent.', 'readcontents-library'));
            }

            return;
        }

        $parent = $parent_id ? $this->getNode($parent_id) : null;

        if (! $parent || $expected_parent !== $parent->type) {
            throw new InvalidArgumentException(__('Content node parent does not match the required hierarchy.', 'readcontents-library'));
        }
    }

    private function assertNoParentCycle(string $id, ?string $parent_id): void
    {
        $cursor = $parent_id;

        while ($cursor) {
            if ((string) $id === (string) $cursor) {
                throw new InvalidArgumentException(__('Content hierarchy cannot contain a cycle.', 'readcontents-library'));
            }

            $parent = $this->getNode($cursor);
            $cursor = $parent ? $parent->parentId : null;
        }
    }
}
