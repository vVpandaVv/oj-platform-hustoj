<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Support;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

/**
 * Single source of truth for this addon's manifest capability keys, mirroring
 * focus-tracker's Support\Capabilities. OJ Platform maps each declared key to
 * a real WordPress capability once the manifest is accepted.
 *
 * D-012: every check uses only the addon capabilities granted on the OJ
 * console addon permission screen; WordPress administrators get no bypass.
 */
final class Capabilities {
    public const USE = 'oj_code_lab_use';
    public const REVIEW = 'oj_code_lab_review';
    public const MANAGE_DATASETS = 'oj_code_lab_manage_datasets';
    public const SETTINGS = 'oj_code_lab_settings';
    public const PROJECTS = 'oj_code_lab_projects';

    /**
     * Project authoring, assignment and grading; every class/group action is
     * still re-authorized through the Context Gateway.
     */
    public static function can_manage_projects(): bool {
        return self::current_user_can(self::PROJECTS);
    }

    /** Operator (관리) level: read and edit every teacher's project templates. */
    public static function is_admin(): bool {
        return self::current_user_can(self::SETTINGS);
    }

    public static function can_use(): bool {
        return self::current_user_can(self::USE);
    }

    public static function can_review(): bool {
        return self::current_user_can(self::REVIEW);
    }

    public static function can_manage_datasets(): bool {
        return self::current_user_can(self::MANAGE_DATASETS);
    }

    /**
     * Gate for every handler the settings page uses (read, save, clear):
     * current_user_can(oj_addon_oj_code_lab_settings).
     */
    public static function can_manage_settings(): bool {
        return self::current_user_can(self::SETTINGS);
    }

    private static function current_user_can(string $declared_key): bool {
        return is_user_logged_in()
            && class_exists(AddonCapabilityKeyV1::class)
            && current_user_can(AddonCapabilityKeyV1::wordpress($declared_key));
    }
}
