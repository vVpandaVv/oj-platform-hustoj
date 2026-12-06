<?php
declare(strict_types=1);

namespace EduGames\Support;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

/**
 * Single source of truth for this addon's manifest capability keys. OJ
 * Platform stores the corresponding WordPress capability through the public
 * AddonCapabilityKeyV1 mapper.
 */
final class Capabilities {
    public const PLAY = 'edu_games_play';
    public const MANAGE = 'edu_games_manage';
    /** Operator (관리) level: realtime settings, record deletion, all teachers' data. */
    public const ADMIN = 'edu_games_admin';

    public static function can_play(): bool {
        return is_user_logged_in()
            && class_exists(AddonCapabilityKeyV1::class)
            && current_user_can(AddonCapabilityKeyV1::wordpress(self::PLAY));
    }

    public static function can_manage(): bool {
        return class_exists(AddonCapabilityKeyV1::class)
            && current_user_can(AddonCapabilityKeyV1::wordpress(self::MANAGE));
    }

    public static function can_admin(): bool {
        return class_exists(AddonCapabilityKeyV1::class)
            && current_user_can(AddonCapabilityKeyV1::wordpress(self::ADMIN));
    }

    /**
     * Who may preview a closed/hidden game (bypassing Game_Visibility):
     * holders of the addon manage capability granted on the addon
     * permission screen (D-012).
     */
    public static function can_preview_closed(): bool {
        return self::can_manage();
    }
}
