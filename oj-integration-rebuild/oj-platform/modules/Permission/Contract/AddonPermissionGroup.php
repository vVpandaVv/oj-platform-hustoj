<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Permission\Contract;

/**
 * D-012: one addon's capabilities sorted into the three permission levels the
 * addon permission screen grants. 참여 is the learner side; 운영 the teacher
 * side; 관리 settings and site-wide work, which always includes 운영.
 */
final class AddonPermissionGroup
{
    public const PARTICIPATE = 'participate';
    public const OPERATE = 'operate';
    public const ADMIN = 'admin';

    /**
     * @param array<string, list<string>> $levels WordPress capability keys per level
     */
    public function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly array $levels
    ) {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    /** @return list<string> */
    public function capabilities(string $level): array
    {
        return array_values($this->levels[$level] ?? []);
    }

    public function has(string $level): bool
    {
        return $this->capabilities($level) !== [];
    }

    /** @return list<string> every capability of this addon */
    public function allCapabilities(): array
    {
        return array_values(array_unique(array_merge(
            $this->capabilities(self::PARTICIPATE),
            $this->capabilities(self::OPERATE),
            $this->capabilities(self::ADMIN)
        )));
    }

    /**
     * Capabilities a role holds for the teacher-side choice: 운영 or 관리
     * (관리 includes 운영). Unknown choices grant nothing.
     *
     * @return list<string>
     */
    public function teacherCapabilities(string $choice): array
    {
        return match ($choice) {
            self::OPERATE => $this->capabilities(self::OPERATE),
            self::ADMIN => array_values(array_unique(array_merge(
                $this->capabilities(self::OPERATE),
                $this->capabilities(self::ADMIN)
            ))),
            default => [],
        };
    }
}
