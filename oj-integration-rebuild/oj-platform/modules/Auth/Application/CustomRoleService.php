<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CustomRoleCatalog;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CustomRoleMetadataStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RoleStore;
use CodingPanda\OjPlatform\Modules\Auth\Domain\CustomRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionCatalog;
use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonPermissionGroup;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\CapabilityDefinition;
use CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use DomainException;

/**
 * D-014 "역할은 직무, 권한은 기능": site operators make roles — a name, a short
 * description, chosen OJ capabilities and per addon 참여 plus a teacher level
 * (운영/관리). Each is a real WordPress role `ojr_*`. The built-in job roles
 * keep their meaning and never receive addon capabilities.
 */
final class CustomRoleService implements CustomRoleCatalog
{
    public const OPERATOR_CAPABILITY = 'oj_manage_schools';
    public const SCOPE_SCHOOL = 'school';
    public const SCOPE_SITE = 'site';
    public const CHANGE_SOURCE = '역할과 권한';

    private const CONSOLE_CAPABILITY = 'oj_access_console';
    private const ADDON_PREFIX = 'oj_addon_';
    private const ADDON_BRIDGE_OWNER = 'addon_bridge';
    private const MAX_LABEL = 60;
    private const MAX_DESCRIPTION = 200;

    /** @var array<string, mixed> */
    private readonly array $config;

    /**
     * @param DefinitionRegistry<RoleDefinition> $builtInRoles
     * @param DefinitionRegistry<CapabilityDefinition> $capabilities
     * @param array<string, mixed> $config config/role-templates.php
     */
    public function __construct(
        private readonly RoleStore $store,
        private readonly CustomRoleMetadataStore $metadata,
        private readonly DefinitionRegistry $builtInRoles,
        private readonly DefinitionRegistry $capabilities,
        private readonly AddonPermissionCatalog $addons,
        private readonly AddonCapabilityAssignmentGateway $addonAssignments,
        private readonly Authorization $permissions,
        private readonly Clock $clock,
        array $config,
        private readonly ?ChangeLogService $changes = null,
        private readonly ?AddonPermissionCatalog $inactiveAddons = null
    ) {
        $this->config = $config;
    }

    public function isOperator(int $userId): bool
    {
        return $userId > 0 && $this->permissions->can($userId, self::OPERATOR_CAPABILITY);
    }

    public function isBuiltIn(string $roleKey): bool
    {
        return $this->builtInRoles->find($roleKey) instanceof RoleDefinition;
    }

    /** @return list<CustomRole> */
    public function customRoles(): array
    {
        $roles = [];
        foreach ($this->store->roleKeys() as $key) {
            if (CustomRole::isCustomKey($key)) {
                $role = $this->find($key);
                if ($role !== null) {
                    $roles[] = $role;
                }
            }
        }
        usort($roles, static fn (CustomRole $a, CustomRole $b): int => [$a->label(), $a->key()] <=> [$b->label(), $b->key()]);

        return $roles;
    }

    public function customRoleLabels(): array
    {
        $labels = [];
        foreach ($this->customRoles() as $role) {
            $labels[$role->key()] = $role->label();
        }

        return $labels;
    }

    public function find(string $roleKey): ?CustomRole
    {
        if (! CustomRole::isCustomKey($roleKey)) {
            return null;
        }
        $capabilities = $this->store->capabilities($roleKey);
        if ($capabilities === null) {
            return null;
        }
        $selectable = $this->selectableKeys();
        $oj = array_values(array_filter($capabilities, static fn (string $c): bool => isset($selectable[$c])));
        $levels = [];
        foreach ($this->addonGroups() as $group) {
            $levels[$group->key()] = $this->levelsHeld($group, $capabilities);
        }
        $meta = $this->metadata->all()[$roleKey] ?? null;

        return new CustomRole(
            $roleKey,
            $this->store->label($roleKey) ?? $roleKey,
            (string) ($meta['description'] ?? ''),
            (string) ($meta['template'] ?? ''),
            $oj,
            $levels,
            $capabilities,
            (int) ($meta['updated_by'] ?? 0),
            (string) ($meta['updated_at'] ?? '')
        );
    }

