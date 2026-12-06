<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;
use InvalidArgumentException;

/**
 * A registered shared material of the calling addon (API 1.14): its school,
 * creator and scope — "private" (나만: creator and co-editors), "school"
 * (학교 내부) or "site" (사이트 공개).
 */
final class AddonSharedItemV1
{
    public const SCOPES = ['private', 'school', 'site'];

    public function __construct(
        private readonly string $itemType,
        private readonly int $itemId,
        private readonly int $schoolKey,
        private readonly int $creatorUserId,
        private readonly string $scope
    ) {
        ValueValidator::storageKey($this->itemType, 'itemType', 60);
        ValueValidator::positiveUserId($this->itemId, 'itemId');
        if ($this->schoolKey < 0) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: schoolKey');
        }
        ValueValidator::positiveUserId($this->creatorUserId, 'creatorUserId');
        ValueValidator::oneOf($this->scope, self::SCOPES, 'scope');
    }

    public function itemType(): string { return $this->itemType; }
    public function itemId(): int { return $this->itemId; }
    public function schoolKey(): int { return $this->schoolKey; }
    public function creatorUserId(): int { return $this->creatorUserId; }
    public function scope(): string { return $this->scope; }
}
