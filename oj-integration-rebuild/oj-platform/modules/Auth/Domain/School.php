<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Domain;

/**
 * D-013: one school on a site shared by several schools. The default school
 * holds everyone who has no explicit school; until its row is saved it is
 * shown with id 0 and the name "기본 학교".
 */
final class School
{
    public const DEFAULT_NAME = '기본 학교';

    public function __construct(
        private readonly int $id,
        private readonly string $name,
        private readonly string $status,
        private readonly bool $isDefault
    ) {
    }

    public static function virtualDefault(): self
    {
        return new self(0, self::DEFAULT_NAME, 'active', true);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['name'] ?? ''),
            (string) ($row['status'] ?? 'active') === 'closed' ? 'closed' : 'active',
            (int) ($row['is_default'] ?? 0) === 1
        );
    }

    public function id(): int
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }
}
