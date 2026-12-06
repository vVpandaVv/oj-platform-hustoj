<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Auth\Domain\CustomRole;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use DomainException;

/**
 * D-014: the school page's "역할도 함께 부여". Assigning someone as 교사 or
 * 학교 관리자 can add an operator-made role in the same step (by default
 * the role made from the 교사 / 학교 운영 담당 template). The role is added
 * next to the person's other roles; leaving a school never removes roles,
 * because the person may belong to other schools. Students get no role.
 */
final class SchoolRoleGrantService
{
    /** School role → the template whose roles are offered first. */
    public const TEMPLATES = [
        'teacher' => 'teacher',
        'admin' => 'school_operator',
    ];
    private const ROLE_CAPABILITY = 'oj_manage_roles';

    public function __construct(
        private readonly CustomRoleService $roles,
        private readonly UserRoleService $assignments,
        private readonly WordPressUserGateway $users,
        private readonly Authorization $permissions,
        private readonly ?ChangeLogService $changes = null
    ) {
    }

    /** @return array<string, string> custom role key => label */
    public function roleChoices(): array
    {
        return $this->roles->customRoleLabels();
    }

    public function templateKeyFor(SchoolRole $role): ?string
    {
        return self::TEMPLATES[$role->value] ?? null;
    }

    public function templateLabelFor(SchoolRole $role): string
    {
        $key = $this->templateKeyFor($role);

        return $key === null ? '' : ($this->roles->templates()[$key]['label'] ?? $key);
    }

    /**
     * The role made from the school role's template; when several, the one
     * updated last. null when none exists (or for students).
     */
    public function defaultRoleFor(SchoolRole $role): ?string
    {
        $template = $this->templateKeyFor($role);
        if ($template === null) {
            return null;
        }
        $best = null;
        foreach ($this->roles->customRoles() as $custom) {
            if ($custom->template() !== $template) {
                continue;
            }
            if ($best === null || [$custom->updatedAt(), $custom->key()] > [$best->updatedAt(), $best->key()]) {
                $best = $custom;
            }
        }

        return $best?->key();
    }

    /**
     * Site operators grant with any school assignment. Anyone else only when
     * assigning teachers, holding 역할 배정 (oj_manage_roles) and passing the
     * school-scoped role assignment policy for each person.
     */
    public function canGrant(int $actorUserId, SchoolRole $role): bool
    {
        if ($role === SchoolRole::Student || $actorUserId < 1) {
            return false;
        }
        if ($this->roles->isOperator($actorUserId)) {
            return true;
        }

        return $role === SchoolRole::Teacher && $this->permissions->can($actorUserId, self::ROLE_CAPABILITY);
    }

    /** Checks the request before anyone is assigned, so a refusal changes nothing. */
    public function assertCanGrant(int $actorUserId, SchoolRole $role, string $roleKey): CustomRole
    {
        if ($role === SchoolRole::Student) {
            throw new DomainException('학생으로 배정할 때는 역할을 함께 주지 않습니다.');
        }
        if (! $this->canGrant($actorUserId, $role)) {
            throw new DomainException($role === SchoolRole::Admin
                ? '학교 관리자에게 역할을 함께 주는 일은 사이트 운영자만 할 수 있습니다.'
                : '역할을 함께 주려면 사이트 운영자이거나 역할 배정 권한이 있어야 합니다.');
        }
        $custom = $this->roles->find($roleKey);
        if ($custom === null) {
            throw new DomainException('함께 줄 역할을 다시 고르세요. 운영 역할만 줄 수 있습니다.');
        }

        return $custom;
    }

    /**
     * @param list<int> $userIds people just assigned to the school
     * @return array{granted: list<string>, already: list<string>, refused: list<string>} logins
     */
    public function grant(int $actorUserId, int $schoolKey, string $schoolName, SchoolRole $role, string $roleKey, array $userIds): array
    {
        $custom = $this->assertCanGrant($actorUserId, $role, $roleKey);
        $result = ['granted' => [], 'already' => [], 'refused' => []];
        foreach (array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0))) as $userId) {
            $login = $this->users->findById($userId)?->userLogin() ?? ('#' . $userId);
            try {
                $result[$this->assignments->addRole($actorUserId, $userId, $custom->key()) ? 'granted' : 'already'][] = $login;
            } catch (DomainException) {
                $result['refused'][] = $login;
            }
        }
        if ($result['granted'] !== []) {
            $this->changes?->recordSchool(
                $actorUserId,
                $schoolKey,
                CustomRoleService::CHANGE_SOURCE,
                'school-role:' . $custom->key(),
                $schoolName . ' ' . $role->label() . ' 배정과 함께 ' . $custom->label() . ' 역할 부여',
                null,
                ['역할' => $custom->label(), '부여한 사람' => $result['granted']]
            );
        }

        return $result;
    }
}
