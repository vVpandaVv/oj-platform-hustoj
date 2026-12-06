<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonApiProblemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolDefaultV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSharedItemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonTeacherDefaultV1;
use CodingPanda\OjPlatform\AddonApi\V1\Internal\ValueValidator;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * D-013 phase 6a: AddonSchoolGatewayV1 for one addon. The owner
 * ("addon:<namespace>") comes from the addon's accepted manifest and is never
 * taken from the addon, so an addon can only read and write its own school
 * defaults, change records and shared items.
 *
 * @internal
 */
final class RealAddonSchoolGateway implements AddonSchoolGatewayV1, \CodingPanda\OjPlatform\AddonApi\V1\AddonLearnerTeachersV1
{
    private const KEY_LENGTH = 120;
    private const ITEM_TYPE_LENGTH = 60;
    private const MAX_PAGE = 500;

    public function __construct(
        private readonly string $addonId,
        private readonly string $owner,
        private readonly AddonSchoolServices $services,
        private readonly AddonCorrelationIdFactory $correlations
    ) {
    }

    public function learnerTeacherIds(int $learnerUserId): array
    {
        $this->userId($learnerUserId);
        if ($this->services->learnerTeachers === null) {
            return [];
        }

        return $this->run(fn (): array => $this->services->learnerTeachers->teachersOf($learnerUserId));
    }

    public function schoolKeysOf(int $userId): array
    {
        $this->userId($userId);

        return $this->run(fn (): array => array_values(array_map('intval', $this->services->scope->schoolKeysOf($userId))));
    }

    public function homeSchoolKey(int $userId): int
    {
        $this->userId($userId);

        return $this->run(fn (): int => $this->services->scope->homeSchoolKey($userId));
    }

    public function isSchoolAdmin(int $userId, int $schoolKey): bool
    {
        $this->userId($userId);
        $this->schoolKey($schoolKey);

        return $userId > 0 && $this->run(fn (): bool => $this->services->scope->administers($userId, $schoolKey));
    }

    public function isSiteOperator(int $userId): bool
    {
        $this->userId($userId);

        return $userId > 0 && $this->run(fn (): bool => $this->services->scope->isSiteOperator($userId));
    }

    public function schoolName(int $schoolKey): string
    {
        $this->schoolKey($schoolKey);

        return $this->run(fn (): string => (string) ($this->services->schoolName)($schoolKey));
    }

