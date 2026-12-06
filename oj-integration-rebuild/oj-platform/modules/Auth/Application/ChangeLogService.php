<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\ChangeLogRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager;
use DomainException;

/**
 * D-013 phase 3: admins do not block each other. Every change of a site or
 * school setting is recorded (who, when, before → after) and the other admins
 * of the same scope get a notice. A recorded platform setting can be put back
 * to its previous value; the revert is recorded too.
 */
final class ChangeLogService
{
    /** Who receives notices about site-wide changes. */
    public const SITE_ADMIN_CAPABILITIES = ['oj_manage_schools', 'oj_manage_settings'];
    private const MAX_VALUE_BYTES = 65535;

    private ?int $revertingFrom = null;

    public function __construct(
        private readonly ChangeLogRepository $log,
        private readonly SchoolRepository $schools,
        private readonly SchoolScope $scope,
        private readonly Authorization $permissions,
        private readonly ?SettingsManager $settings = null
    ) {
    }

    public function recordSite(int $actorUserId, string $source, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): ?int
    {
        $recipients = array_diff($this->log->usersWithCapability(self::SITE_ADMIN_CAPABILITIES), [$actorUserId]);

        return $this->record($actorUserId, 'site', null, $source, $key, $label, $before, $after, $sensitive, $recipients);
    }

    /**
     * D-014 정리해 옮기기: one row per person, without a notice each — the
     * operator's summary row (recordSite) notifies the other site admins once.
     */
    public function recordSiteQuietly(int $actorUserId, string $source, string $key, string $label, mixed $before, mixed $after): ?int
    {
        return $this->record($actorUserId, 'site', null, $source, $key, $label, $before, $after, false, []);
    }

    /**
     * D-014: a site change the platform made by itself (an upgrade step), with
     * no signed-in actor. Every site admin gets the notice.
     */
    public function recordSiteBySystem(string $source, string $key, string $label, mixed $before, mixed $after): ?int
    {
        return $this->record(0, 'site', null, $source, $key, $label, $before, $after, false, $this->log->usersWithCapability(self::SITE_ADMIN_CAPABILITIES), true);
    }

    /** @param list<int> $extraRecipients e.g. teachers who forked a school default (phase 4) */
    public function recordSchool(int $actorUserId, int $schoolKey, string $source, string $key, string $label, mixed $before, mixed $after, array $extraRecipients = []): ?int
    {
        $admins = [];
        $stored = $this->scope->storedIdOf($schoolKey) ?? $this->schools->defaultSchool()?->id();
        if ($stored !== null) {
            foreach ($this->schools->members($stored, 500, 0) as $member) {
                if ($member->role() === SchoolRole::Admin) {
                    $admins[] = $member->userId();
                }
            }
        }
        $recipients = array_diff(array_merge($admins, $extraRecipients), [$actorUserId]);

        return $this->record($actorUserId, 'school', $this->scope->storedIdOf($schoolKey), $source, $key, $label, $before, $after, false, $recipients);
    }

    /** @return list<array{record: ChangeRecord, read: bool}> */
    public function inbox(int $userId, int $limit = 30): array
    {
        return $userId > 0 ? $this->log->inbox($userId, $limit) : [];
    }

    public function unreadCount(int $userId): int
    {
        return $userId > 0 ? $this->log->unreadCount($userId) : 0;
    }

    public function markAllRead(int $userId): void
    {
        if ($userId > 0) {
            $this->log->markAllRead($userId);
        }
    }

    /** @return list<ChangeRecord> what this admin may see: everything for site admins, else their schools */
    public function recentFor(int $userId, int $limit = 100, int $offset = 0): array
    {
        if ($this->permissions->canAny($userId, self::SITE_ADMIN_CAPABILITIES)) {
            return $this->log->recent(null, $limit, $offset);
        }

        return $this->log->recent($this->scope->adminSchoolKeysOf($userId), $limit, $offset);
    }

    public function canRevert(int $userId, ChangeRecord $record): bool
    {
        return $record->source() === 'platform'
            && $record->scope() === 'site'
            && ! $record->isSensitive()
            && $this->settings !== null
            && $this->permissions->canAny($userId, self::SITE_ADMIN_CAPABILITIES);
    }

    /** Puts a platform setting back to the value it had before this change. */
    public function revert(int $actorUserId, int $changeId): void
    {
        $record = $this->log->find($changeId);
        if ($record === null) {
            throw new DomainException('변경 기록을 찾지 못했습니다.');
        }
        if (! $this->canRevert($actorUserId, $record) || $this->settings === null) {
            throw new DomainException('이 변경은 되돌릴 수 없습니다.');
        }
        $previous = $record->before() === null ? null : json_decode($record->before(), true);
        if ($record->before() !== null && json_last_error() !== JSON_ERROR_NONE) {
            throw new DomainException('이전 값이 너무 커서 기록에서 되살릴 수 없습니다. 설정 화면에서 직접 고치세요.');
        }
        $current = $this->settings->read($record->key());
        $this->revertingFrom = $record->id();
        try {
            $this->settings->save($record->key(), $previous, $current->revision());
        } finally {
            $this->revertingFrom = null;
        }
    }

    /** @param iterable<int> $recipients */
    private function record(int $actorUserId, string $scope, ?int $schoolId, string $source, string $key, string $label, mixed $before, mixed $after, bool $sensitive, iterable $recipients, bool $system = false): ?int
    {
        if ($actorUserId < 1 && ! $system) {
            return null;
        }
        $beforeJson = $sensitive ? null : $this->encode($before);
        $afterJson = $sensitive ? null : $this->encode($after);
        if (! $sensitive && $beforeJson === $afterJson) {
            return null;
        }
        $id = $this->log->record([
            'scope' => $scope,
            'school_id' => $schoolId,
            'source' => mb_substr($source, 0, 80),
            'item_key' => mb_substr($key, 0, 120),
            'item_label' => mb_substr($label, 0, 200),
            'before_value' => $beforeJson,
            'after_value' => $afterJson,
            'is_sensitive' => $sensitive ? 1 : 0,
            'actor_user_id' => $actorUserId,
            'reverted_change_id' => $this->revertingFrom,
        ]);
        $this->log->notify($id, array_values(array_map('intval', is_array($recipients) ? $recipients : iterator_to_array($recipients))));

        return $id;
    }

    private function encode(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (! is_string($json)) {
            return null;
        }

        return strlen($json) > self::MAX_VALUE_BYTES ? mb_strcut($json, 0, self::MAX_VALUE_BYTES) : $json;
    }
}
