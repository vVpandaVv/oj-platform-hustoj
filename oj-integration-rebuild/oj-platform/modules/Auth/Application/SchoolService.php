<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use DomainException;

/**
 * D-013 phase 1: schools and who belongs to them. Only site operators
 * (oj_manage_schools) create schools and appoint school admins.
 *
 * Rules: a person without a school row belongs to the default school; a
 * student belongs to exactly one school; a teacher or school admin may belong
 * to several schools, with a role per school.
 */
final class SchoolService
{
    public const CAPABILITY = 'oj_manage_schools';
    private const MAX_LOGINS = 500;

    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly WordPressUserGateway $users,
        private readonly Authorization $permissions
    ) {
    }

    /** @return list<School> the default school first (virtual until saved), then the others */
    public function list(): array
    {
        $saved = $this->schools->all();
        foreach ($saved as $school) {
            if ($school->isDefault()) {
                return $saved;
            }
        }

        return array_merge([School::virtualDefault()], $saved);
    }

    public function find(int $schoolId): ?School
    {
        if ($schoolId === 0) {
            return $this->schools->defaultSchool() ?? School::virtualDefault();
        }

        return $this->schools->find($schoolId);
    }

    /** @return array<int, array<string, int>> */
    public function memberCounts(): array
    {
        return $this->schools->memberCounts();
    }

    /** @return list<SchoolMember> */
    public function members(int $schoolId, int $limit = 200, int $offset = 0): array
    {
        $school = $this->find($schoolId);

        return $school === null || $school->id() === 0 ? [] : $this->schools->members($school->id(), $limit, $offset);
    }

    /**
     * D-014: the schools a person is assigned to, with their role there. No
     * rows means the default school.
     *
     * @return list<SchoolMember>
     */
    public function membershipsOf(int $userId): array
    {
        return $userId > 0 ? $this->schools->membershipsOf($userId) : [];
    }

    /** Creates (id 0 → a new school, or the default school's first save) or renames a school. */
    public function save(int $actorUserId, int $schoolId, string $name, string $status): int
    {
        $this->assertOperator($actorUserId);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 200) {
            throw new DomainException('학교 이름은 1자 이상 200자 이하로 입력하세요.');
        }
        $status = $status === 'closed' ? 'closed' : 'active';

        if ($schoolId === 0) {
            return $this->schools->create($name, false, $actorUserId);
        }
        if ($schoolId === -1) {
            // The virtual default school is saved for the first time.
            $default = $this->schools->defaultSchool();
            if ($default !== null) {
                $this->schools->update($default->id(), $name, 'active');

                return $default->id();
            }

            return $this->schools->create($name, true, $actorUserId);
        }

        $school = $this->schools->find($schoolId);
        if ($school === null) {
            throw new DomainException('학교를 찾지 못했습니다.');
        }
        if ($school->isDefault() && $status === 'closed') {
            throw new DomainException('기본 학교는 닫을 수 없습니다. 학교에 배정되지 않은 사용자가 모두 여기에 속합니다.');
        }
        $this->schools->update($school->id(), $name, $status);

        return $school->id();
    }

    /**
     * Puts the listed accounts into a school with one role. Moving a student
     * takes them out of every other school; teachers and admins keep their
     * other schools.
     *
     * @param list<string> $logins
     * @return array{assigned: int, missing: list<string>, user_ids: list<int>}
     */
    public function assign(int $actorUserId, int $schoolId, array $logins, SchoolRole $role): array
    {
        $this->assertOperator($actorUserId);
        $school = $this->requireSaved($schoolId);
        if (! $school->isActive()) {
            throw new DomainException('닫힌 학교에는 사용자를 배정할 수 없습니다.');
        }
        $logins = array_values(array_unique(array_filter(array_map('trim', $logins), static fn (string $l): bool => $l !== '')));
        if ($logins === []) {
            throw new DomainException('배정할 사용자 아이디를 한 줄에 하나씩 입력하세요.');
        }
        if (count($logins) > self::MAX_LOGINS) {
            throw new DomainException('한 번에 ' . self::MAX_LOGINS . '명까지 배정할 수 있습니다.');
        }

        $assigned = 0;
        $missing = [];
        $userIds = [];
        foreach ($logins as $login) {
            $user = $this->users->findByLogin($login);
            if ($user === null) {
                $missing[] = $login;
                continue;
            }
            $others = array_filter(
                $this->schools->membershipsOf($user->userId()),
                static fn (SchoolMember $member): bool => $member->schoolId() !== $school->id()
            );
            if ($role === SchoolRole::Student) {
                foreach ($others as $member) {
                    $this->schools->removeMember($member->schoolId(), $user->userId());
                }
            } else {
                foreach ($others as $member) {
                    if ($member->role() === SchoolRole::Student) {
                        throw new DomainException($login . ' 사용자는 다른 학교의 학생입니다. 학생은 한 학교에만 속하므로 먼저 학생 소속을 정리하세요.');
                    }
                }
            }
            $this->schools->setMember($school->id(), $user->userId(), $role, $actorUserId);
            $userIds[] = $user->userId();
            ++$assigned;
        }

        return ['assigned' => $assigned, 'missing' => $missing, 'user_ids' => $userIds];
    }

    /** @param list<int> $userIds */
    public function remove(int $actorUserId, int $schoolId, array $userIds): int
    {
        $this->assertOperator($actorUserId);
        $school = $this->requireSaved($schoolId);
        $removed = 0;
        foreach (array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)) as $userId) {
            $this->schools->removeMember($school->id(), $userId);
            ++$removed;
        }

        return $removed;
    }

    private function requireSaved(int $schoolId): School
    {
        $school = $schoolId === 0 ? $this->schools->defaultSchool() : $this->schools->find($schoolId);
        if ($school === null) {
            throw new DomainException($schoolId === 0
                ? '기본 학교 이름을 먼저 저장하세요. 저장하면 학교 관리자와 교사를 배정할 수 있습니다.'
                : '학교를 찾지 못했습니다.');
        }

        return $school;
    }

    private function assertOperator(int $actorUserId): void
    {
        if (! $this->permissions->can($actorUserId, self::CAPABILITY)) {
            throw new DomainException('학교는 사이트 운영자만 관리할 수 있습니다.');
        }
    }
}
