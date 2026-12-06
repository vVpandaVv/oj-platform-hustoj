<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Auth\Contract\ChangeLogRepository;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

final class WordPressChangeLogRepository implements ChangeLogRepository
{
    public function __construct(private readonly ApplicationDatabase $database)
    {
    }

    public function record(array $row): int
    {
        $columns = [
            'scope' => '%s', 'school_id' => '%d', 'source' => '%s', 'item_key' => '%s', 'item_label' => '%s',
            'before_value' => '%s', 'after_value' => '%s', 'is_sensitive' => '%d', 'actor_user_id' => '%d',
            'reverted_change_id' => '%d',
        ];
        $data = [];
        $formats = [];
        foreach ($columns as $column => $format) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $data[$column] = $row[$column];
                $formats[] = $format;
            }
        }

        return $this->database->insert('change_log', $data, $formats);
    }

    public function notify(int $changeId, array $recipientUserIds): void
    {
        foreach (array_unique(array_filter($recipientUserIds, static fn (int $id): bool => $id > 0)) as $userId) {
            $this->database->insert('admin_notifications', [
                'recipient_user_id' => $userId,
                'change_id' => $changeId,
            ], ['%d', '%d']);
        }
    }

    public function find(int $changeId): ?ChangeRecord
    {
        $row = $this->database->row('SELECT * FROM change_log WHERE id = %d LIMIT 1', [$changeId]);

        return $row === null ? null : ChangeRecord::fromRow($row);
    }

    public function recent(?array $schoolIds, int $limit, int $offset): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        if ($schoolIds === null) {
            $rows = $this->database->rows('SELECT * FROM change_log ORDER BY id DESC LIMIT %d OFFSET %d', [$limit, $offset]);
        } else {
            $conditions = ["scope = 'site'"];
            $values = [];
            $ids = array_values(array_filter($schoolIds, static fn (int $id): bool => $id > 0));
            if (in_array(0, $schoolIds, true)) {
                $conditions[] = "(scope = 'school' AND school_id IS NULL)";
            }
            if ($ids !== []) {
                $conditions[] = "(scope = 'school' AND school_id IN (" . implode(', ', array_fill(0, count($ids), '%d')) . '))';
                $values = $ids;
            }
            $rows = $this->database->rows(
                'SELECT * FROM change_log WHERE ' . implode(' OR ', $conditions) . ' ORDER BY id DESC LIMIT %d OFFSET %d',
                array_merge($values, [$limit, $offset])
            );
        }

        return array_map(static fn (array $row): ChangeRecord => ChangeRecord::fromRow($row), $rows);
    }

    public function inbox(int $userId, int $limit): array
    {
        $items = [];
        foreach ($this->database->rows(
            'SELECT c.*, n.read_at AS notice_read_at FROM admin_notifications n'
            . ' INNER JOIN change_log c ON c.id = n.change_id'
            . ' WHERE n.recipient_user_id = %d ORDER BY n.id DESC LIMIT %d',
            [$userId, max(1, min(100, $limit))]
        ) as $row) {
            $items[] = ['record' => ChangeRecord::fromRow($row), 'read' => $row['notice_read_at'] !== null];
        }

        return $items;
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->database->value(
            'SELECT COUNT(*) FROM admin_notifications WHERE recipient_user_id = %d AND read_at IS NULL',
            [$userId]
        );
    }

    public function markAllRead(int $userId): void
    {
        if ($this->unreadCount($userId) === 0) {
            return;
        }
        // The read time only marks "seen"; refreshing it on older notices is harmless.
        $this->database->update(
            'admin_notifications',
            ['read_at' => gmdate('Y-m-d H:i:s')],
            ['recipient_user_id' => $userId],
            ['%s'],
            ['%d']
        );
    }

    public function usersWithCapability(array $capabilities): array
    {
        if (! function_exists('get_users') || $capabilities === []) {
            return [];
        }
        $ids = get_users(['capability__in' => array_values($capabilities), 'fields' => 'ID', 'number' => 200]);

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }
}
