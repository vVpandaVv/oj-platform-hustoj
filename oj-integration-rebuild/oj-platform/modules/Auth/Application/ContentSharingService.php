<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\ContentSharingRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;
use DomainException;

/**
 * D-013 phase 5: shared materials.
 *
 * - Only the creator and the co-editors the creator names may edit.
 * - Visibility is 나만 (creator + co-editors), 학교 내부 (the item's school)
 *   or 사이트 공개 (every school: open and copy, not edit). New items default
 *   to 학교 내부.
 * - Co-editors must belong to the item's school.
 * - A school admin (or site operator) may hand a teacher's items to another
 *   teacher of the school, e.g. when someone leaves; they do not edit content.
 *
 * Items are identified by an owner ("platform", "addon:<namespace>"), a type
 * and the owner's own id.
 */
final class ContentSharingService
{
    public function __construct(
        private readonly ContentSharingRepository $shares,
        private readonly SchoolScope $schools,
        private readonly ?ChangeLogService $changes = null
    ) {
    }

    /** Registers a new item: creator's home school (or the given school), default scope 학교 내부. */
    public function register(int $creatorUserId, string $owner, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): ContentShare
    {
        $existing = $this->shares->find($owner, $itemType, $itemId);
        if ($existing !== null) {
            return $existing;
        }
        $schoolKey ??= $this->schools->homeSchoolKey($creatorUserId);
        if (! $this->schools->belongsTo($creatorUserId, $schoolKey) && ! $this->schools->isSiteOperator($creatorUserId)) {
            throw new DomainException('소속 학교에만 자료를 만들 수 있습니다.');
        }
        $share = new ContentShare($owner, $itemType, $itemId, $schoolKey, $creatorUserId, $this->validScope($scope ?? ContentShare::SCHOOL));
        $this->shares->save($share);

        return $share;
    }

    public function find(string $owner, string $itemType, int $itemId): ?ContentShare
    {
        return $this->shares->find($owner, $itemType, $itemId);
    }

    public function forget(string $owner, string $itemType, int $itemId): void
    {
        $this->shares->delete($owner, $itemType, $itemId);
    }

    public function canView(int $userId, ContentShare $share): bool
    {
        return $this->canEdit($userId, $share)
            || $share->scope() === ContentShare::SITE
            || ($share->scope() === ContentShare::SCHOOL && $this->schools->belongsTo($userId, $share->schoolKey()))
            || $this->schools->administers($userId, $share->schoolKey());
    }

    public function canEdit(int $userId, ContentShare $share): bool
    {
        return $userId > 0 && (
            $share->creatorUserId() === $userId
            || in_array($userId, $this->shares->editors($share->owner(), $share->itemType(), $share->itemId()), true)
        );
    }

    public function isCreator(int $userId, ContentShare $share): bool
    {
        return $userId > 0 && $share->creatorUserId() === $userId;
    }

    /** @return list<int> */
    public function editors(ContentShare $share): array
    {
        return $this->shares->editors($share->owner(), $share->itemType(), $share->itemId());
    }

    /**
     * @return list<int> item ids the person may open (own, co-edited, site, their schools)
     */
    public function visibleItemIds(int $userId, string $owner, string $itemType, int $limit = 200, int $offset = 0): array
    {
        return $this->shares->visibleItemIds($owner, $itemType, $userId, $this->schools->schoolKeysOf($userId), $limit, $offset);
    }

    public function setScope(int $actorUserId, ContentShare $share, string $scope): ContentShare
    {
        $this->assertCreator($actorUserId, $share);
        $next = new ContentShare($share->owner(), $share->itemType(), $share->itemId(), $share->schoolKey(), $share->creatorUserId(), $this->validScope($scope));
        $this->shares->save($next);

        return $next;
    }

    public function addEditor(int $actorUserId, ContentShare $share, int $targetUserId): void
    {
        $this->assertCreator($actorUserId, $share);
        if ($targetUserId < 1 || $targetUserId === $share->creatorUserId()) {
            throw new DomainException('공동 편집자로 지정할 사람을 다시 고르세요.');
        }
        if (! $this->schools->belongsTo($targetUserId, $share->schoolKey())) {
            throw new DomainException('같은 학교 교사만 공동 편집자로 지정할 수 있습니다.');
        }
        $this->shares->addEditor($share->owner(), $share->itemType(), $share->itemId(), $targetUserId, $actorUserId);
    }

    public function removeEditor(int $actorUserId, ContentShare $share, int $targetUserId): void
    {
        $this->assertCreator($actorUserId, $share);
        $this->shares->removeEditor($share->owner(), $share->itemType(), $share->itemId(), $targetUserId);
    }

    /** A school admin hands one item to another teacher of the same school. */
    public function transfer(int $actorUserId, ContentShare $share, int $newCreatorUserId, string $label = '자료'): ContentShare
    {
        if (! $this->schools->administers($actorUserId, $share->schoolKey())) {
            throw new DomainException('자료 소유권은 그 학교의 학교 관리자만 넘길 수 있습니다.');
        }
        if ($newCreatorUserId < 1 || ! $this->schools->belongsTo($newCreatorUserId, $share->schoolKey())) {
            throw new DomainException('같은 학교 교사에게만 넘길 수 있습니다.');
        }
        $next = new ContentShare($share->owner(), $share->itemType(), $share->itemId(), $share->schoolKey(), $newCreatorUserId, $share->scope());
        $this->shares->save($next);
        $this->shares->removeEditor($share->owner(), $share->itemType(), $share->itemId(), $newCreatorUserId);
        $this->changes?->recordSchool(
            $actorUserId,
            $share->schoolKey(),
            $share->owner(),
            $share->itemType() . ':' . $share->itemId(),
            $label . ' 소유권',
            ['creator_user_id' => $share->creatorUserId()],
            ['creator_user_id' => $newCreatorUserId],
            [$share->creatorUserId(), $newCreatorUserId]
        );

        return $next;
    }

    /** Hands every item a teacher created in a school to another teacher; returns how many moved. */
    public function transferAll(int $actorUserId, int $schoolKey, int $fromUserId, int $toUserId): int
    {
        $moved = 0;
        foreach ($this->shares->createdBy($fromUserId, $schoolKey) as $share) {
            $this->transfer($actorUserId, $share, $toUserId);
            ++$moved;
        }

        return $moved;
    }

    private function assertCreator(int $actorUserId, ContentShare $share): void
    {
        if (! $this->isCreator($actorUserId, $share)) {
            throw new DomainException('공개 범위와 공동 편집자는 자료를 만든 사람만 바꿀 수 있습니다.');
        }
    }

    private function validScope(string $scope): string
    {
        if (! in_array($scope, ContentShare::SCOPES, true)) {
            throw new DomainException('공개 범위는 나만, 학교 내부, 사이트 공개 중에서 고르세요.');
        }

        return $scope;
    }
}
