<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Permission\Contract;

/**
 * Grants/revokes an addon-declared capability directly on native WordPress
 * role capability storage — deliberately bypassing RoleSynchronizer so a
 * grant is never auto-created and never stripped by the periodic role sync
 * (see WordPressRoleSynchronizer's oj_addon_* exclusion).
 */
interface AddonCapabilityAssignmentGateway
{
    /**
     * @return list<string> role keys (including 'administrator') currently granted this capability
     */
    public function rolesGrantedTo(string $capabilityKey): array;

    public function grantToRole(string $roleKey, string $capabilityKey): void;

    public function revokeFromRole(string $roleKey, string $capabilityKey): void;

    /**
     * D-012: addon capabilities held outside the addon permission screen —
     * on roles the screen does not list, granted to single users, or no longer
     * declared by any accepted addon.
     *
     * @param list<string> $listedRoles
     * @param list<string> $registeredCapabilities
     * @return list<array{kind: 'role'|'user', target: string, targetLabel: string, capability: string, reason: 'unlisted_role'|'user'|'orphan'}>
     */
    public function grantsOutsideScreen(array $listedRoles, array $registeredCapabilities): array;

    /** @param 'role'|'user' $kind */
    public function removeGrant(string $kind, string $target, string $capabilityKey): void;
}
