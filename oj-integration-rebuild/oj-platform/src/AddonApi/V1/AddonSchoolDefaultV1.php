<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;
use InvalidArgumentException;

/** A school's common value for one addon setting (API 1.14). Revision 0 = never saved. */
final class AddonSchoolDefaultV1
{
    public function __construct(
        private readonly int $revision,
        private readonly mixed $value
    ) {
        if ($this->revision < 0) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: revision');
        }
        ValueValidator::jsonEncodable($this->value, 'value', ValueValidator::SCHOOL_VALUE_BYTES);
    }

    public function revision(): int { return $this->revision; }
    public function value(): mixed { return $this->value; }
}
