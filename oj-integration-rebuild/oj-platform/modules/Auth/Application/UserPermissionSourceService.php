<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use Closure;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RoleStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityDefinition;
use CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition;

/**
 * D-014 화면 3: the capabilities a person actually has, where each comes
 * from (every role that grants it, a school admin appointment) and where it
 * applies (their schools or the whole site). Read-only.
 */
final class UserPermissionSourceService
{
    public const SOURCE_SCHOOL_ADMIN = '학교 관리자 지정';
    private const SUPER_ADMIN = '최고 관리자';
    private const DIRECT = '개별 지정';
    private const OPERATOR_CAPABILITY = 'oj_manage_schools';
    private const CONSOLE_CAPABILITY = 'oj_access_console';

    /**
     * @param DefinitionRegistry<RoleDefinition> $builtInRoles
     * @param DefinitionRegistry<CapabilityDefinition> $capabilities
     * @param list<string> $schoolAdminCapabilities capabilities a school admin appointment implies
     * @param (Closure(string): bool)|null $featureEnabled platform feature key → on
     */
    public function __construct(
        private readonly CustomRoleService $roles,
        private readonly RoleStore $store,
        private readonly DefinitionRegistry $builtInRoles,
        private readonly DefinitionRegistry $capabilities,
        private readonly Authorization $permissions,
        private readonly SchoolScope $schools,
        private readonly SchoolService $schoolDirectory,
        private readonly array $schoolAdminCapabilities = SchoolAdminCapabilities::IMPLIED,
        private readonly ?Closure $featureEnabled = null
    ) {
    }

    /**
     * @return array{
     *   roles: list<string>,
     *   schools: list<array{name: string, role: string}>,
     *   operator: bool,
     *   groups: list<array{label: string, scope: string, off: bool, rows: list<array{label: string, sources: list<string>, scope: string, where: string, risk: string}>}>,
     *   addons: list<array{label: string, off: bool, rows: list<array{label: string, sources: list<string>, scope: string, where: string, partial: bool}>}>
     * }
     */
    public function describe(UserIdentity $user): array
    {
        $userId = $user->userId();
        $roleCapabilities = [];
        $roleLabels = [];
        foreach ($user->roles() as $roleKey) {
            $label = $this->roleLabel($roleKey);
            $roleLabels[] = $label;
            $roleCapabilities[$label] = array_fill_keys($this->store->capabilities($roleKey) ?? [], true);
        }
        $superAdmin = $this->permissions->isSuperAdmin($userId);
        $operator = $this->permissions->can($userId, self::OPERATOR_CAPABILITY);
        $adminKeys = $this->schools->adminSchoolKeysOf($userId);
        $memberNames = $this->schoolNames($this->schools->schoolKeysOf($userId));
        $adminNames = $this->schoolNames($adminKeys);
        $implied = $adminKeys !== [] ? array_fill_keys($this->schoolAdminCapabilities, true) : [];

        $groups = [];
        $base = [];
        foreach ([self::CONSOLE_CAPABILITY => CustomRoleService::SCOPE_SCHOOL, self::OPERATOR_CAPABILITY => CustomRoleService::SCOPE_SITE] as $key => $scope) {
            $definition = $this->capabilities->find($key);
            if ($definition instanceof CapabilityDefinition) {
                $base[] = ['definition' => $definition, 'scope' => $scope];
            }
        }
        $sections = [['key' => '', 'label' => '콘솔·사이트 운영', 'scope' => CustomRoleService::SCOPE_SITE, 'capabilities' => $base]];
        foreach ($this->roles->capabilityGroups() as $group) {
            $sections[] = $group;
        }
        foreach ($sections as $group) {
            $rows = [];
            foreach ($group['capabilities'] as $item) {
                $definition = $item['definition'];
                $key = $definition->key();
                $sources = [];
                foreach ($roleCapabilities as $label => $held) {
                    if (isset($held[$key])) {
                        $sources[] = $label;
                    }
                }
                $fromRoles = $sources !== [];
                $fromAppointment = isset($implied[$key]);
                if ($fromAppointment) {
                    $sources[] = self::SOURCE_SCHOOL_ADMIN . ' (' . implode(', ', $adminNames) . ')';
                }
                if ($superAdmin) {
                    $sources[] = self::SUPER_ADMIN;
                }
                if ($sources === [] && $this->permissions->can($userId, $key)) {
                    $sources[] = self::DIRECT;
                }
                if ($sources === []) {
                    continue;
                }
                $scope = $item['scope'];
                $rows[] = [
                    'label' => $definition->label(),
                    'sources' => $sources,
                    'scope' => $scope,
                    'where' => $this->where($scope, $operator, $fromRoles || $superAdmin || ! $fromAppointment ? $memberNames : $adminNames),
                    'risk' => $definition->risk(),
                ];
            }
            if ($rows !== []) {
                $groups[] = [
                    'label' => $group['label'],
                    'scope' => $group['scope'],
                    'off' => $group['key'] !== '' && $this->featureEnabled !== null && ! ($this->featureEnabled)($group['key']),
                    'rows' => $rows,
                ];
            }
        }

        $addons = [];
        $active = $this->roles->addonGroups();
        foreach ([...$active, ...$this->roles->inactiveAddonGroups()] as $index => $group) {
            $rows = $this->addonRows($group, $userId, $roleCapabilities, $operator, $memberNames);
            if ($rows !== []) {
                $addons[] = ['label' => $group->label(), 'off' => $index >= count($active), 'rows' => $rows];
            }
        }

        $schools = [];
        $memberships = $this->schoolDirectory->membershipsOf($userId);
        foreach ($memberships as $member) {
            $schools[] = [
                'name' => $this->schoolDirectory->find($member->schoolId())?->name() ?? '학교 #' . $member->schoolId(),
                'role' => $member->role() === SchoolRole::Admin ? '관리자' : $member->role()->label(),
            ];
        }
        if ($memberships === []) {
            $schools[] = ['name' => $this->schoolNames([SchoolScope::DEFAULT_SCHOOL])[0], 'role' => ''];
        }

        return [
            'roles' => array_values(array_unique($roleLabels)),
            'schools' => $schools,
            'operator' => $operator,
            'groups' => $groups,
            'addons' => $addons,
        ];
    }

