<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Contests\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Contests\Domain\Contest;
use CodingPanda\OjPlatform\Modules\Contests\Domain\ContestSettings;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;

final class ContestStaffPolicy
{
    public function __construct(
        private readonly ContestPlatformRepository $contests,
        private readonly Authorization $permissions,
        private readonly ?SchoolScope $schools = null
    ) {
    }

    public function canCreate(int $userId): bool
    {
        return $this->permissions->can($userId, 'oj_create_contests');
    }

    public function canOpenConsole(
        int $userId,
        int $contestId,
        ContestSettings $settings
    ): bool {
        return $this->isOwnerOrGlobal($userId, $settings)
            || $this->role($contestId, $userId) !== null;
    }

    public function canConfigure(
        int $userId,
        int $contestId,
        ContestSettings $settings
    ): bool {
        return $this->isOwnerOrGlobal($userId, $settings)
            || $this->role($contestId, $userId) === 'manager';
    }

    public function canChangeManagers(
        int $userId,
        ContestSettings $settings
    ): bool {
        return $this->isOwnerOrGlobal($userId, $settings);
    }

    public function canManageParticipants(
        int $userId,
        int $contestId,
        Contest $contest,
        ContestSettings $settings,
        string $now
    ): bool {
        if ($this->canConfigure($userId, $contestId, $settings)) {
            return true;
        }

        return $this->role($contestId, $userId) === 'proctor'
            && $contest->stage($now) === 'running';
    }

    public function canViewReports(
        int $userId,
        int $contestId,
        Contest $contest,
        ContestSettings $settings,
        string $now
    ): bool {
        if ($this->canConfigure($userId, $contestId, $settings)) {
            return true;
        }
        $stage = $contest->stage($now);
        $role = $this->role($contestId, $userId);

        return ($role === 'proctor' && $stage === 'running')
            || ($role === 'reviewer' && $stage === 'ended');
    }

    public function canExport(
        int $userId,
        int $contestId,
        Contest $contest,
        ContestSettings $settings,
        string $now
    ): bool {
        if ($this->canConfigure($userId, $contestId, $settings)) {
            return true;
        }

        return $this->role($contestId, $userId) === 'reviewer'
            && $contest->stage($now) === 'ended';
    }

    public function canArchive(
        int $userId,
        ContestSettings $settings
    ): bool {
        return $this->isOwnerOrGlobal($userId, $settings);
    }

    public function isOwnerOrGlobal(
        int $userId,
        ContestSettings $settings
    ): bool {
        return $settings->ownerUserId() === $userId
            || $this->managesSchool($userId, $this->schoolKeyOf($settings));
    }

    public function role(int $contestId, int $userId): ?string
    {
        return $this->contests->managerRoles($contestId)[$userId] ?? null;
    }

    /** Manages contests of every school (site-wide). */
    public function isGlobalManager(int $userId): bool
    {
        if ($this->permissions->isSuperAdmin($userId)) {
            return true;
        }
        if ($this->schools === null) {
            return $this->permissions->can($userId, 'oj_manage_contests');
        }

        return $this->schools->isSiteOperator($userId);
    }

    /**
     * D-013: acts as a global contest manager inside this school — holders of
     * oj_manage_contests for their own schools, school admins for theirs.
     */
    public function managesSchool(int $userId, int $schoolKey): bool
    {
        if ($this->isGlobalManager($userId)) {
            return true;
        }
        if ($this->schools === null) {
            return false;
        }

        return $this->schools->administers($userId, $schoolKey)
            || (
                $this->permissions->can($userId, 'oj_manage_contests')
                && $this->schools->belongsTo($userId, $schoolKey)
            );
    }

    /**
     * School keys whose contests the person manages as a whole.
     *
     * @return list<int>|null null for every school
     */
    public function managedSchoolKeys(int $userId): ?array
    {
        if ($this->isGlobalManager($userId)) {
            return null;
        }
        if ($this->schools === null) {
            return [];
        }
        $keys = $this->schools->adminSchoolKeysOf($userId);
        if ($this->permissions->can($userId, 'oj_manage_contests')) {
            $keys = array_merge($keys, $this->schools->schoolKeysOf($userId));
        }

        return array_values(array_unique($keys));
    }

    public function schoolKeyOf(ContestSettings $settings): int
    {
        return $this->schools?->keyOf($settings->schoolId()) ?? SchoolScope::DEFAULT_SCHOOL;
    }

    /** Is the person part of the contest's school (public contests are school-wide)? */
    public function belongsToSchoolOf(int $userId, ContestSettings $settings): bool
    {
        return $this->schools === null
            || $this->schools->belongsTo($userId, $this->schoolKeyOf($settings));
    }
}