    /** @return list<AddonPermissionGroup> */
    public function addonGroups(): array
    {
        return $this->addons->groups();
    }

    /**
     * Addons that are installed but turned off: their grants stay on roles
     * (turning the addon on again restores them) and the editor shows them
     * as 꺼짐.
     *
     * @return list<AddonPermissionGroup>
     */
    public function inactiveAddonGroups(): array
    {
        $active = [];
        foreach ($this->addonGroups() as $group) {
            $active[$group->key()] = true;
        }

        return array_values(array_filter(
            $this->inactiveAddons?->groups() ?? [],
            static fn (AddonPermissionGroup $group): bool => ! isset($active[$group->key()])
        ));
    }

    /**
     * Addon capabilities that belong to an installed addon, on or off. The
     * rest are grants of deleted or unknown addons.
     *
     * @return list<string>
     */
    public function registeredAddonCapabilities(): array
    {
        $capabilities = [];
        foreach ([...$this->addonGroups(), ...$this->inactiveAddonGroups()] as $group) {
            array_push($capabilities, ...$group->allCapabilities());
        }

        return array_values(array_unique($capabilities));
    }

    /**
     * Levels a capability list holds for one addon, as the addon screen reads them.
     *
     * @param list<string> $capabilities
     * @return array{participate: bool, teacher: string, partial: bool}
     */
    public function levelsHeld(AddonPermissionGroup $group, array $capabilities): array
    {
        $held = array_values(array_intersect($group->allCapabilities(), $capabilities));
        $participate = $this->holdsAll($held, $group->capabilities(AddonPermissionGroup::PARTICIPATE));
        $teacher = 'none';
        if ($this->holdsAll($held, $group->teacherCapabilities(AddonPermissionGroup::ADMIN)) && $group->has(AddonPermissionGroup::ADMIN)) {
            $teacher = AddonPermissionGroup::ADMIN;
        } elseif ($this->holdsAll($held, $group->capabilities(AddonPermissionGroup::OPERATE))) {
            $teacher = AddonPermissionGroup::OPERATE;
        }
        $expected = array_merge(
            $participate ? $group->capabilities(AddonPermissionGroup::PARTICIPATE) : [],
            $group->teacherCapabilities($teacher)
        );

        return ['participate' => $participate, 'teacher' => $teacher, 'partial' => array_diff($held, $expected) !== []];
    }

    /**
     * OJ capabilities a role may hold, grouped by feature with readable names
     * and where each applies.
     *
     * @return list<array{key: string, label: string, scope: string, capabilities: list<array{definition: CapabilityDefinition, scope: string}>}>
     */
    public function capabilityGroups(): array
    {
        $groupConfig = is_array($this->config['capability_groups'] ?? null) ? $this->config['capability_groups'] : [];
        $grouped = [];
        foreach ($this->selectableCapabilities() as $definition) {
            $grouped[$definition->featureKey()][] = ['definition' => $definition, 'scope' => $this->scopeOf($definition)];
        }
        $groups = [];
        foreach ($groupConfig as $feature => $info) {
            if (isset($grouped[$feature])) {
                $groups[] = [
                    'key' => (string) $feature,
                    'label' => (string) ($info['label'] ?? $feature),
                    'scope' => ($info['scope'] ?? '') === self::SCOPE_SCHOOL ? self::SCOPE_SCHOOL : self::SCOPE_SITE,
                    'capabilities' => $grouped[$feature],
                ];
                unset($grouped[$feature]);
            }
        }
        foreach ($grouped as $feature => $items) {
            $groups[] = ['key' => (string) $feature, 'label' => (string) $feature, 'scope' => self::SCOPE_SITE, 'capabilities' => $items];
        }

        return $groups;
    }

