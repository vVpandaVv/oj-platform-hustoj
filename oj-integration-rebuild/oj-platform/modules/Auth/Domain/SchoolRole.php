<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Domain;

/** D-013: a person's role inside one school. */
enum SchoolRole: string
{
    case Admin = 'admin';
    case Teacher = 'teacher';
    case Student = 'student';

    public function label(): string
    {
        return match ($this) {
            self::Admin => '학교 관리자',
            self::Teacher => '교사',
            self::Student => '학생',
        };
    }
}
