<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ContentSharingPanel;
use CodingPanda\OjPlatform\Modules\Problems\Contract\MaterialSharing;
use CodingPanda\OjPlatform\Modules\Problems\Domain\SharedMaterial;

/**
 * D-013 phase 5: connects the Problems module's material-sharing port (problem
 * books, quiz bank questions) to the account module's content sharing, with
 * owner "platform".
 */
final class PlatformMaterialSharing implements MaterialSharing
{
    private const OWNER = 'platform';

    public function __construct(
        private readonly ContentSharingService $sharing,
        private readonly ContentSharingPanel $panel,
        private readonly SchoolScope $schools
    ) {
    }

    public function find(string $itemType, int $itemId): ?SharedMaterial
    {
        $share = $this->sharing->find(self::OWNER, $itemType, $itemId);

        return $share === null ? null : $this->material($share, true);
    }

    public function register(int $creatorUserId, string $itemType, int $itemId, ?string $scope = null): SharedMaterial
    {
        return $this->material($this->sharing->register($creatorUserId, self::OWNER, $itemType, $itemId, $scope), true);
    }

    public function forget(string $itemType, int $itemId): void
    {
        $this->sharing->forget(self::OWNER, $itemType, $itemId);
    }

    public function canView(int $userId, SharedMaterial $material): bool
    {
        return $this->sharing->canView($userId, $this->share($material));
    }

    public function canEdit(int $userId, SharedMaterial $material): bool
    {
        return $this->sharing->canEdit($userId, $this->share($material));
    }

    public function schoolFilter(int $userId): ?array
    {
        if ($this->schools->isSiteOperator($userId)) {
            return null;
        }

        return [
            'member' => $this->schools->schoolKeysOf($userId),
            'managed' => $this->schools->adminSchoolKeysOf($userId),
        ];
    }

    public function renderPanel(SharedMaterial $material, int $viewerUserId, string $returnPath): string
    {
        return $this->panel->render($this->share($material), $viewerUserId, $returnPath);
    }

    private function share(SharedMaterial $material): ContentShare
    {
        return new ContentShare(
            self::OWNER,
            $material->itemType(),
            $material->itemId(),
            $material->schoolKey(),
            $material->creatorUserId(),
            $material->scope()
        );
    }

    private function material(ContentShare $share, bool $stored): SharedMaterial
    {
        return new SharedMaterial(
            $share->itemType(),
            $share->itemId(),
            $share->schoolKey(),
            $share->creatorUserId(),
            $share->scope(),
            $stored
        );
    }
}
