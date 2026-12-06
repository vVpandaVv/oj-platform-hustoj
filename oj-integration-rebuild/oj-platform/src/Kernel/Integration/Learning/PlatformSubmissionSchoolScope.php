<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionSchoolScope;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSchoolFilter;
use CodingPanda\OjPlatform\Modules\Submissions\Domain\SubmissionSummary;

/**
 * D-014 decision 2: a submission belongs to the school of its contest, else
 * of its class-context, else of its problem. Global submission
 * capabilities reach the holder's schools; site operators and people who
 * belong to every school in use (a site with only the default school) are
 * not limited.
 */
final class PlatformSubmissionSchoolScope implements SubmissionSchoolScope
{
    /** @var list<int>|null */
    private ?array $allKeys = null;
    /** @var array<int, SubmissionSchoolFilter|null> */
    private array $filters = [];
    /** @var array<string, array<int, int>> kind => id => school key */
    private array $keys = ['contests' => [], 'classes' => [], 'problems' => []];

    public function __construct(
        private readonly SchoolScope $schools,
        private readonly SubmissionSchoolIndex $index
    ) {
    }

    public function filterFor(int $actorUserId): ?SubmissionSchoolFilter
    {
        if (array_key_exists($actorUserId, $this->filters)) {
            return $this->filters[$actorUserId];
        }
        $mine = $this->limitedKeys($actorUserId);
        if ($mine === null) {
            return $this->filters[$actorUserId] = null;
        }
        // Rows without a school belong to the default school: with it, list
        // the ids outside my schools; without it, the ids inside.
        $listInside = ! in_array(SchoolScope::DEFAULT_SCHOOL, $mine, true);
        $problems = $this->index->entityIds('problems', $mine, $listInside);
        $classOutside = $listInside && $problems === [] ? [] : $this->index->classSubmissionIds($mine, false);

        return $this->filters[$actorUserId] = new SubmissionSchoolFilter(
            $this->index->entityIds('contests', $mine, $listInside),
            $listInside,
            $problems,
            $listInside,
            $this->index->classSubmissionIds($mine, true),
            $classOutside
        );
    }

    public function outside(int $actorUserId, array $submissions): array
    {
        $mine = $this->limitedKeys($actorUserId);
        if ($mine === null || $submissions === []) {
            return [];
        }
        $wanted = ['contests' => [], 'classes' => [], 'problems' => []];
        foreach ($submissions as $submission) {
            [$kind, $id] = $this->decidingEntity($submission);
            if (! isset($this->keys[$kind][$id])) {
                $wanted[$kind][$id] = $id;
            }
        }
        foreach ($wanted as $kind => $ids) {
            if ($ids === []) {
                continue;
            }
            $found = $this->index->schoolKeysOf($kind, array_values($ids));
            foreach ($ids as $id) {
                $this->keys[$kind][$id] = $found[$id] ?? SchoolScope::DEFAULT_SCHOOL;
            }
        }
        $outside = [];
        foreach ($submissions as $submission) {
            [$kind, $id] = $this->decidingEntity($submission);
            if (! in_array($this->keys[$kind][$id], $mine, true)) {
                $outside[] = $submission->submissionId()->value();
            }
        }

        return $outside;
    }

    /** @return array{0: 'contests'|'classes'|'problems', 1: int} */
    private function decidingEntity(SubmissionSummary $submission): array
    {
        if ($submission->contestId() > 0) {
            return ['contests', $submission->contestId()];
        }
        if ($submission->classId() !== null && $submission->classId() > 0) {
            return ['classes', $submission->classId()];
        }

        return ['problems', $submission->problemId()];
    }

    /** @return list<int>|null the actor's school keys, or null for no limit */
    private function limitedKeys(int $actorUserId): ?array
    {
        if ($actorUserId < 1) {
            return [];
        }
        if ($this->schools->isSiteOperator($actorUserId)) {
            return null;
        }
        $mine = array_values(array_unique(array_map('intval', $this->schools->schoolKeysOf($actorUserId))));
        $this->allKeys ??= $this->index->schoolKeys();

        return array_diff($this->allKeys, $mine) === [] ? null : $mine;
    }
}