    public function belongsTo(int $userId, int $schoolKey): bool
    {
        $this->userId($userId);
        $this->schoolKey($schoolKey);

        return $userId > 0 && $this->run(fn (): bool => $this->services->scope->belongsTo($userId, $schoolKey));
    }

    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->key($key);
        ValueValidator::label($label);
        if (! $sensitive) {
            $this->value($before, 'before');
            $this->value($after, 'after');
        }
        $this->run(fn () => $this->services->changes->recordSite($actorUserId, $this->owner, $key, $label, $sensitive ? null : $before, $sensitive ? null : $after, $sensitive));
    }

    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->schoolKey($schoolKey);
        $this->key($key);
        ValueValidator::label($label);
        $this->value($before, 'before');
        $this->value($after, 'after');
        $this->run(fn () => $this->services->changes->recordSchool($actorUserId, $schoolKey, $this->owner, $key, $label, $before, $after));
    }

    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): AddonSchoolDefaultV1
    {
        $this->key($key);
        $this->schoolKey($schoolKey);
        $this->value($builtIn, 'builtIn');
        $row = $this->run(fn (): array => $this->services->defaults->schoolValue($this->owner, $key, $schoolKey, $builtIn));

        return new AddonSchoolDefaultV1($row['revision'], $row['value']);
    }

    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): AddonTeacherDefaultV1
    {
        $this->key($key);
        $this->userId($userId);
        $this->schoolKey($schoolKey);
        $this->value($builtIn, 'builtIn');
        $state = $this->run(fn () => $this->services->defaults->stateFor($this->owner, $key, $userId, $schoolKey, $builtIn));

        return new AddonTeacherDefaultV1(
            $state->schoolValue(),
            $state->schoolRevision(),
            $state->ownValue(),
            $state->hasOwn(),
            $state->usingOwn(),
            $state->baseRevision(),
            $state->changedKeys(),
            $state->ownUpdatedAt()
        );
    }

    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->key($key);
        ValueValidator::label($label);
        $this->schoolKey($schoolKey);
        $this->value($value, 'value');

        return $this->run(fn (): int => $this->services->defaults->saveSchoolValue($actorUserId, $this->owner, $key, $label, $schoolKey, $value));
    }

    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->key($key);
        $this->schoolKey($schoolKey);
        $this->value($value, 'value');
        $this->run(fn () => $this->services->defaults->saveOwnValue($actorUserId, $this->owner, $key, $schoolKey, $value));
    }

    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->key($key);
        $this->schoolKey($schoolKey);
        $this->run(fn () => $this->services->defaults->returnToSchool($actorUserId, $this->owner, $key, $schoolKey));
    }

    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->key($key);
        $this->schoolKey($schoolKey);
        $this->run(fn () => $this->services->defaults->restoreOwn($actorUserId, $this->owner, $key, $schoolKey));
    }

    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->key($key);
        $this->schoolKey($schoolKey);

        return array_map(
            static fn (array $row): array => [
                'userId' => (int) $row['user_id'],
                'baseRevision' => (int) $row['base_revision'],
                'changedKeys' => array_values(array_map('strval', $row['changed_keys'])),
                'updatedAt' => (string) $row['updated_at'],
            ],
            $this->run(fn (): array => $this->services->defaults->forkStatus($actorUserId, $this->owner, $key, $schoolKey))
        );
    }

    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string
    {
        $this->userId($userId);
        $this->key($key);
        $this->schoolKey($schoolKey);
        $this->value($builtIn, 'builtIn');
        ValueValidator::sameSitePath($returnPath);

        return $this->run(function () use ($userId, $key, $schoolKey, $builtIn, $returnPath): string {
            if ($userId < 1 || ! $this->services->scope->belongsTo($userId, $schoolKey)) {
                return '';
            }

            return $this->services->banner->render(
                $this->services->defaults->stateFor($this->owner, $key, $userId, $schoolKey, $builtIn),
                $this->owner,
                $key,
                $schoolKey,
                $returnPath
            );
        });
    }

    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): AddonSharedItemV1
    {
        ValueValidator::positiveUserId($creatorUserId, 'creatorUserId');
        $this->item($itemType, $itemId);
        if ($scope !== null) {
            ValueValidator::oneOf($scope, AddonSharedItemV1::SCOPES, 'scope');
        }
        if ($schoolKey !== null) {
            $this->schoolKey($schoolKey);
        }

        return $this->shared($this->run(fn (): ContentShare => $this->services->sharing->register($creatorUserId, $this->owner, $itemType, $itemId, $scope, $schoolKey)));
    }

    public function sharedItem(string $itemType, int $itemId): ?AddonSharedItemV1
    {
        $this->item($itemType, $itemId);
        $share = $this->find($itemType, $itemId);

        return $share === null ? null : $this->shared($share);
    }

    public function canViewShared(int $userId, string $itemType, int $itemId): ?bool
    {
        $this->userId($userId);
        $this->item($itemType, $itemId);
        $share = $this->find($itemType, $itemId);
        if ($share === null) {
            return null;
        }
        // Signed-out visitors count as default-school members in SchoolScope; give them site-shared items only.
        if ($userId < 1) {
            return $share->scope() === ContentShare::SITE;
        }

        return $this->run(fn (): bool => $this->services->sharing->canView($userId, $share));
    }

    public function canEditShared(int $userId, string $itemType, int $itemId): ?bool
    {
        $this->userId($userId);
        $this->item($itemType, $itemId);
        $share = $this->find($itemType, $itemId);

        return $share === null ? null : $userId > 0 && $this->run(fn (): bool => $this->services->sharing->canEdit($userId, $share));
    }

    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array
    {
        $this->userId($userId);
        ValueValidator::storageKey($itemType, 'itemType', self::ITEM_TYPE_LENGTH);
        if ($limit < 1 || $limit > self::MAX_PAGE) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: limit');
        }
        if ($offset < 0) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: offset');
        }
        if ($userId < 1) {
            return [];
        }

        return $this->run(fn (): array => array_values(array_map('intval', $this->services->sharing->visibleItemIds($userId, $this->owner, $itemType, $limit, $offset))));
    }

    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string
    {
        $this->userId($viewerUserId);
        $this->item($itemType, $itemId);
        ValueValidator::sameSitePath($returnPath);
        $share = $this->find($itemType, $itemId);

        return $share === null ? '' : $this->run(fn (): string => $this->services->sharingPanel->render($share, $viewerUserId, $returnPath));
    }

    public function forgetShared(string $itemType, int $itemId): void
    {
        $this->item($itemType, $itemId);
        $this->run(fn () => $this->services->sharing->forget($this->owner, $itemType, $itemId));
    }

    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void
    {
        ValueValidator::positiveUserId($actorUserId, 'actorUserId');
        $this->item($itemType, $itemId);
        ValueValidator::positiveUserId($newCreatorUserId, 'newCreatorUserId');
        $share = $this->find($itemType, $itemId);
        if ($share === null) {
            throw $this->failure('addon_access_denied', '공유 자료로 등록되지 않은 항목입니다.', false);
        }
        $this->run(fn () => $this->services->sharing->transfer($actorUserId, $share, $newCreatorUserId));
    }

    private function find(string $itemType, int $itemId): ?ContentShare
    {
        return $this->run(fn (): ?ContentShare => $this->services->sharing->find($this->owner, $itemType, $itemId));
    }

    private function shared(ContentShare $share): AddonSharedItemV1
    {
        return new AddonSharedItemV1($share->itemType(), $share->itemId(), $share->schoolKey(), $share->creatorUserId(), $share->scope());
    }

    /**
     * Platform refusals become `addon_access_denied` with the platform's
     * user-facing message; anything else is `addon_runtime_unavailable`.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function run(callable $call): mixed
    {
        try {
            return $call();
        } catch (DomainException $error) {
            throw $this->failure('addon_access_denied', $error->getMessage(), false, $error);
        } catch (Throwable $error) {
            throw $this->failure('addon_runtime_unavailable', '학교 정보를 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.', true, $error);
        }
    }

    private function failure(string $code, string $message, bool $retryable, ?Throwable $previous = null): AddonSchoolExceptionV1
    {
        $message = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message));
        if ($message === '' || preg_match('//u', $message) !== 1) {
            $message = '요청을 처리할 수 없습니다.';
        }

        return new AddonSchoolExceptionV1(
            new AddonApiProblemV1($code, mb_substr($message, 0, 500), $this->correlations->next($this->addonId . ':school'), $retryable),
            $previous
        );
    }

    private function key(string $key): void
    {
        ValueValidator::storageKey($key, 'key', self::KEY_LENGTH);
    }

    private function item(string $itemType, int $itemId): void
    {
        ValueValidator::storageKey($itemType, 'itemType', self::ITEM_TYPE_LENGTH);
        ValueValidator::positiveUserId($itemId, 'itemId');
    }

    private function userId(int $userId): void
    {
        if ($userId < 0) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: userId');
        }
    }

    private function schoolKey(int $schoolKey): void
    {
        if ($schoolKey < 0) {
            throw new InvalidArgumentException('Addon API 값이 올바르지 않습니다: schoolKey');
        }
    }

    private function value(mixed $value, string $field): void
    {
        ValueValidator::jsonEncodable($value, $field, ValueValidator::SCHOOL_VALUE_BYTES);
    }
}
