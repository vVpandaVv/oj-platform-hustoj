<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityChecker;

/** D-013 phase 2: school membership answers, cached per request. */
final class SchoolScopeService implements SchoolScope
{
    private ?int $defaultRowId = null;
    private bool $defaultLoaded = false;
    /** @var array<int, array{all: list<int>, admin: list<int>, home: int}> */
    private array $cache = [];

    /** WordPress capabilities that make someone a user manager in all of their schools. */
    public const USER_MANAGEMENT_CAPABILITIES = [
        'oj_manage_users',
        'oj_create_users',
        'oj_edit_users',
        'oj_deactivate_users',
        'oj_approve_user_registrations',
        'oj_manage_roles',
    ];

    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly Authorization $permissions,
        private readonly ?CapabilityChecker $native = null
    ) {
    }

    public function userManagementSchoolKeysOf(int $userId): ?array
    {
        if ($this->isSiteOperator($userId)) {
            return null;
        }
        $keys = $this->adminSchoolKeysOf($userId);
        foreach (self::USER_MANAGEMENT_CAPABILITIES as $capability) {
            if ($this->native?->userCan($userId, $capability) === true) {
                $keys = array_merge($keys, $this->schoolKeysOf($userId));
                break;
            }
        }

        return array_values(array_unique($keys));
    }

    public function isSiteOperator(int $userId): bool
    {
        return $userId > 0 && $this->permissions->can($userId, SchoolService::CAPABILITY);
    }

    public function schoolKeysOf(int $userId): array
    {
        return $this->load($userId)['all'];
    }

    public function adminSchoolKeysOf(int $userId): array
    {
        return $this->load($userId)['admin'];
    }

    public function belongsTo(int $userId, int $schoolKey): bool
    {
        return in_array($schoolKey, $this->schoolKeysOf($userId), true);
    }

    public function administers(int $userId, int $schoolKey): bool
    {
        return $this->isSiteOperator($userId) || in_array($schoolKey, $this->adminSchoolKeysOf($userId), true);
    }

    public function shareSchool(int $userId, int $otherUserId): bool
    {
        return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== [];
    }

    public function homeSchoolKey(int $userId): int
    {
        return $this->load($userId)['home'];
    }

    public function keyOf(?int $storedSchoolId): int
    {
        if ($storedSchoolId === null || $storedSchoolId <= 0) {
            return self::DEFAULT_SCHOOL;
        }

        return $storedSchoolId === $this->defaultRowId() ? self::DEFAULT_SCHOOL : $storedSchoolId;
    }

    public function storedIdOf(int $schoolKey): ?int
    {
        return $schoolKey === self::DEFAULT_SCHOOL ? null : $schoolKey;
    }

    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void
    {
        if ($userId < 1 || $schoolKey === self::DEFAULT_SCHOOL || $this->schools->membershipsOf($userId) !== []) {
            return;
        }
        $school = $this->schools->find($schoolKey);
        if ($school === null || ! $school->isActive()) {
            return;
        }
        $this->schools->setMember($schoolKey, $userId, $asTeacher ? SchoolRole::Teacher : SchoolRole::Student, $actorUserId);
        unset($this->cache[$userId]);
    }

    /** @return array{all: list<int>, admin: list<int>, home: int} */
    private function load(int $userId): array
    {
        if (isset($this->cache[$userId])) {
            return $this->cache[$userId];
        }
        $all = [];
        $admin = [];
        $home = null;
        foreach ($userId > 0 ? $this->schools->membershipsOf($userId) : [] as $member) {
            $key = $this->keyOf($member->schoolId());
            $all[] = $key;
            if ($member->role() === SchoolRole::Admin) {
                $admin[] = $key;
            }
            // New things belong to the person's first school (memberships come ordered by school).
            $home ??= $key;
        }
        if ($all === []) {
            $all = [self::DEFAULT_SCHOOL];
        }

        return $this->cache[$userId] = [
            'all' => array_values(array_unique($all)),
            'admin' => array_values(array_unique($admin)),
            'home' => $admin[0] ?? $home ?? self::DEFAULT_SCHOOL,
        ];
    }

    private function defaultRowId(): ?int
    {
        if (! $this->defaultLoaded) {
            $this->defaultLoaded = true;
            $this->defaultRowId = $this->schools->defaultSchool()?->id();
        }

        return $this->defaultRowId;
    }
}
