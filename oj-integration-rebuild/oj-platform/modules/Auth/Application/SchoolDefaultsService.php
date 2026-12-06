<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolDefaultsRepository;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\TeacherDefaultState;
use DomainException;

/**
 * D-013 phase 4: school-common teaching defaults with teacher forks.
 *
 * - A school admin saves the school default; every save bumps its revision,
 *   is recorded in the change log and notifies the school's other admins and
 *   every teacher currently using their own version.
 * - A teacher who saves gets their own version, recording which school
 *   revision it was forked from. The school default is untouched.
 * - "학교 기본값으로 돌아가기" makes the teacher follow the school again; their
 *   version is kept and "이전 내 버전 다시 쓰기" brings it back.
 * - Nothing is overwritten automatically.
 *
 * Owners are e.g. "platform" or "addon:<namespace>"; values are JSON-encodable.
 */
final class SchoolDefaultsService
{
    private const MAX_BYTES = 262144;

    public function __construct(
        private readonly SchoolDefaultsRepository $store,
        private readonly SchoolScope $schools,
        private readonly ChangeLogService $changes
    ) {
    }

    /** @return array{revision: int, value: mixed} revision 0 = never saved, value = $builtIn */
    public function schoolValue(string $owner, string $key, int $schoolKey, mixed $builtIn = null): array
    {
        $row = $this->store->findDefault($owner, $key, $schoolKey);

        return $row === null
            ? ['revision' => 0, 'value' => $builtIn]
            : ['revision' => $row['revision'], 'value' => $this->decode($row['value'], $builtIn)];
    }

    public function saveSchoolValue(int $actorUserId, string $owner, string $key, string $label, int $schoolKey, mixed $value): int
    {
        if (! $this->schools->administers($actorUserId, $schoolKey)) {
            throw new DomainException('학교 기본값은 그 학교의 학교 관리자만 바꿀 수 있습니다.');
        }
        $current = $this->schoolValue($owner, $key, $schoolKey);
        $revision = $current['revision'] + 1;
        $this->store->saveDefault($owner, $key, $schoolKey, $revision, $this->encode($value), $actorUserId);
        $forkers = array_map(static fn (array $variant): int => $variant['user_id'], $this->store->activeVariants($owner, $key, $schoolKey));
        $this->changes->recordSchool($actorUserId, $schoolKey, $owner, $key, $label . ' 학교 기본값 v' . $revision, $current['value'], $value, $forkers);

        return $revision;
    }

    public function stateFor(string $owner, string $key, int $userId, int $schoolKey, mixed $builtIn = null): TeacherDefaultState
    {
        $school = $this->schoolValue($owner, $key, $schoolKey, $builtIn);
        $variant = $userId > 0 ? $this->store->findVariant($owner, $key, $schoolKey, $userId) : null;
        if ($variant === null) {
            return new TeacherDefaultState($school['value'], $school['revision'], null, false, false, 0, [], '');
        }
        $own = $this->decode($variant['value'], null);

        return new TeacherDefaultState(
            $school['value'],
            $school['revision'],
            $own,
            true,
            $variant['active'],
            $variant['base_revision'],
            $this->changedKeys($school['value'], $own),
            $variant['updated_at']
        );
    }

    public function effectiveValue(string $owner, string $key, int $userId, int $schoolKey, mixed $builtIn = null): mixed
    {
        return $this->stateFor($owner, $key, $userId, $schoolKey, $builtIn)->effectiveValue();
    }

    /** Saving as a teacher creates (or updates) their own version; the school default is untouched. */
    public function saveOwnValue(int $actorUserId, string $owner, string $key, int $schoolKey, mixed $value): void
    {
        $this->assertMember($actorUserId, $schoolKey);
        $school = $this->schoolValue($owner, $key, $schoolKey);
        $variant = $this->store->findVariant($owner, $key, $schoolKey, $actorUserId);
        // Editing an active version keeps its fork point; a new or re-started fork starts from today's school revision.
        $base = $variant !== null && $variant['active'] ? $variant['base_revision'] : $school['revision'];
        $this->store->saveVariant($owner, $key, $schoolKey, $actorUserId, $base, $this->encode($value), true);
    }

    public function returnToSchool(int $actorUserId, string $owner, string $key, int $schoolKey): void
    {
        $this->assertMember($actorUserId, $schoolKey);
        if ($this->store->findVariant($owner, $key, $schoolKey, $actorUserId) !== null) {
            $this->store->setVariantActive($owner, $key, $schoolKey, $actorUserId, false);
        }
    }

    public function restoreOwn(int $actorUserId, string $owner, string $key, int $schoolKey): void
    {
        $this->assertMember($actorUserId, $schoolKey);
        $variant = $this->store->findVariant($owner, $key, $schoolKey, $actorUserId);
        if ($variant === null) {
            throw new DomainException('되살릴 내 버전이 없습니다.');
        }
        $this->store->setVariantActive($owner, $key, $schoolKey, $actorUserId, true);
    }

    /**
     * For school admins: who uses their own version and what they changed.
     *
     * @return list<array{user_id: int, base_revision: int, changed_keys: list<string>, updated_at: string}>
     */
    public function forkStatus(int $actorUserId, string $owner, string $key, int $schoolKey): array
    {
        if (! $this->schools->administers($actorUserId, $schoolKey)) {
            throw new DomainException('분기 현황은 학교 관리자만 볼 수 있습니다.');
        }
        $school = $this->schoolValue($owner, $key, $schoolKey);
        $status = [];
        foreach ($this->store->activeVariants($owner, $key, $schoolKey) as $variant) {
            $status[] = [
                'user_id' => $variant['user_id'],
                'base_revision' => $variant['base_revision'],
                'changed_keys' => $this->changedKeys($school['value'], $this->decode($variant['value'], null)),
                'updated_at' => $variant['updated_at'],
            ];
        }

        return $status;
    }

    private function assertMember(int $actorUserId, int $schoolKey): void
    {
        if ($actorUserId < 1 || ! $this->schools->belongsTo($actorUserId, $schoolKey)) {
            throw new DomainException('소속 학교의 설정만 내 버전으로 바꿀 수 있습니다.');
        }
    }

    /** @return list<string> */
    private function changedKeys(mixed $school, mixed $own): array
    {
        if (! is_array($school) || ! is_array($own)) {
            return $school === $own ? [] : ['*'];
        }
        $changed = [];
        foreach (array_unique(array_merge(array_keys($school), array_keys($own))) as $key) {
            if (($school[$key] ?? null) !== ($own[$key] ?? null)) {
                $changed[] = (string) $key;
            }
        }

        return $changed;
    }

    private function encode(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            throw new DomainException('저장할 수 없는 값입니다.');
        }
        if (strlen($json) > self::MAX_BYTES) {
            throw new DomainException('설정 값이 너무 큽니다.');
        }

        return $json;
    }

    private function decode(string $json, mixed $fallback): mixed
    {
        $value = json_decode($json, true);

        return json_last_error() === JSON_ERROR_NONE ? $value : $fallback;
    }
}
