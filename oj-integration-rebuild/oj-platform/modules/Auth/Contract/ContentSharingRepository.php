<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;

/** D-013 phase 5 storage: sharing scope, owner and co-editors of materials. */
interface ContentSharingRepository
{
    public function find(string $owner, string $itemType, int $itemId): ?ContentShare;

    public function save(ContentShare $share): void;

    public function delete(string $owner, string $itemType, int $itemId): void;

    /** @return list<int> */
    public function editors(string $owner, string $itemType, int $itemId): array;

    public function addEditor(string $owner, string $itemType, int $itemId, int $userId, int $grantedBy): void;

    public function removeEditor(string $owner, string $itemType, int $itemId, int $userId): void;

    /**
     * Item ids this person may open: their own, co-edited, site-shared, or
     * school-shared in one of their schools.
     *
     * @param list<int> $schoolKeys
     * @return list<int>
     */
    public function visibleItemIds(string $owner, string $itemType, int $userId, array $schoolKeys, int $limit, int $offset): array;

    /** @return list<ContentShare> items a person created in a school (for ownership transfer) */
    public function createdBy(int $userId, int $schoolKey, ?string $owner = null): array;
}
