<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemShareRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemShare;

final class WordPressProblemShareRepository implements ProblemShareRepository
{
    private const HIDDEN_SCOPES = "(`share_scope` IN ('school', 'private') AND `is_published` = 1)";

    public function __construct(private readonly ProblemPlatformDatabase $database)
    {
    }

    public function find(ProblemId $problemId): ProblemShare
    {
        $row = $this->database->row(
            'SELECT `problem_id`, `school_id`, `share_scope`, `is_published` FROM `problem_ownerships` WHERE `problem_id` = %d',
            [$problemId->value()]
        );

        return $row === null ? ProblemShare::legacy($problemId) : $this->hydrate($row);
    }

    public function findMany(array $problemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $problemIds), static fn (int $id): bool => $id > 0)));
        $shares = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->database->rows(
                'SELECT `problem_id`, `school_id`, `share_scope`, `is_published` FROM `problem_ownerships`'
                    . ' WHERE `problem_id` IN (' . implode(', ', array_fill(0, count($chunk), '%d')) . ')',
                $chunk
            );
            foreach ($rows as $row) {
                $share = $this->hydrate($row);
                $shares[$share->problemId()->value()] = $share;
            }
        }
        foreach ($ids as $id) {
            $shares[$id] ??= ProblemShare::legacy(new ProblemId($id));
        }

        return $shares;
    }

    public function save(ProblemId $problemId, ?int $storedSchoolId, string $scope, bool $published, int $actorUserId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $school = $storedSchoolId === null || $storedSchoolId < 1 ? 'NULL' : '%d';
        $values = [$problemId->value(), 0, $actorUserId, $now, $now];
        if ($school !== 'NULL') {
            $values[] = $storedSchoolId;
        }
        array_push($values, $scope, $published ? 1 : 0);
        $this->database->execute(
            'INSERT INTO `problem_ownerships`'
                . ' (`problem_id`, `owner_user_id`, `assigned_by_user_id`, `assigned_at`, `updated_at`,'
                . ' `school_id`, `share_scope`, `is_published`)'
                . ' VALUES (%d, %d, %d, %s, %s, ' . $school . ', %s, %d)'
                . ' ON DUPLICATE KEY UPDATE `school_id` = VALUES(`school_id`),'
                . ' `share_scope` = VALUES(`share_scope`), `is_published` = VALUES(`is_published`),'
                . ' `updated_at` = VALUES(`updated_at`)',
            $values
        );
    }

    public function setPublished(ProblemId $problemId, bool $published): void
    {
        $this->database->execute(
            'UPDATE `problem_ownerships` SET `is_published` = %d, `updated_at` = %s'
                . ' WHERE `problem_id` = %d AND `share_scope` IS NOT NULL',
            [$published ? 1 : 0, gmdate('Y-m-d H:i:s'), $problemId->value()]
        );
    }

    public function publishedHiddenIds(): array
    {
        return $this->ids($this->database->rows(
            'SELECT `problem_id` FROM `problem_ownerships` WHERE ' . self::HIDDEN_SCOPES . ' ORDER BY `problem_id`'
        ));
    }

    public function visiblePublishedHiddenIds(int $userId, array $memberSchoolKeys, array $managedSchoolKeys): array
    {
        if ($userId < 1) {
            return [];
        }
        $values = [$userId, $userId, 'active'];
        $member = $this->schoolCondition('o.`school_id`', $memberSchoolKeys, $values);
        $managed = $this->schoolCondition('o.`school_id`', $managedSchoolKeys, $values);

        return $this->ids($this->database->rows(
            'SELECT o.`problem_id` FROM `problem_ownerships` o'
                . " WHERE o.`share_scope` IN ('school', 'private') AND o.`is_published` = 1 AND ("
                . ' o.`owner_user_id` = %d'
                . ' OR EXISTS (SELECT 1 FROM `problem_collaborators` c WHERE c.`problem_id` = o.`problem_id`'
                . ' AND c.`user_id` = %d AND c.`status` = %s)'
                . " OR (o.`share_scope` = 'school' AND " . $member . ')'
                . ' OR ' . $managed
                . ') ORDER BY o.`problem_id`',
            $values
        ));
    }

    public function idsOutsideSchools(array $schoolKeys): array
    {
        $values = [];
        $inside = $this->schoolCondition('`school_id`', $schoolKeys, $values);

        return $this->ids($this->database->rows(
            'SELECT `problem_id` FROM `problem_ownerships` WHERE NOT ' . $inside . ' ORDER BY `problem_id`',
            $values
        ));
    }

    public function idsInSchools(array $schoolKeys): array
    {
        $values = [];
        $inside = $this->schoolCondition('`school_id`', $schoolKeys, $values);

        return $this->ids($this->database->rows(
            'SELECT `problem_id` FROM `problem_ownerships` WHERE ' . $inside . ' ORDER BY `problem_id`',
            $values
        ));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): ProblemShare
    {
        $scope = $row['share_scope'] ?? null;
        $published = $row['is_published'] ?? null;

        return new ProblemShare(
            new ProblemId((int) ($row['problem_id'] ?? 0)),
            isset($row['school_id']) && (int) $row['school_id'] > 0 ? (int) $row['school_id'] : null,
            is_string($scope) && ProblemShare::isValidScope($scope) ? $scope : null,
            $published === null ? null : (int) $published === 1
        );
    }

    /**
     * @param list<int> $schoolKeys
     * @param list<mixed> $values
     */
    private function schoolCondition(string $column, array $schoolKeys, array &$values): string
    {
        $parts = [];
        $ids = [];
        foreach (array_unique(array_map('intval', $schoolKeys)) as $key) {
            if ($key === 0) {
                $parts[0] = $column . ' IS NULL';
            } elseif ($key > 0) {
                $ids[] = $key;
            }
        }
        if ($ids !== []) {
            $parts[1] = $column . ' IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')';
            array_push($values, ...$ids);
        }

        return $parts === [] ? '1 = 0' : '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (array $row): int => (int) ($row['problem_id'] ?? 0), $rows),
            static fn (int $id): bool => $id > 0
        )));
    }
}
