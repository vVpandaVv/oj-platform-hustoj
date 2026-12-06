<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;

/** D-013 phase 3 storage: the change log and admins' notices about it. */
interface ChangeLogRepository
{
    /** @param array<string, mixed> $row columns of change_log without id/created_at */
    public function record(array $row): int;

    /** @param list<int> $recipientUserIds */
    public function notify(int $changeId, array $recipientUserIds): void;

    public function find(int $changeId): ?ChangeRecord;

    /**
     * @param list<int>|null $schoolIds null = every scope; otherwise site changes plus these schools (0 = default school, stored as NULL)
     * @return list<ChangeRecord>
     */
    public function recent(?array $schoolIds, int $limit, int $offset): array;

    /** @return list<array{record: ChangeRecord, read: bool}> newest first */
    public function inbox(int $userId, int $limit): array;

    public function unreadCount(int $userId): int;

    public function markAllRead(int $userId): void;

    /** @return list<int> users holding any of these WordPress capabilities */
    public function usersWithCapability(array $capabilities): array;
}
