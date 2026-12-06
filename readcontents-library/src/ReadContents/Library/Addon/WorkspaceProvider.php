<?php
declare(strict_types=1);
namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use ReadContents\Library\Editor\Content\ContentNode;
use ReadContents\Library\Editor\Content\ContentNodeType;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\Storage\ContentRepository;

final class WorkspaceProvider
{
    private const KINDS = ['topic' => '주제', 'chapter' => '장', 'section' => '절', 'lesson' => '레슨'];
    private const PARENTS = ['lesson' => 'section', 'section' => 'chapter', 'chapter' => 'topic'];

    public static function query(array $q): array
    {
        $actor = $q['actor_id'] ?? 0;
        $scope = $q['scope'] ?? '';
        if (!is_int($actor) || $actor < 1 || $actor !== get_current_user_id()
            || !current_user_can(AddonCapabilityKeyV1::wordpress(AddonRoutes::CAPABILITY_VIEW))
            || !in_array($scope, ['choices','resolve'], true)
            || ($scope === 'choices' && (($q['teacher'] ?? false) !== true || !current_user_can('oj_access_console')))) return [];
        $repo = new ContentRepository();
        try { $sharing = TopicSharing::forWorkspace([$repo, 'publishedNode']); } catch (\Throwable) { return []; }
        if ($scope === 'resolve') {
            if (!is_string($q['ref'] ?? null) || !preg_match('/^rc:(topic|chapter|section|lesson):([1-9][0-9]{0,17})$/D', $q['ref'], $m)) return [];
            $row = self::row($repo->publishedNode($m[2]), [$repo, 'publishedNode'], $sharing, $actor);
            return $row && $row['ref'] === $q['ref'] ? [$row] : [];
        }
        $skip = max(0, (int) ($q['offset'] ?? 0));
        $limit = max(1, min(100, (int) ($q['limit'] ?? 20)));
        if (array_key_exists('browse_parent', $q)) {
            return self::branch($repo, $sharing, $actor, $q['browse_parent'], $skip, $limit);
        }
        $out = $ancestors = [];
        $after = 0;
        do {
            $posts = $repo->workspacePosts($after);
            $nodes = [];
            foreach ($posts as $post) {
                $after = (int)$post->ID;
                $node = $repo->workspaceNode($post);
                if (!$node) continue;
                $nodes[] = $node;
                if ($node->type->value !== 'lesson') $ancestors[$node->id] = $node;
            }
            // Imports need not assign parents lower IDs. Fetch missing parents by level,
            // including negative results; never use a cached decision across requests.
            $level = $nodes;
            for ($depth = 0; $level && $depth < 3; ++$depth) {
                $missing = [];
                $next = [];
                foreach ($level as $child) {
                    $id = $child->parentId;
                    if ($id === null || !isset(self::PARENTS[$child->type->value])) continue;
                    if (!array_key_exists($id, $ancestors)) $missing[$id] = $id;
                    elseif ($ancestors[$id]) $next[$id] = $ancestors[$id];
                }
                if ($missing) {
                    foreach ($missing as $id) $ancestors[$id] = null;
                    foreach ($repo->workspacePosts(0, array_values($missing)) as $post) {
                        $parent = $repo->workspaceNode($post);
                        if ($parent) $ancestors[$parent->id] = $next[$parent->id] = $parent;
                    }
                }
                $level = $next;
            }
            $find = static fn ($id) => $ancestors[$id] ?? null;
            foreach ($nodes as $node) {
                $row = self::row($node, $find, $sharing, $actor);
                if (!$row || $skip-- > 0) continue;
                $out[] = $row;
                if (count($out) === $limit) return $out;
            }
        } while (count($posts) === 64);
        return $out;
    }

    private static function branch(ContentRepository $repo, TopicSharing $sharing, int $actor, mixed $parent, int $offset, int $limit): array
    {
        $type = ContentNodeType::TOPIC;
        $parentId = 0;
        $ancestors = [];
        if ($parent !== '') {
            if (!is_string($parent) || !preg_match('/^rc:(topic|chapter):([1-9][0-9]{0,17})$/D', $parent, $match)) return [];
            $node = $repo->publishedNode($match[2]);
            if (!$node || $node->type->value !== $match[1]) return [];
            $ancestors[$node->id] = $node;
            if ($node->parentId !== null) $ancestors[$node->parentId] = $repo->publishedNode($node->parentId);
            if (!self::row($node, static fn ($id) => $ancestors[$id] ?? null, $sharing, $actor)) return [];
            $type = $node->type === ContentNodeType::TOPIC ? ContentNodeType::CHAPTER : ContentNodeType::LESSON;
            $parentId = (int)$node->id;
        }
        [$nodes, $sections] = $repo->workspaceBranch($type, $parentId, $offset, $limit);
        $ancestors += $sections;
        $find = static fn ($id) => $ancestors[$id] ?? null;
        $out = [];
        foreach ($nodes as $node) {
            $row = self::row($node, $find, $sharing, $actor);
            if ($row !== null && $type !== ContentNodeType::LESSON) $row['browse_ref'] = $row['ref'];
            // Null consumes one source position without disclosing a hidden title or identity.
            $out[] = $row;
        }
        return $out;
    }

    private static function row(?ContentNode $node, callable $find, TopicSharing $sharing, int $actor): ?array
    {
        if (!$node || trim($node->title) === '') return null;
        $id = $node->id;
        $topic = $node;
        $path = [];
        while (isset(self::PARENTS[$topic->type->value])) {
            $expected = self::PARENTS[$topic->type->value];
            $topic = $topic->parentId ? $find($topic->parentId) : null;
            if (!$topic || $topic->type->value !== $expected) return null;
            array_unshift($path, $topic->title);
        }
        if ($topic->parentId || !$sharing->canRead($actor, $topic)) return null;
        $type = $node->type->value;
        $url = $type === 'lesson' ? AddonRoutes::lessonPath($id, $node->slug)
            : AddonRoutes::topicOverviewPath($topic->slug) . '?topic_id=' . $topic->id . ($type === 'topic' ? '' : '&unit_id=' . $id);
        return ['ref' => 'rc:' . $type . ':' . $id, 'title' => $node->title, 'kind' => self::KINDS[$type],
            'url' => $url, 'group_id' => 0, 'context' => implode(' / ', $path)];
    }
}
