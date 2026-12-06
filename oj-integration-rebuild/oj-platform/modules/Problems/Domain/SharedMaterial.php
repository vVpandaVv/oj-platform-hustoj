<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Domain;

/**
 * D-013 phase 5: the sharing state of a problem book or quiz bank question
 * (owner "platform"), as the Problems module sees it.
 */
final class SharedMaterial
{
    public const PRIVATE = 'private';
    public const SCHOOL = 'school';
    public const SITE = 'site';

    public function __construct(
        private readonly string $itemType,
        private readonly int $itemId,
        private readonly int $schoolKey,
        private readonly int $creatorUserId,
        private readonly string $scope,
        private readonly bool $stored
    ) {
    }

    public static function label(string $scope): string
    {
        return match ($scope) {
            self::PRIVATE => '나만',
            self::SITE => '사이트 공개',
            default => '학교 내부',
        };
    }

    public function itemType(): string { return $this->itemType; }
    public function itemId(): int { return $this->itemId; }
    public function schoolKey(): int { return $this->schoolKey; }
    public function creatorUserId(): int { return $this->creatorUserId; }
    public function scope(): string { return $this->scope; }

    /** False for a legacy item whose share is derived and not written yet. */
    public function isStored(): bool { return $this->stored; }
}
