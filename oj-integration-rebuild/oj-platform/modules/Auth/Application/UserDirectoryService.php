<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ManagedUser;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserDirectory;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserProfileRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserSearchProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;

final class UserDirectoryService implements UserDirectory
{
    private const SCAN_CHUNK = 100;

    public function __construct(
        private readonly UserProfileRepository $profiles,
        private readonly WordPressUserGateway $users,
        private readonly UserSearchProvider $search,
        private readonly ?SchoolScope $schools = null
    ) {
    }

    /**
     * @return list<ManagedUser>
     */
    public function page(
        ?AccessStatus $status,
        int $limit = 50,
        int $offset = 0,
        string $keyword = ''
    ): array {
        $userIds = $this->resolveUserIds($keyword);
        if ($userIds === []) {
            return [];
        }

        return $this->managed($this->profiles->findFiltered($userIds, $status, $limit, $offset));
    }

    public function count(?AccessStatus $status, string $keyword = ''): int
    {
        $userIds = $this->resolveUserIds($keyword);
        if ($userIds === []) {
            return 0;
        }

        return $this->profiles->countFiltered($userIds, $status);
    }

    /**
     * D-013: the page a user manager sees — people who share a school with
     * the actor, or everyone for site operators.
     *
     * @return list<ManagedUser>
     */
    public function pageFor(
        int $actorUserId,
        ?AccessStatus $status,
        int $limit = 50,
        int $offset = 0,
        string $keyword = ''
    ): array {
        $schoolKeys = $this->scopeOf($actorUserId);
        if ($schoolKeys === null) {
            return $this->page($status, $limit, $offset, $keyword);
        }
        $userIds = $this->resolveUserIds($keyword);
        if ($userIds === []) {
            return [];
        }
        if ($this->profiles instanceof SchoolScopedUserProfileQuery) {
            return $this->managed($this->profiles->findFilteredInSchools(
                $userIds,
                $status,
                $schoolKeys,
                $limit,
                $offset
            ));
        }

        return $this->managed(array_slice(
            $this->scanReachable($actorUserId, $userIds, $status),
            max(0, $offset),
            max(1, $limit)
        ));
    }

    public function countFor(int $actorUserId, ?AccessStatus $status, string $keyword = ''): int
    {
        $schoolKeys = $this->scopeOf($actorUserId);
        if ($schoolKeys === null) {
            return $this->count($status, $keyword);
        }
        $userIds = $this->resolveUserIds($keyword);
        if ($userIds === []) {
            return 0;
        }
        if ($this->profiles instanceof SchoolScopedUserProfileQuery) {
            return $this->profiles->countFilteredInSchools($userIds, $status, $schoolKeys);
        }

        return count($this->scanReachable($actorUserId, $userIds, $status));
    }

    public function find(int $userId): ?ManagedUser
    {
        $profile = $this->profiles->find($userId);
        $identity = $this->users->findById($userId);
        if ($profile === null || $identity === null) {
            return null;
        }

        return new ManagedUser($identity, $profile);
    }

    /** D-013: the user as a user manager may see them; null when outside the actor's schools. */
    public function findFor(int $actorUserId, int $userId): ?ManagedUser
    {
        return $this->canReach($actorUserId, $userId) ? $this->find($userId) : null;
    }

    public function canReach(int $actorUserId, int $userId): bool
    {
        return $this->schools === null
            || UserSchoolReach::reaches($this->schools, $actorUserId, $userId);
    }

    /**
     * @return list<int>|null school keys to limit to; null for no limit
     */
    private function scopeOf(int $actorUserId): ?array
    {
        if ($this->schools === null) {
            return null;
        }

        return $actorUserId > 0 ? $this->schools->userManagementSchoolKeysOf($actorUserId) : [];
    }

    /**
     * Fallback for profile stores without a school filter: walks every page.
     *
     * @param list<int>|null $userIds
     * @return list<UserProfile>
     */
    private function scanReachable(int $actorUserId, ?array $userIds, ?AccessStatus $status): array
    {
        $reachable = [];
        for ($offset = 0; $offset < 1000 * self::SCAN_CHUNK; $offset += self::SCAN_CHUNK) {
            $chunk = $this->profiles->findFiltered($userIds, $status, self::SCAN_CHUNK, $offset);
            foreach ($chunk as $profile) {
                if ($this->canReach($actorUserId, $profile->userId())) {
                    $reachable[] = $profile;
                }
            }
            if (count($chunk) < self::SCAN_CHUNK) {
                break;
            }
        }

        return $reachable;
    }

    /**
     * @param list<UserProfile> $profiles
     * @return list<ManagedUser>
     */
    private function managed(array $profiles): array
    {
        $identities = [];
        foreach ($this->users->findMany(array_map(
            static fn ($profile): int => $profile->userId(),
            $profiles
        )) as $identity) {
            $identities[$identity->userId()] = $identity;
        }

        $managed = [];
        foreach ($profiles as $profile) {
            $identity = $identities[$profile->userId()] ?? null;
            if ($identity !== null) {
                $managed[] = new ManagedUser($identity, $profile);
            }
        }

        return $managed;
    }

    /**
     * @return list<int>|null null이면 id 제한 없음, 빈 배열이면 검색 결과 0건
     */
    private function resolveUserIds(string $keyword): ?array
    {
        $keyword = trim($keyword);

        return $keyword === '' ? null : $this->search->searchUserIds($keyword);
    }
}