    public function scopeOf(CapabilityDefinition $definition): string
    {
        $overrides = is_array($this->config['capability_scopes'] ?? null) ? $this->config['capability_scopes'] : [];
        $groups = is_array($this->config['capability_groups'] ?? null) ? $this->config['capability_groups'] : [];
        $scope = $overrides[$definition->key()] ?? ($groups[$definition->featureKey()]['scope'] ?? self::SCOPE_SITE);

        return $scope === self::SCOPE_SCHOOL ? self::SCOPE_SCHOOL : self::SCOPE_SITE;
    }

    /** @return list<CapabilityDefinition> */
    public function selectableCapabilities(): array
    {
        $excluded = array_fill_keys(array_map('strval', (array) ($this->config['excluded_capabilities'] ?? [])), true);
        $excluded[self::OPERATOR_CAPABILITY] = true;
        $excluded[self::CONSOLE_CAPABILITY] = true;
        $list = [];
        foreach ($this->capabilities->all() as $definition) {
            if (
                $definition instanceof CapabilityDefinition
                && $definition->owner()->value() !== self::ADDON_BRIDGE_OWNER
                && ! str_starts_with($definition->key(), self::ADDON_PREFIX)
                && ! isset($excluded[$definition->key()])
            ) {
                $list[] = $definition;
            }
        }

        return $list;
    }

    /** @return array<string, array{label: string, description: string}> */
    public function templates(): array
    {
        $templates = [];
        foreach ((array) ($this->config['templates'] ?? []) as $key => $template) {
            if (is_array($template)) {
                $templates[(string) $key] = [
                    'label' => (string) ($template['label'] ?? $key),
                    'description' => (string) ($template['description'] ?? ''),
                ];
            }
        }

        return $templates;
    }

    /**
     * The editor's starting point for a template; nothing is stored.
     *
     * @return array{label: string, description: string, capabilities: list<string>, addons: array<string, array{participate: bool, teacher: string}>}|null
     */
    public function templateDraft(string $templateKey): ?array
    {
        $template = $this->config['templates'][$templateKey] ?? null;
        if (! is_array($template)) {
            return null;
        }
        $selectable = $this->selectableKeys();
        $capabilities = array_values(array_filter(
            array_map('strval', (array) ($template['capabilities'] ?? [])),
            static fn (string $c): bool => isset($selectable[$c])
        ));
        $level = (string) ($template['addon_teacher_level'] ?? 'none');
        $participate = (bool) ($template['addon_participate'] ?? false);
        $addons = [];
        foreach ($this->addonGroups() as $group) {
            $teacher = 'none';
            if ($level === AddonPermissionGroup::ADMIN && $group->has(AddonPermissionGroup::ADMIN)) {
                $teacher = AddonPermissionGroup::ADMIN;
            } elseif ($level !== 'none' && $group->has(AddonPermissionGroup::OPERATE)) {
                $teacher = AddonPermissionGroup::OPERATE;
            }
            $addons[$group->key()] = [
                'participate' => $participate && $group->has(AddonPermissionGroup::PARTICIPATE),
                'teacher' => $teacher,
            ];
        }

        return [
            'label' => (string) ($template['label'] ?? $templateKey),
            'description' => (string) ($template['description'] ?? ''),
            'capabilities' => array_values(array_unique($capabilities)),
            'addons' => $addons,
        ];
    }

    /**
     * Every WordPress capability a template's role would get.
     *
     * @return list<string>
     */
    public function templateCapabilities(string $templateKey): array
    {
        $draft = $this->templateDraft($templateKey);
        if ($draft === null) {
            return [];
        }
        [$participate, $teacher] = $this->splitLevels($draft['addons']);

        return $this->computeCapabilities($draft['capabilities'], $participate, $teacher);
    }

