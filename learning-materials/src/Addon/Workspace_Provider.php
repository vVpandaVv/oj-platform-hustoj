<?php
declare(strict_types=1);
namespace LearningMaterials\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1;
use LearningMaterials\Materials\{Material, Material_Access, Material_Repository};
use LearningMaterials\Support\Capabilities;

final class Workspace_Provider {
    public static function query(array $q): array {
        $actor = $q['actor_id'] ?? 0;
        $scope = $q['scope'] ?? '';
        if (!is_int($actor) || $actor < 1 || $actor !== get_current_user_id() || !Capabilities::can_view()
            || !in_array($scope, ['choices','resolve'], true)
            || ($scope === 'choices' && (($q['teacher'] ?? false) !== true || !current_user_can('oj_access_console')))) return [];
        $repo = new Material_Repository();
        $access = new Material_Access();
        $groups = [];
        foreach ($q['group_ids'] ?? [] as $id) {
            if (is_int($id) && $id > 0) $groups['group:' . $id] = $id;
        }
        $decisions = [];
        $now = time();
        $rows = static function (Material $material, array $assigned) use ($access, $groups, $actor, $q, $now, &$decisions): array {
            if (!$material->is_available($now) || trim($material->title) === '') return [];
            if (!$access->can_view($actor, $assigned, $material)) return [];
            $targets = [];
            if (!$assigned) $targets[] = 0;
            foreach ($assigned as $key) {
                if (!isset($groups[$key])) continue;
                $operation = ($q['teacher'] ?? false) === true ? 'view' : 'participate';
                if (!isset($decisions[$key])) {
                    $decision = Runtime_Bridge::context_gateway()?->authorize(new AddonContextAccessRequestV1($actor, 'group', $key, $operation));
                    $decisions[$key] = $decision?->isAllowed() && $decision->snapshot()?->lifecycleState() === 'active';
                }
                if ($decisions[$key]) $targets[] = $groups[$key];
            }
            return array_map(static fn(int $group): array => [
                'ref' => 'material:' . $material->id . ($group ? ':g:' . $group : ''),
                'title' => $material->title, 'kind' => '학습자료', 'url' => '/oj-addons/learning-materials/' . $material->id,
                'group_id' => $group,
            ], $targets);
        };
        try {
            if ($scope === 'resolve') {
                if (!preg_match('/^material:([1-9][0-9]{0,17})(?::g:[1-9][0-9]{0,17})?$/D', $q['ref'] ?? '', $m)) return [];
                $material = $repo->find((int) $m[1]);
                foreach ($material ? $rows($material, $repo->group_ids_for($material->id)) : [] as $row) {
                    if ($row['ref'] === $q['ref']) return [$row];
                    if ($q['ref'] === 'material:'.$material->id) {
                        // An imported class holds the material identity before its new teacher chooses groups.
                        $row['ref'] = $q['ref'];
                        return [$row];
                    }
                }
                return [];
            }
            $skip = max(0, (int) ($q['offset'] ?? 0));
            $limit = max(1, min(100, (int) ($q['limit'] ?? 20)));
            $out = []; $after = 0;
            do {
                $batch = $repo->workspace_page($after, 64, $now);
                $assigned = $repo->group_ids_map(array_column($batch, 'id'));
                foreach ($batch as $material) {
                    $after = $material->id;
                    foreach ($rows($material, $assigned[$material->id] ?? []) as $row) {
                        if ($skip-- > 0) continue;
                        $out[] = $row;
                        if (count($out) === $limit) return $out;
                    }
                }
            } while (count($batch) === 64);
            return $out;
        } catch (\Throwable) { return []; }
    }
}
