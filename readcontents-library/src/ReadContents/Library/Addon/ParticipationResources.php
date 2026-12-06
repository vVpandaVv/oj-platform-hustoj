<?php
declare(strict_types=1);
namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use ReadContents\Library\Editor\Storage\ContentRepository;
use DomainException;

/** Published reader subtrees remain resources of an authorized parent participation. */
final class ParticipationResources
{
    private static ?AddonRuntimeContextV1 $runtime = null;

    public static function connect(AddonRuntimeContextV1 $runtime): void
    {
        if ($runtime->snapshot()->status() === 'accepted') self::$runtime = $runtime;
    }

    public static function query(int $actor, array $resource, string $operation, array $payload = []): array
    {
        if ($actor < 1 || $actor !== get_current_user_id() || ($resource['source'] ?? 'readcontents-library') !== 'readcontents-library') {
            throw new DomainException('읽기자료 참여 계정을 확인하세요.', 403);
        }
        if ($operation === 'choices') {
            $query = $payload['query'] ?? [];
            if (!is_array($query) || (isset($query['limit']) && !is_int($query['limit']))) throw new DomainException('읽기자료 선택 범위를 확인하세요.', 400);
            $cursor = $query['cursor'] ?? '';
            if (!is_string($cursor) || ($cursor !== '' && !preg_match('/^(0|[1-9][0-9]{0,6})$/D', $cursor))) throw new DomainException('자료 목록의 다음 위치를 확인하세요.', 400);
            $offset = (int)$cursor; $limit = max(1, min(100, (int)($query['limit'] ?? 20)));
            $rows = WorkspaceProvider::query(['actor_id'=>$actor, 'teacher'=>true, 'scope'=>'choices', 'offset'=>$offset, 'limit'=>$limit]);
            $items = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !preg_match('/^rc:(topic|chapter|section|lesson):([1-9][0-9]*)$/D', $row['ref'] ?? '', $match)) continue;
                if (isset($resource['kind']) && $resource['kind'] !== $match[1]) continue;
                $items[] = self::resolve($actor, ['kind'=>$match[1], 'id'=>$match[2]])['item'];
            }
            return ['authorized'=>true, 'items'=>$items, 'nextCursor'=>count($rows)===$limit ? (string)($offset+count($rows)) : ''];
        }
        if (!in_array($operation, ['resolve','open','request'], true)) throw new DomainException('읽기자료 동작을 확인하세요.', 400);
        $resolved = self::resolve($actor, $resource); $item = $resolved['item'];
        if (($operation !== 'resolve' || isset($resource['revision']))
            && (!is_string($resource['revision'] ?? null) || !hash_equals($item['revision'], $resource['revision']))) {
            throw new DomainException('읽기자료의 공개 판이 바뀌었습니다. 평가에서 선택한 자료를 다시 확인하세요.', 409);
        }
        $operations = $resource['operations'] ?? ['view'];
        if ($operations !== ['view']) throw new DomainException('선택한 읽기자료의 열람만 허용됩니다.', 403);
        $answer = ['authorized'=>true, 'resource'=>array_intersect_key($item, array_flip(['source','kind','id','revision','operations'])), 'title'=>$item['title'], 'url'=>$item['url']];
        if ($operation === 'request') {
            if (!is_array($payload['request'] ?? [])) throw new DomainException('읽기자료 요청을 확인하세요.', 400);
            $answer += ['requestAllowed'=>self::request($payload['request'] ?? [], $resolved), 'operation'=>'view'];
        }
        return $answer;
    }

    private static function resolve(int $actor, array $resource): array
    {
        $kind = $resource['kind'] ?? ''; $id = $resource['id'] ?? '';
        if (!in_array($kind, ['topic','chapter','section','lesson'], true) || !is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            throw new DomainException('발행된 교재·장·절·레슨을 선택하세요.', 400);
        }
        $ref = 'rc:'.$kind.':'.$id;
        $rows = WorkspaceProvider::query(['actor_id'=>$actor, 'teacher'=>false, 'scope'=>'resolve', 'ref'=>$ref]);
        if (count($rows) !== 1 || $rows[0]['ref'] !== $ref) throw new DomainException('현재 계정으로 열 수 있는 발행 자료가 아닙니다.', 403);
        $repository = new ContentRepository(); $node = $repository->publishedNode($id);
        if (!$node || $node->type->value !== $kind) throw new DomainException('발행된 자료를 다시 확인하세요.', 403);
        $ancestors = []; $topic = $node;
        for ($depth=0; $topic->parentId !== null && $depth<4; ++$depth) {
            $topic = $repository->publishedNode($topic->parentId);
            if (!$topic) throw new DomainException('상위 교재가 현재 공개되어 있지 않습니다.', 403);
            $ancestors[] = $topic->toArray();
        }
        if ($topic->type->value !== 'topic' || $topic->parentId !== null) throw new DomainException('발행 교재 경로를 확인하세요.', 403);
        $tree = $repository->buildTopicTree($topic->id, true);
        $nodes = [$topic->id=>$topic->toArray()]; $parent = [];
        foreach ($tree['chapters'] as $chapter) {
            $c = $chapter['chapter']; $nodes[$c['id']]=$c; $parent[$c['id']]=$topic->id;
            foreach ($chapter['sections'] as $section) {
                $s=$section['section']; $nodes[$s['id']]=$s; $parent[$s['id']]=$c['id'];
                foreach ($section['lessons'] as $lesson) { $nodes[$lesson['id']]=$lesson; $parent[$lesson['id']]=$s['id']; }
            }
        }
        $selected = []; $documents = [];
        foreach ($nodes as $nodeId=>$data) {
            $cursor = (string)$nodeId;
            for ($depth=0; $depth<4 && $cursor !== $id && isset($parent[$cursor]); ++$depth) $cursor = $parent[$cursor];
            if ($cursor !== $id) continue;
            $selected[(string)$nodeId]=$data;
            if ($data['type'] === 'lesson') $documents[(string)$nodeId]=$repository->getLessonDocument((string)$nodeId)->toArray();
        }
        if (!isset($selected[$id])) throw new DomainException('선택한 자료가 발행 경로에 없습니다.', 403);
        $revision = hash('sha256', json_encode([$ancestors,$selected,$documents], JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $item = ['source'=>'readcontents-library','kind'=>$kind,'id'=>$id,'revision'=>$revision,'operations'=>['view'],
            'title'=>$rows[0]['title'],'url'=>$rows[0]['url']];
        return ['item'=>$item,'topic'=>$topic,'selected'=>$selected];
    }

    private static function request(array $request, array $resolved): bool
    {
        if (($request['kind'] ?? '') !== 'route' || !in_array(strtoupper((string)($request['method'] ?? '')), ['GET','HEAD'], true)) return false;
        $selected = $resolved['selected']; $query = $request['query'] ?? []; $params = $request['parameters'] ?? [];
        if (($request['key'] ?? '') === 'addon.readcontents_library.topic') {
            $id = $query['lesson_id'] ?? null;
            return is_string($id) && isset($selected[$id]) && $selected[$id]['type'] === 'lesson'
                && ($params['topic_id'] ?? null) === $selected[$id]['slug'];
        }
        if (($request['key'] ?? '') !== 'addon.readcontents_library.topic_overview'
            || ($params['topic_slug'] ?? null) !== $resolved['topic']->slug
            || ($query['topic_id'] ?? null) !== $resolved['topic']->id) return false;
        if (!isset($query['unit_id'])) return $resolved['item']['kind'] === 'topic';
        $id=$query['unit_id'];
        return is_string($id) && isset($selected[$id]) && in_array($selected[$id]['type'], ['chapter','section'], true);
    }

    public static function collector(int $actor): string
    {
        $gateway = self::$runtime && method_exists(self::$runtime, 'participation') ? self::$runtime->participation() : null;
        if (!$gateway) return '';
        $state=$gateway->state($actor); $participation=$state['participation'] ?? null;
        if (!is_array($participation) || ($participation['status'] ?? '') !== 'active') return '';
        $assets=$gateway->assets();
        $e=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $json=json_encode(['participation'=>$participation,'api'=>$assets['api'],'nonce'=>$assets['nonce']],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS);
        return '<link rel="stylesheet" href="'.$e($assets['style']).'"><script type="application/json" data-ojp-participation-collector>'.$json.'</script><script defer src="'.$e($assets['script']).'"></script>';
    }
}