    /**
     * read + chosen OJ capabilities + addon capabilities of the chosen levels,
     * and console access when the role has any OJ capability or any 운영/관리
     * addon level.
     *
     * @param list<string> $ojCapabilities
     * @param array<string, mixed> $participate addon key => truthy
     * @param array<string, mixed> $teacher addon key => none|operate|admin
     * @return list<string>
     */
    public function computeCapabilities(array $ojCapabilities, array $participate, array $teacher): array
    {
        $selectable = $this->selectableKeys();
        $oj = [];
        foreach ($ojCapabilities as $capability) {
            $capability = (string) $capability;
            if ($capability === self::CONSOLE_CAPABILITY) {
                continue;
            }
            if ($capability === self::OPERATOR_CAPABILITY) {
                throw new DomainException('학교와 학교 관리자 관리(사이트 운영)는 역할에 넣을 수 없습니다. 사이트 운영자는 관리자 역할로 둡니다.');
            }
            if (! isset($selectable[$capability])) {
                throw new DomainException('역할에 넣을 수 없는 권한이 있습니다: ' . $capability);
            }
            $oj[$capability] = true;
        }
        $addonCapabilities = [];
        $console = $oj !== [];
        foreach ($this->addonGroups() as $group) {
            if (! empty($participate[$group->key()]) && $group->has(AddonPermissionGroup::PARTICIPATE)) {
                array_push($addonCapabilities, ...$group->capabilities(AddonPermissionGroup::PARTICIPATE));
            }
            $choice = is_string($teacher[$group->key()] ?? null) ? $teacher[$group->key()] : 'none';
            $teacherCapabilities = $group->teacherCapabilities($choice);
            if ($teacherCapabilities !== []) {
                $console = true;
                array_push($addonCapabilities, ...$teacherCapabilities);
            }
        }
        $ojKeys = array_keys($oj);
        sort($ojKeys, SORT_STRING);

        return array_values(array_unique(array_merge(
            ['read'],
            $console ? [self::CONSOLE_CAPABILITY] : [],
            $ojKeys,
            $addonCapabilities
        )));
    }

    /**
     * Creates ($roleKey === '') or changes a custom role. Returns its key.
     *
     * @param list<string> $ojCapabilities
     * @param array<string, mixed> $participate
     * @param array<string, mixed> $teacher
     */
    public function save(
        int $actorUserId,
        string $roleKey,
        string $label,
        string $description,
        array $ojCapabilities,
        array $participate,
        array $teacher,
        string $template = ''
    ): string {
        $this->assertOperator($actorUserId);
        $label = trim(preg_replace('/\s+/u', ' ', $label) ?? '');
        $description = trim(preg_replace('/\s+/u', ' ', $description) ?? '');
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL) {
            throw new DomainException('역할 이름은 1~' . self::MAX_LABEL . '자로 적어 주세요.');
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new DomainException('설명은 ' . self::MAX_DESCRIPTION . '자 이내로 적어 주세요.');
        }
        $existing = null;
        if ($roleKey !== '') {
            if ($this->isBuiltIn($roleKey) || in_array($roleKey, ['administrator', 'subscriber'], true)) {
                throw new DomainException('기본 업무 역할은 바꿀 수 없습니다. 필요한 권한을 담은 역할을 새로 만드세요.');
            }
            $existing = $this->find($roleKey);
            if ($existing === null) {
                throw new DomainException('고칠 역할을 찾지 못했습니다.');
            }
        }
        foreach ($this->customRoles() as $other) {
            if ($other->key() !== $roleKey && $other->label() === $label) {
                throw new DomainException('같은 이름의 역할이 이미 있습니다.');
            }
        }
        foreach ($this->builtInRoles->all() as $builtIn) {
            if ($builtIn instanceof RoleDefinition && $builtIn->label() === $label) {
                throw new DomainException('기본 업무 역할과 같은 이름은 쓸 수 없습니다.');
            }
        }
        $templates = (array) ($this->config['templates'] ?? []);
        $template = isset($templates[$template]) ? $template : '';

