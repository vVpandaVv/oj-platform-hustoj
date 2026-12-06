<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Permission\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Permission\Contract\AddonCapabilityAssignmentGateway;

final class WordPressAddonCapabilityAssignmentGateway implements AddonCapabilityAssignmentGateway
{
    private const PREFIX = 'oj_addon_';

    public function rolesGrantedTo(string $capabilityKey): array
    {
        if (! function_exists('wp_roles')) {
            return [];
        }

        $granted = [];
        foreach (wp_roles()->roles as $roleKey => $role) {
            if (is_array($role) && ! empty($role['capabilities'][$capabilityKey])) {
                $granted[] = (string) $roleKey;
            }
        }
        sort($granted, SORT_STRING);

        return $granted;
    }

    public function grantToRole(string $roleKey, string $capabilityKey): void
    {
        $role = function_exists('get_role') ? get_role($roleKey) : null;
        if ($role !== null && method_exists($role, 'add_cap')) {
            $role->add_cap($capabilityKey, true);
        }
    }

    public function revokeFromRole(string $roleKey, string $capabilityKey): void
    {
        $role = function_exists('get_role') ? get_role($roleKey) : null;
        if ($role !== null && method_exists($role, 'remove_cap')) {
            $role->remove_cap($capabilityKey);
        }
    }

    public function grantsOutsideScreen(array $listedRoles, array $registeredCapabilities): array
    {
        $listed = array_fill_keys($listedRoles, true);
        $registered = array_fill_keys($registeredCapabilities, true);
        $found = [];

        if (function_exists('wp_roles')) {
            foreach (wp_roles()->roles as $roleKey => $role) {
                if (! is_array($role) || ! is_array($role['capabilities'] ?? null)) {
                    continue;
                }
                foreach ($role['capabilities'] as $capability => $granted) {
                    $capability = (string) $capability;
                    if (empty($granted) || ! str_starts_with($capability, self::PREFIX)) {
                        continue;
                    }
                    $reason = ! isset($registered[$capability]) ? 'orphan'
                        : (! isset($listed[(string) $roleKey]) ? 'unlisted_role' : null);
                    if ($reason !== null) {
                        $found[] = [
                            'kind' => 'role',
                            'target' => (string) $roleKey,
                            'targetLabel' => (string) ($role['name'] ?? $roleKey),
                            'capability' => $capability,
                            'reason' => $reason,
                        ];
                    }
                }
            }
        }

        foreach ($this->usersWithAddonCapabilities() as $user) {
            foreach ((array) $user->caps as $capability => $granted) {
                $capability = (string) $capability;
                if (! empty($granted) && str_starts_with($capability, self::PREFIX)) {
                    $found[] = [
                        'kind' => 'user',
                        'target' => (string) $user->ID,
                        'targetLabel' => (string) ($user->display_name ?: $user->user_login),
                        'capability' => $capability,
                        'reason' => 'user',
                    ];
                }
            }
        }

        return $found;
    }

    public function removeGrant(string $kind, string $target, string $capabilityKey): void
    {
        if (! str_starts_with($capabilityKey, self::PREFIX)) {
            return;
        }
        if ($kind === 'role') {
            $this->revokeFromRole($target, $capabilityKey);

            return;
        }
        if ($kind === 'user' && ctype_digit($target) && function_exists('get_userdata')) {
            $user = get_userdata((int) $target);
            if ($user !== false && $user !== null && method_exists($user, 'remove_cap')) {
                $user->remove_cap($capabilityKey);
            }
        }
    }

    /** @return list<object> users whose own capability list names an addon capability */
    private function usersWithAddonCapabilities(): array
    {
        if (! function_exists('get_users')) {
            return [];
        }
        global $wpdb;
        $prefix = isset($wpdb) && is_object($wpdb) && isset($wpdb->prefix) ? (string) $wpdb->prefix : 'wp_';

        $users = get_users([
            'meta_key' => $prefix . 'capabilities',
            'meta_value' => self::PREFIX,
            'meta_compare' => 'LIKE',
            'number' => 500,
            'fields' => 'all',
        ]);

        return is_array($users) ? array_values(array_filter($users, 'is_object')) : [];
    }
}
