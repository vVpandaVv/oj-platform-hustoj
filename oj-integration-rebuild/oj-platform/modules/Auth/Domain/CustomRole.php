<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Domain;

/**
 * D-014: a role a site operator made — a named set of OJ capabilities and
 * addon levels. The WordPress role holds the capabilities; this view adds
 * the chosen OJ capabilities and addon levels read back from them.
 */
final class CustomRole
{
    public const KEY_PREFIX = 'ojr_';

    /**
     * @param list<string> $ojCapabilities chosen OJ capabilities (without the automatic console access)
     * @param array<string, array{participate: bool, teacher: string}> $addonLevels per addon key
     * @param list<string> $capabilities every capability of the WordPress role
     */
    public function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly string $description,
        private readonly string $template,
        private readonly array $ojCapabilities,
        private readonly array $addonLevels,
        private readonly array $capabilities,
        private readonly int $updatedBy = 0,
        private readonly string $updatedAt = ''
    ) {
    }

    public static function isCustomKey(string $roleKey): bool
    {
        return preg_match('/^ojr_[a-z0-9_]{1,40}$/', $roleKey) === 1;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function template(): string
    {
        return $this->template;
    }

    /** @return list<string> */
    public function ojCapabilities(): array
    {
        return $this->ojCapabilities;
    }

    /** @return array<string, array{participate: bool, teacher: string}> */
    public function addonLevels(): array
    {
        return $this->addonLevels;
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return $this->capabilities;
    }

    public function updatedBy(): int
    {
        return $this->updatedBy;
    }

    public function updatedAt(): string
    {
        return $this->updatedAt;
    }
}