        $capabilities = $this->computeCapabilities($ojCapabilities, $participate, $teacher);
        // Keep capabilities of addons that are not loaded right now, so a
        // save while an addon is off does not silently drop its levels.
        if ($existing !== null) {
            $known = [];
            foreach ($this->addonGroups() as $group) {
                foreach ($group->allCapabilities() as $capability) {
                    $known[$capability] = true;
                }
            }
            foreach ($existing->capabilities() as $capability) {
                if (str_starts_with($capability, self::ADDON_PREFIX) && ! isset($known[$capability])) {
                    $capabilities[] = $capability;
                }
            }
            $capabilities = array_values(array_unique($capabilities));
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $meta = $existing !== null ? ($this->metadata->all()[$existing->key()] ?? null) : null;
        $key = $existing?->key() ?? $this->newKey($template);
        $this->store->put($key, $label, $capabilities);
        $this->metadata->save($key, [
            'description' => $description,
            'template' => $existing !== null ? (string) ($meta['template'] ?? '') : $template,
            'created_by' => (int) ($meta['created_by'] ?? $actorUserId),
            'created_at' => (string) ($meta['created_at'] ?? $now),
            'updated_by' => $actorUserId,
            'updated_at' => $now,
        ]);
        $this->record(
            $actorUserId,
            $key,
            $label . ($existing === null ? ' 역할 만들기' : ' 역할 고치기'),
            $existing === null ? null : ['이름' => $existing->label(), '설명' => $existing->description(), '권한' => $this->sorted($existing->capabilities())],
            ['이름' => $label, '설명' => $description, '권한' => $this->sorted($capabilities)]
        );

        return $key;
    }

    public function delete(int $actorUserId, string $roleKey): void
    {
        $this->assertOperator($actorUserId);
        $role = $this->find($roleKey);
        if ($role === null) {
            throw new DomainException($this->isBuiltIn($roleKey) ? '기본 업무 역할은 지울 수 없습니다.' : '지울 역할을 찾지 못했습니다.');
        }
        $holders = $this->store->countHolders($roleKey);
        if ($holders > 0) {
            throw new DomainException(sprintf(
                '이 역할을 가진 사람이 %d명 있어 지울 수 없습니다. 먼저 그 사람들의 역할을 바꾸세요.',
                $holders
            ));
        }
        $this->store->delete($roleKey);
        $this->metadata->delete($roleKey);
        $this->record(
            $actorUserId,
            $roleKey,
            $role->label() . ' 역할 지우기',
            ['이름' => $role->label(), '설명' => $role->description(), '권한' => $this->sorted($role->capabilities())],
            null
        );
    }

    /** @return array{count: int, ids: list<int>} */
    public function holders(string $roleKey, int $limit = 50): array
    {
        return [
            'count' => $this->store->countHolders($roleKey),
            'ids' => $this->store->holderIds($roleKey, $limit),
        ];
    }

    /**
     * Roles the addon permission picker offers: administrator (사이트 운영자),
     * subscriber (학생) and custom roles. Built-in job roles are locked.
     *
     * @return array<string, string>
     */
    public function addonPickerRoles(): array
    {
        return [
            'administrator' => '관리자 (사이트 운영자)',
            'subscriber' => '학습자 (학생)',
        ] + $this->customRoleLabels();
    }

