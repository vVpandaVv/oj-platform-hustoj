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
     * The workspace opens the topic's permission panel on demand. Keep only
     * the server-side read-only notice here, including on older platforms.
     */
    private static function sharingHtml(int $actor, string $topicId, string &$notice): string
    {
        if ('' === $topicId) {
            return '';
        }
        try {
            $repository = new ContentRepository();
            $sharing = new TopicSharing(static fn (string $id): ?ContentNode => $repository->getNode($id));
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
                    . esc_html('읽기 전용 자료입니다. 작성자 또는 편집 권한을 받은 교사만 수정할 수 있습니다.')
                    . '</p></div>';
                return '';
            }

            return '';
        } catch (\Throwable) {
            return '';
        }
    }
}
