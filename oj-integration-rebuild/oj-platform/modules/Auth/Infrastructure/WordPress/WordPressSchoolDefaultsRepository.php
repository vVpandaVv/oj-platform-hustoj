<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolDefaultsRepository;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;

final class WordPressSchoolDefaultsRepository implements SchoolDefaultsRepository
{
    public function __construct(private readonly ApplicationDatabase $database)
    {
    }

    public function findDefault(string $owner, string $key, int $schoolKey): ?array
    {
        $row = $this->database->row(
            'SELECT revision, value, updated_by_user_id, updated_at FROM school_defaults'
            . ' WHERE owner = %s AND item_key = %s AND school_key = %d LIMIT 1',
            [$owner, $key, $schoolKey]
        );

        return $row === null ? null : [
            'revision' => (int) $row['revision'],
            'value' => (string) $row['value'],
            'updated_by' => (int) $row['updated_by_user_id'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    public function saveDefault(string $owner, string $key, int $schoolKey, int $revision, string $value, int $actorUserId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $updated = $this->database->update('school_defaults', [
            'revision' => $revision,
            'value' => $value,
            'updated_by_user_id' => $actorUserId,
            'updated_at' => $now,
        ], ['owner' => $owner, 'item_key' => $key, 'school_key' => $schoolKey], ['%d', '%s', '%d', '%s'], ['%s', '%s', '%d']);
        if ($updated === 0 && $this->findDefault($owner, $key, $schoolKey) === null) {
            $this->database->insert('school_defaults', [
                'owner' => $owner,
                'item_key' => $key,
                'school_key' => $schoolKey,
                'revision' => $revision,
                'value' => $value,
                'updated_by_user_id' => $actorUserId,
                'updated_at' => $now,
            ], ['%s', '%s', '%d', '%d', '%s', '%d', '%s']);
        }
    }

    public function findVariant(string $owner, string $key, int $schoolKey, int $userId): ?array
    {
        $row = $this->database->row(
            'SELECT base_revision, value, active, updated_at FROM teacher_variants'
            . ' WHERE owner = %s AND item_key = %s AND school_key = %d AND user_id = %d LIMIT 1',
            [$owner, $key, $schoolKey, $userId]
        );

        return $row === null ? null : [
            'base_revision' => (int) $row['base_revision'],
            'value' => (string) $row['value'],
            'active' => (int) $row['active'] === 1,
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    public function saveVariant(string $owner, string $key, int $schoolKey, int $userId, int $baseRevision, string $value, bool $active): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $where = ['owner' => $owner, 'item_key' => $key, 'school_key' => $schoolKey, 'user_id' => $userId];
        $updated = $this->database->update('teacher_variants', [
            'base_revision' => $baseRevision,
            'value' => $value,
            'active' => $active ? 1 : 0,
            'updated_at' => $now,
        ], $where, ['%d', '%s', '%d', '%s'], ['%s', '%s', '%d', '%d']);
        if ($updated === 0 && $this->findVariant($owner, $key, $schoolKey, $userId) === null) {
            $this->database->insert('teacher_variants', $where + [
                'base_revision' => $baseRevision,
                'value' => $value,
                'active' => $active ? 1 : 0,
                'updated_at' => $now,
            ], ['%s', '%s', '%d', '%d', '%d', '%s', '%d', '%s']);
        }
    }

    public function setVariantActive(string $owner, string $key, int $schoolKey, int $userId, bool $active): void
    {
        $this->database->update('teacher_variants', [
            'active' => $active ? 1 : 0,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['owner' => $owner, 'item_key' => $key, 'school_key' => $schoolKey, 'user_id' => $userId], ['%d', '%s'], ['%s', '%s', '%d', '%d']);
    }

    public function activeVariants(string $owner, string $key, int $schoolKey): array
    {
        $variants = [];
        foreach ($this->database->rows(
            'SELECT user_id, base_revision, value, updated_at FROM teacher_variants'
            . ' WHERE owner = %s AND item_key = %s AND school_key = %d AND active = 1 ORDER BY user_id ASC',
            [$owner, $key, $schoolKey]
        ) as $row) {
            $variants[] = [
                'user_id' => (int) $row['user_id'],
                'base_revision' => (int) $row['base_revision'],
                'value' => (string) $row['value'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return $variants;
    }
}
