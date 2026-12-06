<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;
use InvalidArgumentException;

/**
 * A teacher's value for one school-common addon setting (API 1.14): the
 * school default, or their own version forked from a school revision. A
 * version stays kept (hasOwn) after the teacher goes back to the school.
 */
final class AddonTeacherDefaultV1
{
    /** @param list<string> $changedKeys top-level keys where the own version differs from the school's ('*' for non-arrays) */
    public function __construct(
        private readonly mixed $schoolValue,
        private readonly int $schoolRevision,
        private readonly mixed $ownValue,
        private readonly bool $hasOwn,
        private readonly bool $usingOwn,
        private readonly int $baseRevision,
        private readonly array $changedKeys,
        private readonly string $ownUpdatedAt = ''
    ) {
        if ($this->schoolRevision < 0 || $this->baseRevision < 0) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: revision');
        }
        if ($this->usingOwn && ! $this->hasOwn) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: usingOwn');
        }
        ValueValidator::jsonEncodable($this->schoolValue, 'schoolValue', ValueValidator::SCHOOL_VALUE_BYTES);
        ValueValidator::jsonEncodable($this->ownValue, 'ownValue', ValueValidator::SCHOOL_VALUE_BYTES);
        ValueValidator::stringList($this->changedKeys, 'changedKeys', 1000);
        ValueValidator::text($this->ownUpdatedAt, 'ownUpdatedAt', 40, true);
    }

    /** What applies now: the own version while it is used, otherwise the school default. */
    public function effectiveValue(): mixed { return $this->usingOwn ? $this->ownValue : $this->schoolValue; }
    public function schoolValue(): mixed { return $this->schoolValue; }
    public function schoolRevision(): int { return $this->schoolRevision; }
    public function ownValue(): mixed { return $this->ownValue; }
    public function hasOwn(): bool { return $this->hasOwn; }
    public function usingOwn(): bool { return $this->usingOwn; }
    /** The school revision the own version was forked from (0 = none or before any save). */
    public function baseRevision(): int { return $this->baseRevision; }
    /** The school default changed after this teacher forked. */
    public function schoolChangedSinceFork(): bool { return $this->usingOwn && $this->schoolRevision > $this->baseRevision; }
    /** @return list<string> */
    public function changedKeys(): array { return $this->changedKeys; }
    /** When the own version was last saved or switched ('' when none). */
    public function ownUpdatedAt(): string { return $this->ownUpdatedAt; }
}
