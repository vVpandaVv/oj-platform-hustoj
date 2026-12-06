<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Domain;

/**
 * D-013 phase 5: who owns a shared material and how widely it is shared.
 * Scopes: private (나만: creator and co-editors), school (학교 내부), site (사이트 공개).
 */
final class ContentShare
{
    public const PRIVATE = 'private';
    public const SCHOOL = 'school';
    public const SITE = 'site';
    public const SCOPES = [self::PRIVATE, self::SCHOOL, self::SITE];

    public function __construct(
        private readonly string $owner,
        private readonly string $itemType,
        private readonly int $itemId,
        private readonly int $schoolKey,
        private readonly int $creatorUserId,
        private readonly string $scope
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $scope = (string) ($row['share_scope'] ?? self::SCHOOL);

        return new self(
            (string) ($row['owner'] ?? ''),
            (string) ($row['item_type'] ?? ''),
            (int) ($row['item_id'] ?? 0),
            (int) ($row['school_key'] ?? 0),
            (int) ($row['creator_user_id'] ?? 0),
            in_array($scope, self::SCOPES, true) ? $scope : self::SCHOOL
        );
    }

    public static function scopeLabel(string $scope): string
    {
        return match ($scope) {
            self::PRIVATE => '나만',
            self::SITE => '사이트 공개',
            default => '학교 내부',
        };
    }

    public function owner(): string { return $this->owner; }
    public function itemType(): string { return $this->itemType; }
    public function itemId(): int { return $this->itemId; }
    public function schoolKey(): int { return $this->schoolKey; }
    public function creatorUserId(): int { return $this->creatorUserId; }
    public function scope(): string { return $this->scope; }
}
