<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CustomRoleMetadataStore;
use CodingPanda\OjPlatform\Modules\Auth\Contract\RoleStore;
use CodingPanda\OjPlatform\Modules\Permission\Contract\RoleDefinition;

/**
 * D-014: the 17 built-in job roles hold exactly their defined OJ
 * capabilities. Addon capabilities (`oj_addon_*`, owned by the platform's
 * addon bridge) left on them from D-012 are removed — but never silently
 * from someone who still relies on them: a role with holders is kept until a
 * site operator presses 정리 after giving those people a proper role.
 * Custom roles, administrator and subscriber are never touched here.
 */
final class BuiltInRoleAddonCleanup
{
    public const MIGRATION_FLAG = 'builtin_role_addon_cleanup_2_7_0';
    private const ADDON_PREFIX = 'oj_addon_';

    /**
     * @param DefinitionRegistry<RoleDefinition> $builtInRoles
     */
    public function __construct(
        private readonly RoleStore $store,
        private readonly DefinitionRegistry $builtInRoles,
        private readonly CustomRoleMetadataStore $flags,
        private readonly ?ChangeLogService $changes = null
    ) {
    }

    /**
     * Built-in roles that still carry addon capabilities.
     *
     * @return list<array{role: string, label: string, capabilities: list<string>, holders: int}>
     */
    public function leftovers(): array
    {
        $found = [];
        foreach ($this->builtInRoles->all() as $definition) {
            if (! $definition instanceof RoleDefinition) {
                continue;
            }
            $addon = $this->addonCapabilitiesOf($definition->key());
            if ($addon === []) {
                continue;
            }
            $found[] = [
                'role' => $definition->key(),
                'label' => $definition->label(),
                'capabilities' => $addon,
                'holders' => $this->store->countHolders($definition->key()),
            ];
        }

        return $found;
    }

    /**
     * Removes addon capabilities from built-in roles. With $onlyUnheld a role
     * that someone holds is left as it is.
     *
     * @return array{stripped: list<string>, kept: list<string>}
     */
    public function strip(int $actorUserId, bool $onlyUnheld): array
    {
        $stripped = [];
        $kept = [];
        foreach ($this->leftovers() as $leftover) {
            if ($onlyUnheld && $leftover['holders'] > 0) {
                $kept[] = $leftover['role'];
                continue;
            }
            $before = $this->store->capabilities($leftover['role']) ?? [];
            $this->store->removeCapabilities($leftover['role'], $leftover['capabilities']);
            $after = array_values(array_diff($before, $leftover['capabilities']));
            $stripped[] = $leftover['role'];
            $this->record($actorUserId, $leftover['role'], $leftover['label'], $before, $after, $leftover['holders']);
        }

        return ['stripped' => $stripped, 'kept' => $kept];
    }

    /**
     * One-time upgrade step (2.7.0): strip roles nobody holds and remember
     * that it ran. Roles with holders stay for the operator's 정리 button.
     */
    public function migrateOnce(): void
    {
        if ($this->flags->flag(self::MIGRATION_FLAG)) {
            return;
        }
        $this->strip(0, true);
        $this->flags->setFlag(self::MIGRATION_FLAG);
    }

    /** @return list<string> */
    private function addonCapabilitiesOf(string $roleKey): array
    {
        return array_values(array_filter(
            $this->store->capabilities($roleKey) ?? [],
            static fn (string $capability): bool => str_starts_with($capability, self::ADDON_PREFIX)
        ));
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    private function record(int $actorUserId, string $roleKey, string $label, array $before, array $after, int $holders): void
    {
        if ($this->changes === null) {
            return;
        }
        sort($before, SORT_STRING);
        sort($after, SORT_STRING);
        $itemLabel = $label . ' 기본 역할의 애드온 권한 정리' . ($holders > 0 ? ' (담당자 ' . $holders . '명)' : '');
        if ($actorUserId > 0) {
            $this->changes->recordSite($actorUserId, CustomRoleService::CHANGE_SOURCE, 'role:' . $roleKey, $itemLabel, ['권한' => $before], ['권한' => $after]);
        } else {
            $this->changes->recordSiteBySystem(CustomRoleService::CHANGE_SOURCE, 'role:' . $roleKey, $itemLabel, ['권한' => $before], ['권한' => $after]);
        }
    }
}
