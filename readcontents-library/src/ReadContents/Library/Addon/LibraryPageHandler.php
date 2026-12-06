<?php

declare(strict_types=1);

namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use ReadContents\Library\Editor\Content\ContentStatus;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\PublicSite\ContentTreeRenderer;
use ReadContents\Library\Editor\Storage\ContentRepository;

final class LibraryPageHandler implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $repository = new ContentRepository();
        $sharing = new TopicSharing(static fn (string $id) => $repository->getNode($id));
        $actor = $request->actorUserId();
        // D-013: only topics whose sharing scope reaches the reader.
        $topics = [];
        foreach ($repository->catalogNodes(['type' => 'topic', 'status' => ContentStatus::PUBLISHED->value]) as $topic) {
            if ($sharing->canRead($actor, $topic)) $topics[] = $topic;
        }
        $cards = $repository->catalogCards($topics);

        return PageResponse::reader(
            '읽기자료',
            CatalogChat::selection(array_column($cards, 'first'), true) . (new ContentTreeRenderer())->render($cards)
        );
    }
}
