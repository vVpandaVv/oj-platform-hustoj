<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Auth\Contract\RoleStore;
use RuntimeException;

/** D-014: WordPress role storage for custom roles and built-in role cleanup. */
final class WordPressRoleStore implements RoleStore
{
    public function roleKeys(): array
    {
        if (! function_exists('wp_roles')) {
            return [];
        }

        return array_values(array_map('strval', array_keys((array) wp_roles()->roles)));
    }

    public function label(string $roleKey): ?string
    {
        if (! function_exists('wp_roles')) {
            return null;
        }
        $role = wp_roles()->roles[$roleKey] ?? null;

        return is_array($role) ? (string) ($role['name'] ?? $roleKey) : null;
    }

    public function capabilities(string $roleKey): ?array
    {
        if (! function_exists('wp_roles')) {
            return null;
        }
        $role = wp_roles()->roles[$roleKey] ?? null;
        if (! is_array($role)) {
            return null;
        }
        $granted = [];
        foreach ((array) ($role['capabilities'] ?? []) as $capability => $value) {
            if (! empty($value)) {
                $granted[] = (string) $capability;
            }
        }

        return $granted;
    }

    public function put(string $roleKey, string $label, array $capabilities): void
    {
        if (! function_exists('get_role') || ! function_exists('add_role') || ! function_exists('wp_roles')) {
            throw new RuntimeException('WordPress 역할 API를 사용할 수 없습니다.');
        }
        $desired = array_fill_keys(array_map('strval', $capabilities), true);
        $role = get_role($roleKey);
        if ($role === null) {
            if (add_role($roleKey, $label, $desired) === null) {
                throw new RuntimeException('WordPress 역할을 만들지 못했습니다.');
            }

            return;
        }
        foreach ((array) ($role->capabilities ?? []) as $capability => $granted) {
            if (! isset($desired[(string) $capability])) {
                $role->remove_cap((string) $capability);
            }
        }
        foreach (array_keys($desired) as $capability) {
            $role->add_cap((string) $capability, true);
        }
        $roles = wp_roles();
        if (($roles->roles[$roleKey]['name'] ?? null) !== $label) {
            $roles->roles[$roleKey]['name'] = $label;
            if (isset($roles->role_names) && is_array($roles->role_names)) {
                $roles->role_names[$roleKey] = $label;
            }
            if (! empty($roles->use_db) && function_exists('update_option') && isset($roles->role_key)) {
                update_option((string) $roles->role_key, $roles->roles);
            }
        }
    }

    public function removeCapabilities(string $roleKey, array $capabilities): void
    {
        $role = function_exists('get_role') ? get_role($roleKey) : null;
        if ($role === null) {
            return;
        }
        foreach ($capabilities as $capability) {
            $role->remove_cap((string) $capability);
        }
    }

    public function delete(string $roleKey): void
    {
        if (function_exists('remove_role')) {
            remove_role($roleKey);
        }
    }

    public function countHolders(string $roleKey): int
    {
        if (! class_exists('WP_User_Query')) {
            return 0;
        }
        $query = new \WP_User_Query([
            'role' => $roleKey,
            'fields' => 'ID',
            'number' => 1,
            'count_total' => true,
        ]);

        return (int) $query->get_total();
    }

    public function holderIds(string $roleKey, int $limit): array
    {
        if (! function_exists('get_users')) {
            return [];
        }
        $ids = get_users([
            'role' => $roleKey,
            'fields' => 'ID',
            'number' => max(1, $limit),
            'orderby' => 'display_name',
        ]);

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }
}
