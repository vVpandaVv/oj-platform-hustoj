<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Problems\Contract\MaterialSharing;
use CodingPanda\OjPlatform\Modules\Problems\Domain\SharedMaterial;

/**
 * D-013 phase 5: problem books and quiz bank questions are shared materials
 * (owner "platform"). Only the creator and the co-editors the creator names
 * edit them; others open and copy them within the sharing scope.
 *
 * Items made before phase 5 have no share row. They are not backfilled: their
 * scope is derived (published → 사이트 공개, unpublished → 나만, creator =
 * created_by_user_id) and the row is written the first time the creator
 * edits the item or opens its sharing panel.
 */
final class PlatformContentShares
{
    public const PROBLEM_BOOK = 'problem_book';
    public const QUIZ_BANK_QUESTION = 'quiz_bank_question';

    public function __construct(private readonly MaterialSharing $sharing)
    {
    }

    /** The stored share, or the derived one for a legacy item (not saved). */
    public function shareOf(string $itemType, int $itemId, int $creatorUserId, string $legacyScope): SharedMaterial
    {
        return $this->sharing->find($itemType, $itemId)
            ?? new SharedMaterial($itemType, $itemId, 0, $creatorUserId, $legacyScope, false);
    }

    /** Writes the derived share of a legacy item so its creator can change scope and co-editors. */
    public function ensure(string $itemType, int $itemId, int $creatorUserId, string $legacyScope): SharedMaterial
    {
        return $this->sharing->find($itemType, $itemId)
            ?? $this->sharing->register($creatorUserId, $itemType, $itemId, $legacyScope);
    }

    /** New items: creator's home school, 학교 내부. */
    public function register(int $creatorUserId, string $itemType, int $itemId): SharedMaterial
    {
        return $this->sharing->register($creatorUserId, $itemType, $itemId);
    }

    public function forget(string $itemType, int $itemId): void
    {
        $this->sharing->forget($itemType, $itemId);
    }

    public function canView(int $userId, SharedMaterial $share): bool
    {
        if ($userId < 1) {
            return $share->scope() === SharedMaterial::SITE;
        }

        return $this->sharing->canView($userId, $share);
    }

    public function canEdit(int $userId, SharedMaterial $share): bool
    {
        return $this->sharing->canEdit($userId, $share);
    }

    public function isCreator(int $userId, SharedMaterial $share): bool
    {
        return $userId > 0 && $share->creatorUserId() === $userId;
    }

    /** @return array{member:list<int>, managed:list<int>}|null */
    public function schoolFilter(int $userId): ?array
    {
        return $this->sharing->schoolFilter($userId);
    }

    public function renderPanel(SharedMaterial $share, int $viewerUserId, string $returnPath): string
    {
        return $this->sharing->renderPanel($share, $viewerUserId, $returnPath);
    }
}
