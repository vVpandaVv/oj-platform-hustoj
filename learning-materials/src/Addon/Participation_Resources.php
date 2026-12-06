<?php
declare(strict_types=1);

namespace LearningMaterials\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use LearningMaterials\Materials\{Material, Material_Access, Material_Repository};
use LearningMaterials\Support\Capabilities;
use DomainException;

/** Authorized materials are resources of an existing assessment, never new assessment attempts. */
final class Participation_Resources {
    private static ?AddonRuntimeContextV1 $runtime = null;

    public static function connect(AddonRuntimeContextV1 $runtime): void {
        if ($runtime->snapshot()->status() === 'accepted') self::$runtime = $runtime;
    }

    private static function gateway(): ?object {
        return self::$runtime && method_exists(self::$runtime, 'participation') ? self::$runtime->participation() : null;
    }

    public static function query(int $actor, array $resource, string $operation, array $payload = []): array {
        if ($actor < 1 || $actor !== get_current_user_id() || !Capabilities::can_view()
            || (($resource['source'] ?? 'learning-materials') !== 'learning-materials')
            || (($resource['kind'] ?? 'material') !== 'material')) {
            throw new DomainException('학습자료 열람 권한을 확인하세요.', 403);
        }
        $repository = new Material_Repository();
        $access = new Material_Access();
        if ($operation === 'choices') {
            if (!current_user_can('oj_access_console')) throw new DomainException('교사 자료 선택 화면을 이용하세요.', 403);
            $query = $payload['query'] ?? [];
            if (!is_array($query) || (isset($query['limit']) && !is_int($query['limit']))) throw new DomainException('자료 선택 범위를 확인하세요.', 400);
            $cursor = $query['cursor'] ?? '';
            if (!is_string($cursor) || ($cursor !== '' && !preg_match('/^[1-9][0-9]{0,17}$/D', $cursor))) throw new DomainException('자료 목록의 다음 위치를 확인하세요.', 400);
            $after = $cursor === '' ? 0 : (int)$cursor;
            $limit = max(1, min(100, (int)($query['limit'] ?? 20)));
            $items = []; $scanned = 0;
            do {
                $batch = $repository->workspace_page($after, 64, time());
                $ids = array_map(static fn(Material $material): int => $material->id, $batch);
                foreach ($repository->selected_rows($ids) as [$material, $groups]) {
                    $after = $material->id; ++$scanned;
                    if ($material->is_available() && $access->can_view($actor, $groups, $material)) $items[] = self::descriptor($material, $groups);
                    if (count($items) === $limit || $scanned >= 4096) return ['authorized'=>true, 'items'=>$items, 'nextCursor'=>(string)$after];
                }
                if ($ids) $after = max($after, max($ids));
            } while (count($batch) === 64);
            return ['authorized'=>true, 'items'=>$items, 'nextCursor'=>''];
        }
        if (!in_array($operation, ['resolve','request','open'], true) || !is_string($resource['id'] ?? null)
            || !preg_match('/^[1-9][0-9]{0,17}$/D', $resource['id'])) throw new DomainException('학습자료 식별자를 확인하세요.', 400);
        $material = $repository->find((int)$resource['id']);
        $groups = $material ? $repository->group_ids_for($material->id) : [];
        if (!$material || !$material->is_available() || !$access->can_view($actor, $groups, $material)) throw new DomainException('현재 열 수 있는 학습자료가 아닙니다.', 403);
        $item = self::descriptor($material, $groups);
        if (($operation !== 'resolve' || isset($resource['revision']))
            && (!is_string($resource['revision'] ?? null) || !hash_equals($item['revision'], $resource['revision']))) {
            throw new DomainException('학습자료의 공개 판이나 공유 범위가 바뀌었습니다. 평가에서 자료를 다시 확인하세요.', 409);
        }
        $operations = $resource['operations'] ?? $item['operations'];
        if (!is_array($operations) || !array_is_list($operations) || !$operations
            || array_filter($operations, static fn($value): bool => !is_string($value)) || array_diff($operations, $item['operations'])) {
            throw new DomainException('이 자료에서 허용한 동작을 확인하세요.', 403);
        }
        $item['operations'] = array_values(array_unique($operations));
        $answer = ['authorized'=>true, 'resource'=>array_intersect_key($item, array_flip(['source','kind','id','revision','operations'])), 'title'=>$item['title'], 'url'=>$item['url']];
        if ($operation === 'request') {
            $request = $payload['request'] ?? [];
            if (!is_array($request)) throw new DomainException('자료 요청을 확인하세요.', 400);
            $allowed = self::request_operation($request, $material);
            if ($allowed !== null && !in_array($allowed, $operations, true)) $allowed = null;
            $answer += ['requestAllowed'=>$allowed !== null, 'operation'=>$allowed ?? 'view'];
        }
        return $answer;
    }

    private static function descriptor(Material $material, array $groups): array {
        sort($groups, SORT_STRING);
        $revision = hash('sha256', json_encode([$material, $groups], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return ['source'=>'learning-materials', 'kind'=>'material', 'id'=>(string)$material->id, 'revision'=>$revision,
            'operations'=>$material->is_google_link() ? ['view'] : ['view','download'], 'title'=>$material->title,
            'url'=>'/oj-addons/learning-materials/'.$material->id];
    }

    private static function request_operation(array $request, Material $material): ?string {
        if (!in_array(strtoupper((string)($request['method'] ?? '')), ['GET','HEAD'], true)) return null;
        if (($request['kind'] ?? '') === 'route' && ($request['key'] ?? '') === 'addon.learning_materials.show'
            && (string)($request['parameters']['material_id'] ?? '') === (string)$material->id) return 'view';
        if (!in_array($request['kind'] ?? '', ['action','wp'], true)) return null;
        $action = $request['query']['action'] ?? $request['parameters']['action'] ?? $request['key'] ?? '';
        $id = $request['query']['material_id'] ?? $request['parameters']['material_id'] ?? null;
        if ((string)$id !== (string)$material->id) return null;
        if ($action === 'learning_materials_view') return 'view';
        return $action === 'learning_materials_download' && !$material->is_google_link() ? 'download' : null;
    }

    public static function collector(int $actor): string {
        $gateway = self::gateway();
        if (!$gateway) return '';
        $state = $gateway->state($actor);
        $participation = $state['participation'] ?? null;
        if (!is_array($participation) || ($participation['status'] ?? '') !== 'active') return '';
        $assets = $gateway->assets();
        $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $json = json_encode(['participation'=>$participation, 'api'=>$assets['api'], 'nonce'=>$assets['nonce']],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS);
        return '<link rel="stylesheet" href="'.$escape($assets['style']).'">'
            .'<script type="application/json" data-ojp-participation-collector>'.$json.'</script>'
            .'<script defer src="'.$escape($assets['script']).'"></script>';
    }
}
