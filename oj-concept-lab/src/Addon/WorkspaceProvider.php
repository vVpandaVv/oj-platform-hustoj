<?php
declare(strict_types=1);
namespace OjConceptLab\Addon;
use OjConceptLab\Activities\Catalog;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

final class WorkspaceProvider {
    public static function query(array $q): array {
        $actor = $q['actor_id'] ?? 0;
        $scope = $q['scope'] ?? '';
        if (!is_int($actor) || $actor < 1 || $actor !== get_current_user_id()
            || !current_user_can(AddonCapabilityKeyV1::wordpress(Registration::LEARN))
            || !in_array($scope, ['choices','resolve'], true)
            || ($scope === 'choices' && (($q['teacher'] ?? false) !== true || !current_user_can('oj_access_console')))) return [];
        $templates=PracticeTemplates::host();
        if ($templates && ($scope==='choices' || str_starts_with((string)($q['ref']??''),'design:')
            || (($q['teacher']??false) === true && !$templates->allowed($actor)))) return $templates->workspace($q);
        // Fixed, eleven-entry catalog. Do not read example datasets or browser experiment state.
        try { $items = Catalog::all(false, Catalog::closed_ids($actor, true)); } catch (\Throwable) { return []; }
        if ($scope === 'resolve') {
            $ref = $q['ref'] ?? '';
            if (!preg_match('/^concept:([a-z0-9-]+)$/D', $ref, $m) || !isset($items[$m[1]])) return [];
            $items = [$items[$m[1]]];
        } else {
            $items = array_slice($items, max(0, (int) ($q['offset'] ?? 0)), max(1, min(100, (int) ($q['limit'] ?? 20))));
        }
        return array_values(array_map(static fn(array $item): array => [
            'ref' => 'concept:' . $item['id'], 'title' => $item['title'], 'kind' => '개념 체험', 'context' => $item['category'],
            'url' => '/oj-addons/oj-concept-lab/activities/' . $item['id'], 'group_id' => 0,
        ], $items));
    }
}
