<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Auth\Contract\ContentSharingRepository;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

final class WordPressContentSharingRepository implements ContentSharingRepository
{
    public function __construct(private readonly ApplicationDatabase $database)
    {
    }

    public function find(string $owner, string $itemType, int $itemId): ?ContentShare
    {
        $row = $this->database->row(
            'SELECT * FROM content_shares WHERE owner = %s AND item_type = %s AND item_id = %d LIMIT 1',
            [$owner, $itemType, $itemId]
        );

        return $row === null ? null : ContentShare::fromRow($row);
    }

    public function save(ContentShare $share): void
    {
        $where = ['owner' => $share->owner(), 'item_type' => $share->itemType(), 'item_id' => $share->itemId()];
        $data = [
            'school_key' => $share->schoolKey(),
            'creator_user_id' => $share->creatorUserId(),
            'share_scope' => $share->scope(),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        $updated = $this->database->update('content_shares', $data, $where, ['%d', '%d', '%s', '%s'], ['%s', '%s', '%d']);
        if ($updated === 0 && $this->find($share->owner(), $share->itemType(), $share->itemId()) === null) {
            $this->database->insert('content_shares', $where + $data, ['%s', '%s', '%d', '%d', '%d', '%s', '%s']);
        }
    }

    public function delete(string $owner, string $itemType, int $itemId): void
    {
        $where = ['owner' => $owner, 'item_type' => $itemType, 'item_id' => $itemId];
        $this->database->delete('content_editors', $where, ['%s', '%s', '%d']);
        $this->database->delete('content_shares', $where, ['%s', '%s', '%d']);
    }

    public function editors(string $owner, string $itemType, int $itemId): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['user_id'],
            $this->database->rows(
                'SELECT user_id FROM content_editors WHERE owner = %s AND item_type = %s AND item_id = %d ORDER BY id ASC',
                [$owner, $itemType, $itemId]
            )
        );
    }

    public function addEditor(string $owner, string $itemType, int $itemId, int $userId, int $grantedBy): void
    {
        if (in_array($userId, $this->editors($owner, $itemType, $itemId), true)) {
            return;
        }
        $this->database->insert('content_editors', [
            'owner' => $owner,
            'item_type' => $itemType,
            'item_id' => $itemId,
            'user_id' => $userId,
            'granted_by_user_id' => $grantedBy,
        ], ['%s', '%s', '%d', '%d', '%d']);
    }

    public function removeEditor(string $owner, string $itemType, int $itemId, int $userId): void
    {
        $this->database->delete('content_editors', [
            'owner' => $owner, 'item_type' => $itemType, 'item_id' => $itemId, 'user_id' => $userId,
        ], ['%s', '%s', '%d', '%d']);
    }

    public function visibleItemIds(string $owner, string $itemType, int $userId, array $schoolKeys, int $limit, int $offset): array
    {
        $keys = array_values(array_unique(array_map('intval', $schoolKeys)));
        $schoolCondition = $keys === [] ? '0 = 1'
            : "(s.share_scope = 'school' AND s.school_key IN (" . implode(', ', array_fill(0, count($keys), '%d')) . '))';
        $rows = $this->database->rows(
            'SELECT DISTINCT s.item_id FROM content_shares s'
            . ' LEFT JOIN content_editors e ON e.owner = s.owner AND e.item_type = s.item_type AND e.item_id = s.item_id AND e.user_id = %d'
            . ' WHERE s.owner = %s AND s.item_type = %s'
            . " AND (s.creator_user_id = %d OR e.id IS NOT NULL OR s.share_scope = 'site' OR " . $schoolCondition . ')'
            . ' ORDER BY s.item_id DESC LIMIT %d OFFSET %d',
            array_merge([$userId, $owner, $itemType, $userId], $keys, [max(1, min(500, $limit)), max(0, $offset)])
        );

        return array_map(static fn (array $row): int => (int) $row['item_id'], $rows);
    }

    public function createdBy(int $userId, int $schoolKey, ?string $owner = null): array
    {
        $rows = $owner === null
            ? $this->database->rows('SELECT * FROM content_shares WHERE creator_user_id = %d AND school_key = %d ORDER BY id ASC', [$userId, $schoolKey])
            : $this->database->rows('SELECT * FROM content_shares WHERE creator_user_id = %d AND school_key = %d AND owner = %s ORDER BY id ASC', [$userId, $schoolKey, $owner]);

        return array_map(static fn (array $row): ContentShare => ContentShare::fromRow($row), $rows);
    }
}
