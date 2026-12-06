<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Domain;

/** D-013 phase 3: one recorded change of a site or school setting. */
final class ChangeRecord
{
    public function __construct(
        private readonly int $id,
        private readonly string $scope,
        private readonly ?int $schoolId,
        private readonly string $source,
        private readonly string $key,
        private readonly string $label,
        private readonly ?string $before,
        private readonly ?string $after,
        private readonly bool $sensitive,
        private readonly int $actorUserId,
        private readonly ?int $revertedChangeId,
        private readonly string $createdAt
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['scope'] ?? 'site') === 'school' ? 'school' : 'site',
            isset($row['school_id']) && $row['school_id'] !== null ? (int) $row['school_id'] : null,
            (string) ($row['source'] ?? 'platform'),
            (string) ($row['item_key'] ?? ''),
            (string) ($row['item_label'] ?? ''),
            isset($row['before_value']) ? (string) $row['before_value'] : null,
            isset($row['after_value']) ? (string) $row['after_value'] : null,
            (int) ($row['is_sensitive'] ?? 0) === 1,
            (int) ($row['actor_user_id'] ?? 0),
            isset($row['reverted_change_id']) && $row['reverted_change_id'] !== null ? (int) $row['reverted_change_id'] : null,
            (string) ($row['created_at'] ?? '')
        );
    }

    public function id(): int { return $this->id; }
    public function scope(): string { return $this->scope; }
    public function schoolId(): ?int { return $this->schoolId; }
    public function source(): string { return $this->source; }
    public function key(): string { return $this->key; }
    public function label(): string { return $this->label; }
    public function before(): ?string { return $this->before; }
    public function after(): ?string { return $this->after; }
    public function isSensitive(): bool { return $this->sensitive; }
    public function actorUserId(): int { return $this->actorUserId; }
    public function revertedChangeId(): ?int { return $this->revertedChangeId; }
    public function createdAt(): string { return $this->createdAt; }
}
