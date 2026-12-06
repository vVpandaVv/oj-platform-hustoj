<?php
declare(strict_types=1);

namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonChatContextQueryV1, AddonChatContextV1};
use ReadContents\Library\Editor\Content\{ContentAccessPolicy, ContentNodeType, TopicSharing};
use ReadContents\Library\Editor\Storage\ContentRepository;

final class CatalogChat
{
    public static function marker(array $trees, bool $index): string
    {
        $ids = [];
        foreach ($trees as $tree) {
            foreach ($tree['chapters'] ?? [] as $chapter) {
                if (($chapter['chapter']['status'] ?? '') !== 'published') { continue; }
                foreach ($chapter['sections'] ?? [] as $section) {
                    if (($section['section']['status'] ?? '') !== 'published') { continue; }
                    foreach ($section['lessons'] ?? [] as $lesson) {
                        if (($lesson['status'] ?? '') !== 'published') { continue; }
                        $ids[] = (string)$lesson['id'];
                        if (count($ids) >= 12 || strlen(implode('.', $ids)) > 79) { break 4; }
                        // A visible, published leaf identifies each topic card in the index.
                        if ($index) { break 3; }
                    }
                }
            }
        }
        return self::selection($ids, $index);
    }

    public static function selection(array $candidates, bool $index): string
    {
        $ids = [];
        foreach ($candidates as $id) {
            $ids[] = $id;
            if (count($ids) >= 12 || strlen(implode('.', $ids)) > 79) break;
        }
        $selection = ['provider_key'=>'addon.readcontents_library.chat','page_key'=>'addon.readcontents_library.'.($index?'library':'topic_overview'),
            'resource_type'=>'catalog','resource_id'=>implode('.', $ids) ?: 'empty'];
        return '<span hidden data-ojp-chat-context="'.htmlspecialchars(json_encode($selection, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8').'"></span>';
    }

    public static function read(AddonChatContextQueryV1 $query, ContentRepository $store): ?AddonChatContextV1
    {
        $index = $query->pageKey() === 'addon.readcontents_library.library';
        if (!$index && $query->pageKey() !== 'addon.readcontents_library.topic_overview') { return null; }
        $ids = $query->resourceId();
        if ($ids !== 'empty' && !preg_match('/^[1-9][0-9]{0,18}(?:\.[1-9][0-9]{0,18}){0,11}$/D', $ids)) { return null; }
        $nodes = [];
        $find = static function(string $id) use ($store, &$nodes) { return $nodes[$id] ??= $store->getNode($id); };
        $policy = new ContentAccessPolicy($find);
        $sharing = new TopicSharing($find);
        $titles = [];
        foreach ($ids === 'empty' ? [] : explode('.', $ids) as $id) {
            $node = $find($id);
            if (!$policy->canReadLesson($node) || !$sharing->canRead($query->actorUserId(), $node)) { continue; }
            if ($index) {
                while ($node && $node->type !== ContentNodeType::TOPIC && $node->parentId) { $node = $find($node->parentId); }
                if (!$node || $node->type !== ContentNodeType::TOPIC) { continue; }
            }
            $titles[$node->id] = $node->title;
        }
        $text = implode("\n", $titles) ?: '이 목록에서 확인된 공개 제목이 없습니다.';
        return new AddonChatContextV1('catalog',$ids,$index?'읽기자료 주제 목록':'주제의 레슨 목록',hash('sha256',$text),
            [['label'=>'현재 목록의 공개 제목 (최대 12개)','kind'=>'text','content'=>$text]]);
    }
}
