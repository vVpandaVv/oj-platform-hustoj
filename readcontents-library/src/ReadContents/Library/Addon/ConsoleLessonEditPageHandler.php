<?php

declare(strict_types=1);

namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use ReadContents\Library\Editor\Content\ContentNode;
use ReadContents\Library\Editor\Content\ContentNodeType;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\Storage\ContentRepository;

final class ConsoleLessonEditPageHandler implements AddonPageHandlerV1
{
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $topicId = (string) ($request->parameters()['topic_id'] ?? '');

        $notice = '';
        $panel = self::sharingHtml($request->actorUserId(), $topicId, $notice);
        return ConsoleEditorPage::response('읽기자료 편집', $panel, $notice);
    }

    /**
     * D-013: the topic's sharing panel above the editor (registered topics),
     * or a read-only notice when the viewer is not its creator/co-editor. The
     * REST routes enforce the same rule; the editor bundle is unchanged.
     */
    private static function sharingHtml(int $actor, string $topicId, string &$notice): string
    {
        if ('' === $topicId) {
            return '';
        }
        try {
            $repository = new ContentRepository();
            $sharing = new TopicSharing(static fn (string $id): ?ContentNode => $repository->getNode($id));
            if (! $sharing->available()) {
                return '';
            }
            $topic = ctype_digit($topicId) ? $repository->getNode($topicId) : null;
            if (! $topic) {
                $matches = array_values(array_filter(
                    $repository->getNodesBySlug(sanitize_title($topicId)),
                    static fn (ContentNode $node): bool => ContentNodeType::TOPIC === $node->type
                ));
                $topic = count($matches) === 1 ? $matches[0] : null;
            }
            if (! $topic || ContentNodeType::TOPIC !== $topic->type) {
                return '';
            }
            if (! $sharing->canEdit($actor, $topic)) {
                $notice = '<div class="ojp-notice ojp-notice--info" role="status"><p>'
                    . esc_html('다른 교사가 만든 읽기자료입니다. 만든 교사와 공동 편집자만 고칠 수 있어 저장은 거부됩니다.')
                    . '</p></div>';
                return '';
            }

            return $sharing->panelHtml($actor, $topic, AddonRoutes::consoleEditPath($topic->id));
        } catch (\Throwable) {
            return '';
        }
    }
}