    /**
     * @param array<string, array<string, true>> $roleCapabilities role label => capabilities
     * @param list<string> $memberNames
     * @return list<array{label: string, sources: list<string>, scope: string, where: string, partial: bool}>
     */
    private function addonRows(AddonPermissionGroup $group, int $userId, array $roleCapabilities, bool $operator, array $memberNames): array
    {
        $rows = [];
        foreach ([
            AddonPermissionGroup::PARTICIPATE => ['참여', CustomRoleService::SCOPE_SCHOOL],
            AddonPermissionGroup::OPERATE => ['운영', CustomRoleService::SCOPE_SCHOOL],
            AddonPermissionGroup::ADMIN => ['관리', CustomRoleService::SCOPE_SITE],
        ] as $level => [$label, $scope]) {
            $levelCapabilities = $group->capabilities($level);
            if ($levelCapabilities === []) {
                continue;
            }
            $held = 0;
            $sources = [];
            foreach ($levelCapabilities as $capability) {
                $fromRole = false;
                foreach ($roleCapabilities as $roleLabel => $capabilities) {
                    if (isset($capabilities[$capability])) {
                        $sources[$roleLabel] = true;
                        $fromRole = true;
                    }
                }
                // Addon capabilities are never implied by an appointment and
                // not bypassed by super admins (D-012); the rest is a single-user grant.
                if (! $fromRole && $this->permissions->can($userId, $capability)) {
                    $sources[self::DIRECT] = true;
                    $fromRole = true;
                }
                $held += $fromRole ? 1 : 0;
            }
            if ($held === 0) {
                continue;
            }
            $rows[] = [
                'label' => $label,
                'sources' => array_keys($sources),
                'scope' => $scope,
                'where' => $this->where($scope, $operator, $memberNames),
                'partial' => $held < count($levelCapabilities),
            ];
        }

        return $rows;
    }

    /** @param list<string> $schoolNames */
    private function where(string $scope, bool $operator, array $schoolNames): string
    {
        if ($scope !== CustomRoleService::SCOPE_SCHOOL) {
            return '사이트 전체';
        }

        return $operator ? '모든 학교 (사이트 운영자)' : implode(' · ', $schoolNames);
    }

    private function roleLabel(string $roleKey): string
    {
        $builtIn = $this->builtInRoles->find($roleKey);
        if ($builtIn instanceof RoleDefinition) {
            return $builtIn->label();
        }

        return match ($roleKey) {
            'administrator' => '관리자',
            'subscriber' => '학습자',
            default => $this->roles->customRoleLabels()[$roleKey] ?? $this->store->label($roleKey) ?? $roleKey,
        };
    }

    /**
     * @param list<int> $keys
     * @return list<string>
     */
    private function schoolNames(array $keys): array
    {
        $names = [];
        foreach ($keys as $key) {
            $names[] = $this->schoolDirectory->find($this->schools->storedIdOf($key) ?? 0)?->name()
                ?? ($key === SchoolScope::DEFAULT_SCHOOL ? '기본 학교' : '학교 #' . $key);
        }

        return array_values(array_unique($names));
    }
}
