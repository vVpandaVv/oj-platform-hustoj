<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Contract;

/**
 * D-013 phase 2: which schools a person belongs to, read by every module that
 * keeps per-school data (groups, classes, contests …).
 *
 * School keys: 0 is the default school (also stored as NULL in entity
 * columns); any other key is a schools.id. A person with no school row belongs
 * to the default school.
 */
interface SchoolScope
{
    public const DEFAULT_SCHOOL = 0;

    /** Site operators (oj_manage_schools) work across every school. */
    public function isSiteOperator(int $userId): bool;

    /** @return list<int> school keys the person belongs to, never empty */
    public function schoolKeysOf(int $userId): array;

    /** @return list<int> school keys where the person is a school admin */
    public function adminSchoolKeysOf(int $userId): array;

    public function belongsTo(int $userId, int $schoolKey): bool;

    /** May this person act on everything inside the school (site operator or that school's admin)? */
    public function administers(int $userId, int $schoolKey): bool;

    /**
     * Schools whose people this person may manage as a user manager: null for
     * site operators (everyone); school admins reach their admin schools;
     * holders of a user-management WordPress capability reach all their schools.
     *
     * @return list<int>|null
     */
    public function userManagementSchoolKeysOf(int $userId): ?array;

    /** Do the two people share at least one school? */
    public function shareSchool(int $userId, int $otherUserId): bool;

    /** The school new things created by this person belong to. */
    public function homeSchoolKey(int $userId): int;

    /** Normalises a stored school id (NULL, 0 or the default school's row id) to a school key. */
    public function keyOf(?int $storedSchoolId): int;

    /** Value to store for a school key: NULL for the default school. */
    public function storedIdOf(int $schoolKey): ?int;

    /**
     * Places a newly created account in a school as a student or teacher
     * (accounts made by a teacher or school admin belong to that school).
     * Nothing is stored for the default school. Never makes school admins.
     */
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void;
}
