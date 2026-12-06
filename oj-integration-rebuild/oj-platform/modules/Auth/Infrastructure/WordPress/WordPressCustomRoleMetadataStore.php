<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CustomRoleMetadataStore;
use RuntimeException;

/** D-014: custom role descriptions and role maintenance flags in options. */
final class WordPressCustomRoleMetadataStore implements CustomRoleMetadataStore
{
    private const OPTION = 'oj_platform_custom_roles';
    private const FLAGS = 'oj_platform_role_flags';

    public function all(): array
    {
        $value = function_exists('get_option') ? get_option(self::OPTION, []) : [];
        if (! is_array($value)) {
            return [];
        }
        $rows = [];
        foreach ($value as $key => $row) {
            if (! is_array($row)) {
                continue;
            }
            $rows[(string) $key] = [
                'description' => (string) ($row['description'] ?? ''),
                'template' => (string) ($row['template'] ?? ''),
                'created_by' => (int) ($row['created_by'] ?? 0),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'updated_by' => (int) ($row['updated_by'] ?? 0),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ];
        }

        return $rows;
    }

    public function save(string $roleKey, array $metadata): void
    {
        $rows = $this->all();
        $rows[$roleKey] = $metadata;
        $this->write(self::OPTION, $rows);
    }

    public function delete(string $roleKey): void
    {
        $rows = $this->all();
        if (! isset($rows[$roleKey])) {
            return;
        }
        unset($rows[$roleKey]);
        $this->write(self::OPTION, $rows);
    }

    public function flag(string $name): bool
    {
        $flags = function_exists('get_option') ? get_option(self::FLAGS, []) : [];

        return is_array($flags) && ! empty($flags[$name]);
    }

    public function setFlag(string $name): void
    {
        $flags = function_exists('get_option') ? get_option(self::FLAGS, []) : [];
        $flags = is_array($flags) ? $flags : [];
        if (! empty($flags[$name])) {
            return;
        }
        $flags[$name] = gmdate('Y-m-d H:i:s');
        $this->write(self::FLAGS, $flags);
    }

    /** @param array<string, mixed> $value */
    private function write(string $option, array $value): void
    {
        if (! function_exists('update_option')) {
            throw new RuntimeException('WordPress 옵션 API를 사용할 수 없습니다.');
        }
        if (! update_option($option, $value, false) && get_option($option, []) !== $value) {
            throw new RuntimeException('역할 정보를 저장하지 못했습니다.');
        }
    }
}
