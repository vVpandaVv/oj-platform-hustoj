<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

/**
 * School facts, change log, school defaults with teacher forks, and shared
 * materials for one addon (API 1.14, docs/addon-api-1.14.md).
 *
 * The platform binds the gateway to the calling addon; the addon never names
 * an owner. School key 0 is the default school.
 *
 * Errors: malformed arguments throw \InvalidArgumentException; a platform
 * refusal (not a school admin, not a member, not the creator …) throws
 * AddonSchoolExceptionV1 with code `addon_access_denied` and a message that
 * may be shown to the user; an unavailable or failing runtime throws
 * AddonSchoolExceptionV1 with code `addon_runtime_unavailable`.
 */
interface AddonSchoolGatewayV1
{
    // School facts.

    /** @return list<int> school keys the person belongs to, never empty (0 = default school) */
    public function schoolKeysOf(int $userId): array;

    /** The school new things made by this person belong to. */
    public function homeSchoolKey(int $userId): int;

    /** May this person act on everything in the school (that school's admin, or a site operator)? */
    public function isSchoolAdmin(int $userId, int $schoolKey): bool;

    public function isSiteOperator(int $userId): bool;

    /** The school's display name, or '' for an unknown school. */
    public function schoolName(int $schoolKey): string;

    public function belongsTo(int $userId, int $schoolKey): bool;

    // Change log.

    /** Records a change of an addon site-policy setting; other site admins get a notice. */
    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void;

    /** Records a school-scoped change outside school defaults; the school's other admins get a notice. */
    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void;

    // School defaults and teacher forks.

    /** The school's common value, or `$builtIn` with revision 0 when never saved. */
    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): AddonSchoolDefaultV1;

    /** Where this teacher's value comes from: the school default or their own version. */
    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): AddonTeacherDefaultV1;

    /** School admins only; returns the new revision. Recorded and notified. */
    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int;

    /** Saves the actor's own version (members of the school); the school default stays. */
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void;

    /** The actor follows the school default again; their version is kept. */
    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void;

    /** The actor uses their kept version again. */
    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void;

    /**
     * School admins only: teachers using their own version.
     *
     * @return list<array{userId: int, baseRevision: int, changedKeys: list<string>, updatedAt: string}>
     */
    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array;

    /**
     * The `.ojp-fork-banner` status line for a teacher's settings screen; its
     * buttons post to the platform and come back to `$returnPath` (same site).
     * Empty when the person does not belong to the school.
     */
    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string;

    // Shared materials.

    /** Registers a new item (creator's home school unless given, default scope "school"); an existing item is returned unchanged. */
    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): AddonSharedItemV1;

    /** null = never registered: the addon applies its legacy rule. */
    public function sharedItem(string $itemType, int $itemId): ?AddonSharedItemV1;

    /** null when the item is not registered. */
    public function canViewShared(int $userId, string $itemType, int $itemId): ?bool;

    /** null when the item is not registered. Only the creator and co-editors edit. */
    public function canEditShared(int $userId, string $itemType, int $itemId): ?bool;

    /** @return list<int> registered item ids the person may open, newest first */
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array;

    /** The "공개 범위 · 편집 권한" panel; empty for an unregistered item. */
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string;

    /** Call when the addon deletes the item. */
    public function forgetShared(string $itemType, int $itemId): void;

    /** A school admin hands the item to another teacher of its school. */
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void;
}
