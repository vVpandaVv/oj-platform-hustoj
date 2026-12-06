<?php
declare(strict_types=1);

namespace LearningMaterials\Materials;

final class Material_Catalog {
    public static function listing(Material_Repository $repository, array $query, callable $can_view, bool $console = false, int $per_page = 12): array {
        $now = time();
        $searching = is_string($query['q'] ?? null) && trim($query['q']) !== '';
        $type = is_string($query['type'] ?? null) && trim($query['type']) !== '';
        $result = self::ordered_page($repository->catalog_rows($console, $now, $searching, $type), $query, $can_view, $console, $now, $per_page);
        $ids = array_column($result['items'], 'id');
        $result['items'] = $result['group_map'] = [];
        foreach ($repository->selected_rows($ids) as [$material, $groups]) {
            if ((!$console && !$material->is_available($now)) || !$can_view($groups, $material)
                || !self::matches($material, $groups, $result['filters'], $now)) continue;
            $result['items'][] = $material;
            $result['group_map'][$material->id] = $groups;
        }
        return $result;
    }

    /** Compatibility entry point for callers with an already materialized catalog. */
    public static function page(array $materials, array $group_map, array $query, callable $can_view, bool $console = false, ?int $now = null, int $per_page = 12): array {
        $rows = [];
        foreach ($materials as $material) $rows[] = [$material, $group_map[$material->id] ?? [], -count($rows)];
        usort($rows, static fn ($a, $b) => ($b[0]->is_pinned <=> $a[0]->is_pinned)
            ?: strcmp($b[0]->created_at, $a[0]->created_at) ?: ($b[0]->id <=> $a[0]->id));
        return self::ordered_page($rows, $query, $can_view, $console, $now ?? time(), $per_page);
    }

    /** @param iterable<array{Material,list<string>}> $rows in pin/date/ID descending order */
    private static function ordered_page(iterable $rows, array $query, callable $can_view, bool $console, int $now, int $per_page): array {
        $filters = [];
        foreach (['q', 'type', 'category', 'tag', 'group', 'status'] as $key) {
            $filters[$key] = is_string($query[$key] ?? null) ? trim($query[$key]) : '';
        }
        if (!$console) $filters['status'] = '';
        $per_page = max(1, min(100, $per_page));
        $requested = max(1, is_scalar($query['lmt_page'] ?? null) ? (int)$query['lmt_page'] : 1);
        $items = $group_map = $current = $current_groups = $facets = $decisions = [];
        $authorized = static function (string $group) use ($can_view, &$decisions): bool {
            return $decisions[$group] ??= (bool)$can_view([$group]);
        };
        $total = 0;
        $page = 1;
        foreach ($rows as $row) {
            [$material, $ids] = $row;
            $rank = $row[2] ?? $material->id;
            if ((!$console && !$material->is_available($now)) || !$can_view($ids, $material)) continue;
            // Facet ties (and the group menu) historically follow descending material ID,
            // then the order within that material, independently of pin and creation date.
            foreach (['categories' => $material->category === '' ? [] : [$material->category],
                'tags' => $material->tags, 'groups' => $ids] as $field => $values) {
                foreach ($values as $index => $value) {
                    if ($field === 'groups' && !$authorized($value)) continue;
                    if (!isset($facets[$field][$value]) || $rank > $facets[$field][$value][0]) {
                        $facets[$field][$value] = [$rank, $index, $value];
                    }
                }
            }
            if (($filters['group'] !== '' && !$authorized($filters['group'])) || !self::matches($material, $ids, $filters, $now)) continue;

            // Keep only the requested page and the current (possible clamped last) page.
            $page = intdiv($total++, $per_page) + 1;
            if (count($current) === $per_page) $current = $current_groups = [];
            $current[] = $material;
            $current_groups[$material->id] = $ids;
            if ($page === $requested) {
                $items[] = $material;
                $group_map[$material->id] = $ids;
            }
        }
        $result = ['items' => $requested > $page ? $current : $items, 'total' => $total,
            'group_map' => $requested > $page ? $current_groups : $group_map, 'page' => min($requested, $page),
            'pages' => $page, 'filters' => $filters];
        foreach (['categories', 'tags', 'groups'] as $field) {
            $values = $facets[$field] ?? [];
            usort($values, static fn ($a, $b) => ($b[0] <=> $a[0]) ?: ($a[1] <=> $b[1]));
            $result[$field] = array_column($values, 2);
            if ($field !== 'groups') sort($result[$field], SORT_NATURAL | SORT_FLAG_CASE);
        }
        return $result;
    }

    private static function matches(Material $material, array $groups, array $filters, int $now): bool {
        return ($filters['type'] === '' || $material->type() === $filters['type'])
            && ($filters['category'] === '' || $material->category === $filters['category'])
            && ($filters['tag'] === '' || in_array($filters['tag'], $material->tags, true))
            && ($filters['group'] === '' || in_array($filters['group'], $groups, true))
            && ($filters['status'] === '' || $material->publication_state($now) === $filters['status'])
            && self::matches_search($material, $filters['q']);
    }

    public static function matches_search(Material $material, string $search): bool {
        return $search === '' || str_contains(strtolower(implode(' ', [$material->title, $material->description,
            $material->original_filename, $material->category, implode(' ', $material->tags)])), strtolower($search));
    }
}
