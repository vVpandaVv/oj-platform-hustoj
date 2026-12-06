<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

/**
 * D-013: teachers of a learner, for AddonLearnerTeachersV1. Reads the groups
 * and classes tables directly (one query each) so the addon runtime does not
 * load the learning services.
 *
 * @internal
 */
final class LearnerTeachersQuery
{
    /** @var array<int, list<int>> */
    private array $cache = [];

    public function __construct(private readonly ApplicationDatabase $database)
    {
    }

    /** @return list<int> */
    public function teachersOf(int $learnerUserId): array
    {
        if ($learnerUserId < 1) {
            return [];
        }
        if (isset($this->cache[$learnerUserId])) {
            return $this->cache[$learnerUserId];
        }
        $groupIds = array_map('intval', array_column($this->database->rows(
            "SELECT m.group_id FROM group_memberships m INNER JOIN learning_groups g ON g.id = m.group_id"
            . " WHERE m.user_id = %d AND m.status = 'active' AND g.enabled = 1 AND g.deleted_at IS NULL",
            [$learnerUserId]
        ), 'group_id'));

        $teachers = [];
        $groupIn = $groupIds === [] ? '' : implode(', ', array_fill(0, count($groupIds), '%d'));
        if ($groupIds !== []) {
            foreach ($this->database->rows(
                'SELECT owner_user_id AS user_id FROM learning_groups WHERE id IN (' . $groupIn . ')'
                . ' UNION SELECT user_id FROM group_managers WHERE revoked_at IS NULL AND group_id IN (' . $groupIn . ')',
                array_merge($groupIds, $groupIds)
            ) as $row) {
                $teachers[] = (int) $row['user_id'];
            }
        }

        $classCondition = "c.id IN (SELECT class_id FROM class_enrollments WHERE user_id = %d AND status = 'active')";
        $values = [$learnerUserId];
        if ($groupIds !== []) {
            $classCondition .= ' OR c.id IN (SELECT class_id FROM class_group_links WHERE group_id IN (' . $groupIn . '))';
            $values = array_merge($values, $groupIds);
        }
        $classIds = array_map('intval', array_column($this->database->rows(
            'SELECT c.id FROM classes c WHERE c.deleted_at IS NULL AND (' . $classCondition . ')',
            $values
        ), 'id'));
        if ($classIds !== []) {
            $classIn = implode(', ', array_fill(0, count($classIds), '%d'));
            foreach ($this->database->rows(
                'SELECT owner_user_id AS user_id FROM classes WHERE id IN (' . $classIn . ')'
                . " UNION SELECT user_id FROM class_instructors WHERE status = 'active' AND revoked_at IS NULL AND class_id IN (" . $classIn . ')',
                array_merge($classIds, $classIds)
            ) as $row) {
                $teachers[] = (int) $row['user_id'];
            }
        }

        $teachers = array_values(array_unique(array_filter($teachers, static fn (int $id): bool => $id > 0 && $id !== $learnerUserId)));
        sort($teachers);

        return $this->cache[$learnerUserId] = $teachers;
    }
}
