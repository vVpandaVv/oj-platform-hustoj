<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\SharedMaterial;

/**
 * D-013 phase 5 port to the platform's content sharing (scope, creator,
 * co-editors) for problem books and quiz bank questions. Items are owned by
 * "platform"; the kernel adapts it to the account module's sharing service.
 */
interface MaterialSharing
{
    public function find(string $itemType, int $itemId): ?SharedMaterial;

    /** New items: creator's home school; scope 학교 내부 unless given (legacy items pass their derived scope). */
    public function register(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null): SharedMaterial;

    public function forget(string $itemType, int $itemId): void;

    public function canView(int $userId, SharedMaterial $material): bool;

    public function canEdit(int $userId, SharedMaterial $material): bool;

    /**
     * School keys for SQL list filters; null when the person sees every
     * school's items (site operator).
     *
     * @return array{member:list<int>, managed:list<int>}|null
     */
    public function schoolFilter(int $userId): ?array;

    /** The "공개 범위 · 편집 권한" panel for the item's edit screen. */
    public function renderPanel(SharedMaterial $material, int $viewerUserId, string $returnPath): string;
}
