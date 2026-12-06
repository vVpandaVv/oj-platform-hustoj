<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use DomainException;

final class SharedProblemAssets
{
    /** Specify every private input and expected output; never copy generated executables or student logs. */
    public static function validateCases(array $files, bool $special, bool $ordering): void
    {
        $inputs = $outputs = [];
        $sources = 0;
        foreach ($files as $name => $bytes) {
            if (!is_string($name) || !is_string($bytes) || !self::allowedName($name, $special)) {
                throw new DomainException('지원되지 않는 채점 자료가 있습니다.');
            }
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = pathinfo($name, PATHINFO_FILENAME);
            if ($ext === 'in') {
                $inputs[$base] = true;
            } elseif (in_array($ext, ['out','ans'], true)) {
                if (isset($outputs[$base])) { throw new DomainException('같은 테스트에 정답 파일이 두 개 있습니다.'); }
                $outputs[$base] = true;
            } elseif (in_array($name, ['spj.c','spj.cc','spj.cpp'], true)) {
                ++$sources;
            }
        }
        if ((!$inputs && !$ordering) || array_diff_key($inputs,$outputs) || array_diff_key($outputs,$inputs)) {
            throw new DomainException('채점에 필요한 테스트 입력 또는 정답 파일이 빠졌습니다.');
        }
        if ($special && $sources !== 1) {
            throw new DomainException('특수 채점기 소스 한 개가 필요합니다.');
        }
    }

    public static function allowedName(string $name, bool $special): bool
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $name) !== 1) { return false; }
        if (in_array(pathinfo($name, PATHINFO_EXTENSION), ['in','out','ans'], true)) { return true; }
        return $special && (in_array($name, ['spj.c','spj.cc','spj.cpp','image-spj-settings.txt'], true)
            || in_array(pathinfo($name, PATHINFO_EXTENSION), ['h','hpp'], true));
    }
}