    /**
     * Every role whose addon capabilities belong on a screen: the picker's
     * roles and the built-in job roles (their leftovers have their own notice).
     *
     * @return list<string>
     */
    public function managedRoleKeys(): array
    {
        $keys = array_keys($this->addonPickerRoles());
        foreach ($this->builtInRoles->all() as $role) {
            if ($role instanceof RoleDefinition) {
                $keys[] = $role->key();
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Saves one role's addon levels from the addon permission table.
     *
     * @param array<string, mixed> $participate
     * @param array<string, mixed> $teacher
     * @return string the role's label
     */
    public function saveAddonLevels(int $actorUserId, string $roleKey, array $participate, array $teacher): string
    {
        $this->assertOperator($actorUserId);
        if ($this->isBuiltIn($roleKey)) {
            throw new DomainException('기본 업무 역할에는 애드온 권한을 줄 수 없습니다. 필요한 권한을 담은 역할을 새로 만드세요.');
        }
        $picker = $this->addonPickerRoles();
        if (! isset($picker[$roleKey])) {
            throw new DomainException('권한을 저장할 역할을 다시 선택하세요.');
        }
        $custom = $this->find($roleKey);
        if ($custom !== null) {
            $this->save($actorUserId, $roleKey, $custom->label(), $custom->description(), $custom->ojCapabilities(), $participate, $teacher);

            return $custom->label();
        }

        $consoleRole = $roleKey !== 'subscriber';
        $before = [];
        $after = [];
        foreach ($this->addonGroups() as $group) {
            $wanted = ! empty($participate[$group->key()]) ? $group->capabilities(AddonPermissionGroup::PARTICIPATE) : [];
            $choice = $consoleRole && is_string($teacher[$group->key()] ?? null) ? $teacher[$group->key()] : 'none';
            $wanted = array_merge($wanted, $group->teacherCapabilities($choice));
            foreach ($group->allCapabilities() as $capability) {
                if (in_array($roleKey, $this->addonAssignments->rolesGrantedTo($capability), true)) {
                    $before[] = $capability;
                }
                if (in_array($capability, $wanted, true)) {
                    $this->addonAssignments->grantToRole($roleKey, $capability);
                    $after[] = $capability;
                } else {
                    $this->addonAssignments->revokeFromRole($roleKey, $capability);
                }
            }
        }
        $this->record($actorUserId, $roleKey, $picker[$roleKey] . ' 애드온 권한', ['권한' => $this->sorted($before)], ['권한' => $this->sorted($after)]);

        return $picker[$roleKey];
    }

    private function assertOperator(int $actorUserId): void
    {
        if (! $this->isOperator($actorUserId)) {
            throw new DomainException('역할 만들기·고치기와 애드온 권한 저장은 사이트 운영자만 할 수 있습니다.');
        }
    }

    private function newKey(string $template): string
    {
        $taken = array_fill_keys($this->store->roleKeys(), true);
        $base = CustomRole::KEY_PREFIX . ($template !== '' ? $template : 'role');
        if ($template !== '' && ! isset($taken[$base])) {
            return $base;
        }
        for ($n = $template !== '' ? 2 : 1; $n < 10000; ++$n) {
            if (! isset($taken[$base . '_' . $n])) {
                return $base . '_' . $n;
            }
        }

        throw new DomainException('새 역할 키를 만들지 못했습니다.');
    }

    /** @return array<string, true> */
    private function selectableKeys(): array
    {
        $keys = [];
        foreach ($this->selectableCapabilities() as $definition) {
            $keys[$definition->key()] = true;
        }

        return $keys;
    }

    /**
     * @param array<string, array{participate: bool, teacher: string}> $addons
     * @return array{0: array<string, bool>, 1: array<string, string>}
     */
    private function splitLevels(array $addons): array
    {
        $participate = [];
        $teacher = [];
        foreach ($addons as $key => $levels) {
            $participate[$key] = $levels['participate'];
            $teacher[$key] = $levels['teacher'];
        }

        return [$participate, $teacher];
    }

    /**
     * @param list<string> $held
     * @param list<string> $required
     */
    private function holdsAll(array $held, array $required): bool
    {
        return $required !== [] && array_diff($required, $held) === [];
    }

    /**
     * @param list<string> $capabilities
     * @return list<string>
     */
    private function sorted(array $capabilities): array
    {
        $capabilities = array_values(array_unique($capabilities));
        sort($capabilities, SORT_STRING);

        return $capabilities;
    }

    private function record(int $actorUserId, string $roleKey, string $label, mixed $before, mixed $after): void
    {
        $this->changes?->recordSite($actorUserId, self::CHANGE_SOURCE, 'role:' . $roleKey, $label, $before, $after);
    }
}
