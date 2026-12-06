<?php
/**
 * D-013 shared-material rules for reading topics.
 *
 * @package ReadContentsLibrary\Content
 */

declare(strict_types=1);

namespace ReadContents\Library\Editor\Content;

use Closure;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1;
use Throwable;

/**
 * The editing unit is the topic (one reading book: topic → chapters →
 * sections → lessons). A topic is a shared material with item type "topic"
 * and the topic post ID; chapters, sections and lessons follow their topic.
 *
 * - Edit (content, status, move, archive, delete, import into it): the
 *   creator and co-editors only (canEditShared). The edit/publish
 *   capabilities are still required by the REST routes; they no longer
 *   grant editing other teachers' topics. Publishing still needs the
 *   publish capability on top.
 * - Read: published content within the topic's scope (나만/학교 내부/사이트 공개).
 *   Drafts are visible only to people who may edit the topic.
 * - Legacy topics (never registered): creator = post_author. Published →
 *   사이트 공개, unpublished → 나만 (author only). post_author 0 (unknown,
 *   e.g. migrated by a background job): the pre-1.14 rule stays — every
 *   edit-capability holder edits, published content is public.
 * - Platform before Addon API 1.14: every method keeps the old behaviour.
 */
final class TopicSharing
{
    public const ITEM_TYPE = 'topic';

    private static ?AddonRuntimeContextV1 $runtime = null;

    private readonly Closure $findNode;
    private readonly Closure $authorOf;
    private ?AddonSchoolGatewayV1 $schools;

    /** @var array<string, ?ContentNode> */
    private array $topics = [];

    /** @var array<string, bool> */
    private array $decisions = [];

    /**
     * @param callable(string): ?ContentNode $find_node
     * @param (callable(int): int)|null $author_of post_author lookup (tests inject it)
     */
    public function __construct(callable $find_node, ?AddonSchoolGatewayV1 $schools = null, bool $use_runtime = true, ?callable $author_of = null)
    {
        $this->findNode = Closure::fromCallable($find_node);
        $this->authorOf = Closure::fromCallable($author_of ?? static function (int $post_id): int {
            return function_exists('get_post_field') ? (int) get_post_field('post_author', $post_id) : 0;
        });
        $this->schools = $schools ?? ($use_runtime ? self::runtimeSchools() : null);
    }

    /** Called from the addon's onReady callback. */
    public static function connect(AddonRuntimeContextV1 $runtime): void
    {
        self::$runtime = $runtime;
    }

    /** Test seam. */
    public static function reset(): void
    {
        self::$runtime = null;
    }

    private static function runtimeSchools(): ?AddonSchoolGatewayV1
    {
        try {
            return self::$runtime instanceof AddonSchoolRuntimeContextV1 ? self::$runtime->schools() : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function available(): bool
    {
        return null !== $this->schools;
    }

    /** An unavailable modern gateway is not the legacy site-public policy. */
    public static function forWorkspace(callable $find): self
    {
        $schools = self::$runtime instanceof AddonSchoolRuntimeContextV1 ? self::$runtime->schools() : null;
        return new self($find, $schools, false);
    }

    public function topicOf(?ContentNode $node): ?ContentNode
    {
        if (! $node) {
            return null;
        }
        if (array_key_exists($node->id, $this->topics)) {
            return $this->topics[$node->id];
        }
        $cursor = $node;
        $seen = [];
        while ($cursor && ContentNodeType::TOPIC !== $cursor->type) {
            if (isset($seen[$cursor->id]) || ! $cursor->parentId) {
                $cursor = null;
                break;
            }
            $seen[$cursor->id] = true;
            $cursor = ($this->findNode)($cursor->parentId);
        }

        return $this->topics[$node->id] = $cursor;
    }

    /** May the user change this node (and its topic)? The capability is checked by the caller. */
    public function canEdit(int $user_id, ?ContentNode $node): bool
    {
        if (null === $this->schools) {
            return true;
        }
        $topic = $this->topicOf($node);
        if (! $topic) {
            // An orphan node has no topic to own it: keep the old rule.
            return true;
        }

        return $this->decisions['edit|' . $user_id . '|' . $topic->id] ??= $this->decideEdit($user_id, $topic);
    }

    /** Does the topic's scope reach this reader? Publication status is checked separately. */
    public function canRead(int $user_id, ?ContentNode $node): bool
    {
        if (null === $this->schools) {
            return true;
        }
        $topic = $this->topicOf($node);
        if (! $topic) {
            return true;
        }

        return $this->decisions['read|' . $user_id . '|' . $topic->id] ??= $this->decideRead($user_id, $topic);
    }

    public function register(int $creator_user_id, ?ContentNode $topic): void
    {
        $id = $this->itemId($topic);
        if (null === $this->schools || $creator_user_id <= 0 || $id <= 0 || ContentNodeType::TOPIC !== $topic?->type) {
            return;
        }
        try {
            $this->schools->registerShared($creator_user_id, self::ITEM_TYPE, $id);
        } catch (Throwable) {
            // The topic stays under the legacy rule (creator = post_author).
        }
    }

    public function forget(string $topic_id): void
    {
        $id = ctype_digit($topic_id) ? (int) $topic_id : 0;
        if (null === $this->schools || $id <= 0) {
            return;
        }
        try {
            $this->schools->forgetShared(self::ITEM_TYPE, $id);
        } catch (Throwable) {
            // Nothing else to clean up.
        }
    }

    /** "공개 범위 · 편집 권한" panel; '' for legacy topics or older platforms. */
    public function panelHtml(int $viewer_user_id, ?ContentNode $topic, string $return_path): string
    {
        $id = $this->itemId($topic);
        if (null === $this->schools || $viewer_user_id <= 0 || $id <= 0 || ContentNodeType::TOPIC !== $topic?->type) {
            return '';
        }
        try {
            return $this->schools->sharingPanelHtml($viewer_user_id, self::ITEM_TYPE, $id, $return_path);
        } catch (Throwable) {
            return '';
        }
    }

    private function decideEdit(int $user_id, ContentNode $topic): bool
    {
        if ($user_id <= 0) {
            return false;
        }
        try {
            $answer = $this->schools?->canEditShared($user_id, self::ITEM_TYPE, $this->itemId($topic));
        } catch (Throwable) {
            return false;
        }
        if (null !== $answer) {
            return $answer;
        }
        $author = ($this->authorOf)($this->itemId($topic));

        return $author > 0 ? $author === $user_id : true;
    }

    private function decideRead(int $user_id, ContentNode $topic): bool
    {
        try {
            $answer = $this->schools?->canViewShared($user_id, self::ITEM_TYPE, $this->itemId($topic));
        } catch (Throwable) {
            return false;
        }
        if (null !== $answer) {
            return $answer;
        }
        $author = ($this->authorOf)($this->itemId($topic));
        if ($author <= 0 || ContentStatus::PUBLISHED === $topic->status) {
            return true;
        }

        return $user_id > 0 && $author === $user_id;
    }

    private function itemId(?ContentNode $node): int
    {
        return $node && ctype_digit($node->id) ? (int) $node->id : 0;
    }
}
