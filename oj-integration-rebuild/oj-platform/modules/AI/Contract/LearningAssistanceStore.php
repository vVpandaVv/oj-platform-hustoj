<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Contract;

interface LearningAssistanceStore
{
    /** Callback receives the private user state by reference. Never hold the lock during AI/network work. */
    public function transact(int $userId, callable $work): mixed;
    public function erase(int $userId): void;
    public function exists(int $userId): bool;
    public function purgeExpired(int $limit = 100): void;
    /** Archive the current dialogue; a login binding avoids rotating on cookie refresh. */
    public function rotate(int $userId, string $reason, ?string $loginBinding = null): int;
    public function archives(int $userId): array;
    public function archived(int $userId, string $archiveId): ?array;
}
