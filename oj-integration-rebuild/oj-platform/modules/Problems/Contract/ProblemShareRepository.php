<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemShare;

/** D-013 phase 5: problem school and sharing scope (platform DB, problem_ownerships). */
interface ProblemShareRepository
{
    /** Never null: problems without a row are legacy problems of the default school. */
    public function find(ProblemId $problemId): ProblemShare;

    /**
     * @param list<int> $problemIds
     * @return array<int, ProblemShare>
     */
    public function findMany(array $problemIds): array;

    /** Stores school, scope and publish state (creates an owner-less row when none exists). */
    public function save(ProblemId $problemId, ?int $storedSchoolId, string $scope, bool $published, int $actorUserId): void;

    /** Updates the publish state of a scoped problem; legacy rows are left alone. */
    public function setPublished(ProblemId $problemId, bool $published): void;

    /**
     * Published problems the judge DB keeps hidden (scope 학교 내부 or 나만).
     *
     * @return list<int>
     */
    public function publishedHiddenIds(): array;

    /**
     * The subset of publishedHiddenIds() a person may open: own or co-managed
     * problems, 학교 내부 problems of their schools, and every such problem of
     * the schools they manage.
     *
     * @param list<int> $memberSchoolKeys
     * @param list<int> $managedSchoolKeys
     * @return list<int>
     */
    public function visiblePublishedHiddenIds(int $userId, array $memberSchoolKeys, array $managedSchoolKeys): array;

    /**
     * Problems known to belong to a school outside the given ones.
     *
     * @param list<int> $schoolKeys
     * @return list<int>
     */
    public function idsOutsideSchools(array $schoolKeys): array;

    /**
     * Problems stored with one of the given schools.
     *
     * @param list<int> $schoolKeys
     * @return list<int>
     */
    public function idsInSchools(array $schoolKeys): array;
}
