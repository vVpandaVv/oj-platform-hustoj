<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Domain;

/**
 * D-013 phase 4: where a teacher's value for one school-common setting comes
 * from — the school default, or their own version forked from a school
 * revision (kept, and restorable, after they go back to the school default).
 */
final class TeacherDefaultState
{
    /** @param list<string> $changedKeys top-level keys where the teacher's version differs from the school's */
    public function __construct(
        private readonly mixed $schoolValue,
        private readonly int $schoolRevision,
        private readonly mixed $ownValue,
        private readonly bool $hasOwn,
        private readonly bool $usingOwn,
        private readonly int $baseRevision,
        private readonly array $changedKeys,
        private readonly string $ownUpdatedAt
    ) {
    }

    public function effectiveValue(): mixed
    {
        return $this->usingOwn ? $this->ownValue : $this->schoolValue;
    }

    public function schoolValue(): mixed { return $this->schoolValue; }
    public function schoolRevision(): int { return $this->schoolRevision; }
    public function ownValue(): mixed { return $this->ownValue; }
    public function hasOwn(): bool { return $this->hasOwn; }
    public function usingOwn(): bool { return $this->usingOwn; }
    public function baseRevision(): int { return $this->baseRevision; }
    /** @return list<string> */
    public function changedKeys(): array { return $this->changedKeys; }
    public function ownUpdatedAt(): string { return $this->ownUpdatedAt; }

    /** The school default changed after this teacher forked. */
    public function schoolChangedSinceFork(): bool
    {
        return $this->usingOwn && $this->schoolRevision > $this->baseRevision;
    }
}
