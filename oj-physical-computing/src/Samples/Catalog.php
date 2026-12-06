<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Samples;

use InvalidArgumentException;
use OjPhysicalComputing\Storage\WpdbRepository;

final class Catalog
{
    public const OPTION = 'oj_physical_computing_samples';
    public const KEYS = ['microbit-sensor', 'uno-sensor', 'microbit-timer'];

    public static function mapping(mixed $value): array
    {
        if (!is_array($value)) { return []; }
        $result = [];
        foreach (self::KEYS as $key) {
            if (isset($value[$key]) && is_int($value[$key]) && $value[$key] > 0) { $result[$key] = $value[$key]; }
        }
        return $result;
    }

    /** D-013 school default key: sample links per school, teachers may keep their own version. */
    public const SCHOOL_KEY = 'samples';
    public const SCHOOL_LABEL = '피지컬 컴퓨팅 샘플 문제 연결';

    /**
     * The mapping that applies to this person (Addon API 1.14): their own version
     * while they use one, otherwise their school's default; the site option is
     * the built-in value until a school saves. Students have no own version, so
     * they get their school's default (samples run outside a class context).
     */
    public static function effective(?\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1 $schools, int $userId, mixed $site): array
    {
        $builtIn = self::mapping($site);
        if ($schools === null || $userId < 1) { return $builtIn; }
        try { return self::mapping($schools->teacherDefault(self::SCHOOL_KEY, $userId, $schools->homeSchoolKey($userId), $builtIn)->effectiveValue()); }
        catch (\Throwable) { return $builtIn; }
    }

    /**
     * Saves one link: a school admin changes the school default, any other
     * teacher saves their own version (the school default stays).
     * @return 'school'|'own'
     */
    public static function saveFor(\CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1 $schools, int $userId, array $mapping): string
    {
        $school = $schools->homeSchoolKey($userId);
        if ($schools->isSchoolAdmin($userId, $school)) { $schools->saveSchoolDefault($userId, self::SCHOOL_KEY, self::SCHOOL_LABEL, $school, self::mapping($mapping)); return 'school'; }
        $schools->saveTeacherDefault($userId, self::SCHOOL_KEY, $school, self::mapping($mapping));
        return 'own';
    }

    public static function listing(WpdbRepository $repository, mixed $stored): array
    {
        $mapping = self::mapping($stored);
        $rows = $repository->publicSamples(array_values(array_unique($mapping)));
        $byId = [];
        foreach ($rows as $row) { $byId[$row['id']] = $row; }
        $items = [];
        foreach ($mapping as $key => $id) { if (isset($byId[$id])) { $items[] = ['key' => $key] + $byId[$id]; } }
        return $items;
    }

    public static function link(array $input, array $exercise, mixed $stored): array
    {
        if (array_diff(array_keys($input), ['key', 'id']) !== [] || !in_array($input['key'] ?? null, self::KEYS, true)
            || !is_int($input['id'] ?? null) || $input['id'] < 1 || ($exercise['id'] ?? null) !== $input['id']) {
            throw new InvalidArgumentException('샘플 종류와 문제 번호를 확인해 주세요.');
        }
        if (($exercise['status'] ?? '') !== 'published' || ($exercise['audience']['mode'] ?? '') !== 'site') {
            throw new InvalidArgumentException('모두에게 공개한 문제만 샘플로 연결할 수 있습니다.');
        }
        $expectedBoard = $input['key'] === 'uno-sensor' ? 'arduino-uno' : 'microbit';
        if (($exercise['board'] ?? 'microbit') !== $expectedBoard) { throw new InvalidArgumentException('샘플 종류와 보드가 일치하지 않습니다.'); }
        $mapping = self::mapping($stored);
        $mapping[$input['key']] = $input['id'];
        return $mapping;
    }
}
