<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

final class WordPressSchoolRepository implements SchoolRepository
{
    public function __construct(private readonly ApplicationDatabase $database)
    {
    }

    public function all(): array
    {
        $schools = [];
        foreach ($this->database->rows('SELECT * FROM schools ORDER BY is_default DESC, name ASC, id ASC') as $row) {
            $schools[] = School::fromRow($row);
        }

        return $schools;
    }

    public function find(int $schoolId): ?School
    {
        $row = $this->database->row('SELECT * FROM schools WHERE id = %d LIMIT 1', [$schoolId]);

        return $row === null ? null : School::fromRow($row);
    }

    public function defaultSchool(): ?School
    {
        $row = $this->database->row('SELECT * FROM schools WHERE is_default = 1 ORDER BY id ASC LIMIT 1');

        return $row === null ? null : School::fromRow($row);
    }

    public function create(string $name, bool $isDefault, int $actorUserId): int
    {
        return $this->database->insert('schools', [
            'name' => $name,
            'status' => 'active',
            'is_default' => $isDefault ? 1 : 0,
            'created_by_user_id' => $actorUserId,
        ], ['%s', '%s', '%d', '%d']);
    }

    public function update(int $schoolId, string $name, string $status): void
    {
        $this->database->update('schools', [
            'name' => $name,
            'status' => $status,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $schoolId], ['%s', '%s', '%s'], ['%d']);
    }

    public function members(int $schoolId, int $limit, int $offset): array
    {
        $members = [];
        foreach ($this->database->rows(
            'SELECT school_id, user_id, school_role FROM school_members WHERE school_id = %d'
            . " ORDER BY FIELD(school_role, 'admin', 'teacher', 'student'), user_id ASC LIMIT %d OFFSET %d",
            [$schoolId, max(1, min(500, $limit)), max(0, $offset)]
        ) as $row) {
            $member = SchoolMember::fromRow($row);
            if ($member !== null) {
                $members[] = $member;
            }
        }

        return $members;
    }

    public function memberCounts(): array
    {
        $counts = [];
        foreach ($this->database->rows(
            'SELECT school_id, school_role, COUNT(*) AS total FROM school_members GROUP BY school_id, school_role'
        ) as $row) {
            $counts[(int) $row['school_id']][(string) $row['school_role']] = (int) $row['total'];
        }

        return $counts;
    }

    public function membershipsOf(int $userId): array
    {
        $members = [];
        foreach ($this->database->rows(
            'SELECT school_id, user_id, school_role FROM school_members WHERE user_id = %d ORDER BY school_id ASC',
            [$userId]
        ) as $row) {
            $member = SchoolMember::fromRow($row);
            if ($member !== null) {
                $members[] = $member;
            }
        }

        return $members;
    }

    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void
    {
        $updated = $this->database->update('school_members', [
            'school_role' => $role->value,
            'granted_by_user_id' => $actorUserId,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['school_id' => $schoolId, 'user_id' => $userId], ['%s', '%d', '%s'], ['%d', '%d']);
        if ($updated > 0) {
            return;
        }
        $exists = $this->database->value(
            'SELECT COUNT(*) FROM school_members WHERE school_id = %d AND user_id = %d',
            [$schoolId, $userId]
        );
        if ((int) $exists > 0) {
            return;
        }
        $this->database->insert('school_members', [
            'school_id' => $schoolId,
            'user_id' => $userId,
            'school_role' => $role->value,
            'granted_by_user_id' => $actorUserId,
        ], ['%d', '%d', '%s', '%d']);
    }

    public function removeMember(int $schoolId, int $userId): void
    {
        $this->database->delete('school_members', ['school_id' => $schoolId, 'user_id' => $userId], ['%d', '%d']);
    }
}
