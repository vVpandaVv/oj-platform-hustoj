<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Submissions\Domain;

/**
 * D-014 decision 2: the submissions a holder of a global submission
 * capability reaches when they are not a site operator — those whose school
 * is one of their schools.
 *
 * A submission's school is the school of its contest when it belongs to a
 * contest, else of its class-context, else of its
 * problem. The school data lives in the platform DB and the submissions in
 * the judge DB, so the platform resolves the school sets into id lists once
 * and the judge query filters with them:
 *
 *   contest > 0 and contest in my schools
 *   or contest = 0 and the class-context is in my schools
 *   or contest = 0 and the problem is in my schools and the class-context is not outside them
 *
 * Contest and problem lists name either the ids inside the schools or, when
 * the default school is one of them (rows without a school belong to it), the
 * ids outside.
 */
final class SubmissionSchoolFilter
{
    /** @var list<int> */
    private readonly array $contestIds;
    /** @var list<int> */
    private readonly array $problemIds;
    /** @var array<int, true> */
    private readonly array $classInside;
    /** @var array<int, true> */
    private readonly array $classOutside;

    /**
     * @param list<int> $contestIds contests inside ($contestsInside) or outside the schools
     * @param list<int> $problemIds problems inside ($problemsInside) or outside the schools
     * @param list<int> $classSubmissionsInside submissions made in a class of the schools
     * @param list<int> $classSubmissionsOutside submissions made in a class of another school
     */
    public function __construct(
        array $contestIds,
        private readonly bool $contestsInside,
        array $problemIds,
        private readonly bool $problemsInside,
        array $classSubmissionsInside,
        array $classSubmissionsOutside
    ) {
        $this->contestIds = self::ids($contestIds);
        $this->problemIds = self::ids($problemIds);
        $this->classInside = array_fill_keys(self::ids($classSubmissionsInside), true);
        $this->classOutside = array_fill_keys(self::ids($classSubmissionsOutside), true);
    }

    public function matches(int $submissionId, int $contestId, int $problemId): bool
    {
        if ($contestId > 0) {
            return in_array($contestId, $this->contestIds, true) === $this->contestsInside;
        }
        if (isset($this->classInside[$submissionId])) {
            return true;
        }

        return in_array($problemId, $this->problemIds, true) === $this->problemsInside
            && ! isset($this->classOutside[$submissionId]);
    }

    /**
     * WHERE condition over the judge `solution` table. Every value is an
     * integer written into the SQL, so lists of any length need no bound
     * parameters.
     */
    public function sqlCondition(): string
    {
        $contest = $this->listCondition('`contest_id`', $this->contestIds, $this->contestsInside);
        $problem = $this->listCondition('`problem_id`', $this->problemIds, $this->problemsInside);
        $noContest = '(`contest_id` = 0 OR `contest_id` IS NULL)';
        $parts = ['(`contest_id` > 0 AND ' . $contest . ')'];
        if ($this->classInside !== []) {
            $parts[] = '(' . $noContest . ' AND `solution_id` IN (' . implode(', ', array_keys($this->classInside)) . '))';
        }
        if (! ($this->problemsInside && $this->problemIds === [])) {
            $parts[] = '(' . $noContest . ' AND ' . $problem
                . ($this->classOutside === [] ? '' : ' AND `solution_id` NOT IN (' . implode(', ', array_keys($this->classOutside)) . ')')
                . ')';
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /** @param list<int> $ids */
    private function listCondition(string $column, array $ids, bool $inside): string
    {
        if ($ids === []) {
            return $inside ? '0 = 1' : '1 = 1';
        }

        return $column . ($inside ? ' IN (' : ' NOT IN (') . implode(', ', $ids) . ')';
    }

    /**
     * @param list<mixed> $values
     * @return list<int>
     */
    private static function ids(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        ksort($ids, SORT_NUMERIC);

        return array_values($ids);
    }
}
