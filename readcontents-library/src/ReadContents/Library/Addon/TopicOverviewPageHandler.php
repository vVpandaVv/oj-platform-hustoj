<?php

declare(strict_types=1);

namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use ReadContents\Library\Editor\Content\ContentNode;
use ReadContents\Library\Editor\Content\ContentNodeType;
use ReadContents\Library\Editor\Content\ContentStatus;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\PublicSite\TopicOverviewRenderer;
use ReadContents\Library\Editor\Storage\ContentRepository;

final class TopicOverviewPageHandler implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $slug = sanitize_title((string) ($request->parameters()['topic_slug'] ?? ''));
        $repository = new ContentRepository();
        $query = $request->query();
        $specific = array_key_exists('topic_id', $query);
        $target = $specific && is_string($query['topic_id']) && preg_match('/^[1-9][0-9]{0,17}$/D', $query['topic_id'])
            ? $repository->publishedNode($query['topic_id']) : null;
        $candidates = $specific ? ($target && $target->slug === $slug ? [$target] : []) : $repository->getNodesBySlug($slug);
        $topics = array_values(array_filter($candidates,
            static fn (ContentNode $node): bool => ContentNodeType::TOPIC === $node->type && ContentStatus::PUBLISHED === $node->status
        ));
        try {
            $sharing = $specific ? TopicSharing::forWorkspace([$repository, 'publishedNode']) : new TopicSharing([$repository, 'getNode']);
        } catch (\Throwable) { return PageResponse::reader('자료를 찾을 수 없습니다', '', 404); }
        $topics = array_values(array_filter($topics, static fn (ContentNode $node): bool => $sharing->canRead($request->actorUserId(), $node)));
        $topic = count($topics) === 1 ? $topics[0] : null;

        if (! $topic || ContentNodeType::TOPIC !== $topic->type || ContentStatus::PUBLISHED !== $topic->status) {
            return PageResponse::reader(
                '주제를 찾을 수 없습니다',
                '<div class="rcis-library">'
                    . PageResponse::emptyState(
                        '주제를 찾을 수 없습니다',
                        '주소가 바뀌었거나 아직 공개되지 않은 주제입니다.',
                        PageResponse::libraryUrl(),
                        '읽기자료 목록으로 돌아가기'
                    )
                    . '</div>',
                404
            );
        }

        $tree = $repository->buildTopicTree($topic->id, $specific || array_key_exists('unit_id', $query));
        if (array_key_exists('unit_id', $query)) {
            $id = $query['unit_id'];
            $selected = [];
            foreach ($tree['chapters'] ?? [] as $chapter) {
                if (($chapter['chapter']['status'] ?? '') !== 'published') continue;
                if ($chapter['chapter']['id'] === $id) { $selected[] = $chapter; break; }
                foreach ($chapter['sections'] as $section) {
                    if ($section['section']['id'] !== $id || $section['section']['status'] !== 'published') continue;
                    $chapter['sections'] = [$section];
                    $selected[] = $chapter;
                    break 2;
                }
            }
            if (!$selected) return PageResponse::reader('자료를 찾을 수 없습니다', '', 404);
            $tree['chapters'] = $selected;
        }

        try { $collector = ParticipationResources::collector($request->actorUserId()); }
        catch (\DomainException $error) { return PageResponse::reader('평가 자료 연결 확인', '<p role="status">'.esc_html($error->getMessage()).'</p>', 503); }
        return PageResponse::reader(
            $topic->title,
            CatalogChat::marker([$tree], false) . (new TopicOverviewRenderer())->render($tree) . $collector
        );
    }
}
