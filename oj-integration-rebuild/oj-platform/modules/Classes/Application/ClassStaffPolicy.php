<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;

final class ClassStaffPolicy
{
    private const MANAGE_CAPABILITY = 'oj_manage_classes';

    public function __construct(
        private readonly ClassRepository $classes,
        private readonly Authorization $permissions,
        private readonly ?SchoolScope $schools = null
    ) {
    }

    public function canCreate(int $userId): bool
    {
        return $this->permissions->can($userId, 'oj_create_classes');
    }

    public function canManage(int $userId, LearningClass $class): bool
    {
        return $this->managesSchoolOf($userId, $class)
            || $class->ownerUserId() === $userId
            || $this->classes->isActiveInstructor($class->id(), $userId);
    }

    public function canChangeSettings(
        int $userId,
        LearningClass $class
    ): bool {
        return $this->managesSchoolOf($userId, $class)
            || $class->ownerUserId() === $userId;
    }

    public function canArchive(int $userId, LearningClass $class): bool
    {
        return $this->canChangeSettings($userId, $class);
    }

    /** Manages every class of every school (site operators). */
    public function isGlobalManager(int $userId): bool
    {
        return $this->managerSchoolKeys($userId) === null;
    }

    /**
     * D-013: school keys where the person manages every class; null means
     * every school (site operators). Holders of oj_manage_classes manage their
     * own schools, school admins the schools they administer. Without a school
     * scope the site has one school and the old site-wide rule applies.
     *
     * @return list<int>|null
     */
    public function managerSchoolKeys(int $userId): ?array
    {
        if ($this->schools === null) {
            return $this->permissions->isSuperAdmin($userId)
                || $this->permissions->can($userId, self::MANAGE_CAPABILITY)
                ? null
                : [];
        }
        if ($userId < 1) {
            return [];
        }
        if ($this->schools->isSiteOperator($userId)) {
            return null;
        }
        $keys = $this->schools->adminSchoolKeysOf($userId);
        if ($this->permissions->can($userId, self::MANAGE_CAPABILITY)) {
            $keys = array_merge($keys, $this->schools->schoolKeysOf($userId));
        }

        return array_values(array_unique($keys));
    }

    public function managesSchoolOf(int $userId, LearningClass $class): bool
    {
        $keys = $this->managerSchoolKeys($userId);

        return $keys === null || in_array($this->schoolKeyOf($class), $keys, true);
    }

    public function schoolKeyOf(LearningClass $class): int
    {
        return $this->schools?->keyOf($class->schoolId()) ?? SchoolScope::DEFAULT_SCHOOL;
    }

    public function schoolScope(): ?SchoolScope
    {
        return $this->schools;
    }
}
