<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonApiProblemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolDefaultV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolExceptionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSharedItemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonTeacherDefaultV1;

/**
 * D-013 phase 6a: the school gateway when the platform cannot bind one (no
 * accepted manifest, school services missing). Reads fall back to a single
 * default school, built-in values and the addon's legacy rules (null for
 * shared items); recording a change does nothing; writes throw
 * `addon_runtime_unavailable`.
 *
 * @internal
 */
final class UnavailableAddonSchoolGateway implements AddonSchoolGatewayV1
{
    public function __construct(
        private readonly string $addonId,
        private readonly AddonCorrelationIdFactory $correlations
    ) {
    }

    public function schoolKeysOf(int $userId): array { return [0]; }
    public function homeSchoolKey(int $userId): int { return 0; }
    public function isSchoolAdmin(int $userId, int $schoolKey): bool { return false; }
    public function isSiteOperator(int $userId): bool { return false; }
    public function schoolName(int $schoolKey): string { return ''; }
    public function belongsTo(int $userId, int $schoolKey): bool { return $userId > 0 && $schoolKey === 0; }

    public function recordSiteChange(int $actorUserId, string $key, string $label, mixed $before, mixed $after, bool $sensitive = false): void
    {
    }

    public function recordSchoolChange(int $actorUserId, int $schoolKey, string $key, string $label, mixed $before, mixed $after): void
    {
    }

    public function schoolDefault(string $key, int $schoolKey, mixed $builtIn): AddonSchoolDefaultV1
    {
        return new AddonSchoolDefaultV1(0, $builtIn);
    }

    public function teacherDefault(string $key, int $userId, int $schoolKey, mixed $builtIn): AddonTeacherDefaultV1
    {
        return new AddonTeacherDefaultV1($builtIn, 0, null, false, false, 0, []);
    }

    public function saveSchoolDefault(int $actorUserId, string $key, string $label, int $schoolKey, mixed $value): int { throw $this->unavailable(); }
    public function saveTeacherDefault(int $actorUserId, string $key, int $schoolKey, mixed $value): void { throw $this->unavailable(); }
    public function returnToSchoolDefault(int $actorUserId, string $key, int $schoolKey): void { throw $this->unavailable(); }
    public function restoreTeacherDefault(int $actorUserId, string $key, int $schoolKey): void { throw $this->unavailable(); }
    public function defaultForkStatus(int $actorUserId, string $key, int $schoolKey): array { return []; }
    public function teacherDefaultBannerHtml(int $userId, string $key, int $schoolKey, mixed $builtIn, string $returnPath): string { return ''; }
    public function registerShared(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null, ?int $schoolKey = null): AddonSharedItemV1 { throw $this->unavailable(); }
    public function sharedItem(string $itemType, int $itemId): ?AddonSharedItemV1 { return null; }
    public function canViewShared(int $userId, string $itemType, int $itemId): ?bool { return null; }
    public function canEditShared(int $userId, string $itemType, int $itemId): ?bool { return null; }
    public function visibleSharedIds(int $userId, string $itemType, int $limit = 200, int $offset = 0): array { return []; }
    public function sharingPanelHtml(int $viewerUserId, string $itemType, int $itemId, string $returnPath): string { return ''; }
    public function forgetShared(string $itemType, int $itemId): void {}
    public function transferShared(int $actorUserId, string $itemType, int $itemId, int $newCreatorUserId): void { throw $this->unavailable(); }

    private function unavailable(): AddonSchoolExceptionV1
    {
        return new AddonSchoolExceptionV1(new AddonApiProblemV1(
            'addon_runtime_unavailable',
            '학교 연결을 사용할 수 없습니다.',
            $this->correlations->next($this->addonId . ':school'),
            true
        ));
    }
}
