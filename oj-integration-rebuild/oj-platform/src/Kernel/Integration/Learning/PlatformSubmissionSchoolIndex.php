<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use InvalidArgumentException;

/**
 * D-014 decision 2: reads the school of contests, classes and problems from
 * the platform DB in one query per kind. School key 0 (the default school)
 * matches rows without a school and the default school's own row id.
 *
 * @internal
 */
final class PlatformSubmissionSchoolIndex implements SubmissionSchoolIndex
{
    private const TABLES = [
        'contests' => ['contest_settings', 'contest_id'],
        'classes' => ['classes', 'id'],
        'problems' => ['problem_ownerships', 'problem_id'],
    ];

    private ?int $defaultRowId = null;
    private bool $defaultLoaded = false;

    public function __construct(private readonly ApplicationDatabase $database)
    {
    }

    public function schoolKeys(): array
    {
        $keys = [0 => 0];
        foreach ($this->database->rows('SELECT id, is_default FROM schools') as $row) {
            $key = (int) ($row['is_default'] ?? 0) === 1 ? 0 : (int) ($row['id'] ?? 0);
            $keys[$key] = $key;
        }

        return array_values($keys);
    }

    public function entityIds(string $kind, array $schoolKeys, bool $inside): array
    {
        if ($kind !== 'contests' && $kind !== 'problems') {
            throw new InvalidArgumentException('학교를 찾을 수 없는 항목 종류입니다.');
        }
        [$table, $column] = self::TABLES[$kind];

        return $this->ids($this->database->rows(
            'SELECT ' . $column . ' AS id FROM ' . $table
                . ' WHERE ' . $this->keyExpression('school_id') . ($inside ? ' IN (' : ' NOT IN (') . $this->keyList($schoolKeys) . ')'
        ));
    }

    public function classSubmissionIds(array $schoolKeys, bool $inside): array
    {
        return $this->ids($this->database->rows(
            'SELECT sc.submission_id AS id FROM submission_contexts sc INNER JOIN classes c ON c.id = sc.class_id'
                . ' WHERE sc.class_id IS NOT NULL AND ' . $this->keyExpression('c.school_id')
                . ($inside ? ' IN (' : ' NOT IN (') . $this->keyList($schoolKeys) . ')'
        ));
    }

    public function schoolKeysOf(string $kind, array $ids): array
    {
        if (! isset(self::TABLES[$kind])) {
            throw new InvalidArgumentException('학교를 찾을 수 없는 항목 종류입니다.');
        }
        [$table, $column] = self::TABLES[$kind];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $keys = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->database->rows(
                'SELECT ' . $column . ' AS id, ' . $this->keyExpression('school_id') . ' AS school_key FROM ' . $table
                    . ' WHERE ' . $column . ' IN (' . implode(', ', $chunk) . ')'
            ) as $row) {
                $keys[(int) $row['id']] = (int) $row['school_key'];
            }
        }

        return $keys;
    }

    /** The school key of a stored school id: 0 for NULL and for the default school's row. */
    private function keyExpression(string $column): string
    {
        $default = $this->defaultRowId();

        return 'CASE WHEN ' . $column . ' IS NULL' . ($default !== null ? ' OR ' . $column . ' = ' . $default : '')
            . ' THEN 0 ELSE ' . $column . ' END';
    }

    /** @param list<int> $schoolKeys */
    private function keyList(array $schoolKeys): string
    {
        $keys = array_values(array_unique(array_filter(array_map('intval', $schoolKeys), static fn (int $key): bool => $key >= 0)));

        return $keys === [] ? '-1' : implode(', ', $keys);
    }

    private function defaultRowId(): ?int
    {
        if (! $this->defaultLoaded) {
            $this->defaultLoaded = true;
            $id = (int) $this->database->value('SELECT id FROM schools WHERE is_default = 1 ORDER BY id LIMIT 1');
            $this->defaultRowId = $id > 0 ? $id : null;
        }

        return $this->defaultRowId;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}
