<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use Closure;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolDefaultsService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\SchoolScope;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ContentSharingPanel;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\SchoolDefaultBanner;

/**
 * D-013 phase 6a: the account-module school services behind
 * AddonSchoolGatewayV1. One holder is shared; each addon gets its own
 * RealAddonSchoolGateway bound to "addon:<namespace>".
 *
 * @internal
 */
final class AddonSchoolServices
{
    /** @param Closure(int): string $schoolName school key → display name ('' when unknown) */
    public function __construct(
        public readonly SchoolScope $scope,
        public readonly ChangeLogService $changes,
        public readonly SchoolDefaultsService $defaults,
        public readonly ContentSharingService $sharing,
        public readonly ContentSharingPanel $sharingPanel,
        public readonly SchoolDefaultBanner $banner,
        public readonly Closure $schoolName,
        public readonly ?LearnerTeachersQuery $learnerTeachers = null
    ) {
    }

    public function gatewayFor(string $addonId, ?AddonCatalogEntry $entry, AddonCorrelationIdFactory $correlations): \CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1
    {
        $namespace = $entry !== null && $entry->isAccepted() ? $entry->manifest()?->namespace() : null;

        return $namespace === null || $namespace === ''
            ? new UnavailableAddonSchoolGateway($addonId, $correlations)
            : new RealAddonSchoolGateway($addonId, 'addon:' . $namespace, $this, $correlations);
    }
}
