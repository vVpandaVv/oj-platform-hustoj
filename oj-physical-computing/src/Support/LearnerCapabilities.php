<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Support;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

/** D-012: grants come only from the addon permission screen; this only marks the learner capability as unprivileged for account protection. */
final class LearnerCapabilities
{
    public static function register(): void
    {
        add_filter('oj_platform_unprivileged_addon_capabilities', static function (array $keys): array {
            if (class_exists(AddonCapabilityKeyV1::class)) { $keys[] = AddonCapabilityKeyV1::wordpress('oj_physical_computing_learn'); }
            return array_values(array_unique($keys));
        });
    }
}
