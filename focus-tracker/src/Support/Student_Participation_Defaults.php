<?php
declare(strict_types=1);

namespace FocusTracker\Support;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

/**
 * D-012: tracking participation is granted only on the OJ console addon
 * permission screen. This class no longer grants or revokes any capability; it
 * only declares the participation key as unprivileged for account protection.
 */
final class Student_Participation_Defaults {
    public static function register(): void {
        add_filter('oj_platform_unprivileged_addon_capabilities', array(__CLASS__, 'unprivileged_capabilities'));
    }

    /** This participation gate grants no account-management privilege. */
    public static function unprivileged_capabilities(array $keys): array {
        if (class_exists(AddonCapabilityKeyV1::class)) {
            $keys[] = AddonCapabilityKeyV1::wordpress(Capabilities::PARTICIPATE);
        }
        return array_values(array_unique($keys));
    }
}
