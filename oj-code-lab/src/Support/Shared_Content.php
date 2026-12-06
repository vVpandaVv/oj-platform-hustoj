<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Support;

use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSharedItemV1;
use OjCodeLab\Addon\Runtime_Bridge;
use Throwable;

/**
 * D-013 (Addon API 1.14) school gateway access for the code lab's shared
 * content — recommended datasets ("dataset", id = dataset row id) and
 * project templates ("template", id = internal project id) — and the site
 * change log for the Kaggle credentials. Every method answers "not
 * available" (null / '' / no-op) on older platforms so callers keep the
 * pre-1.14 rules. Gateway failures never open access: permission questions
 * answer false, not null.
 */
final class Shared_Content {
    public const DATASET = 'dataset';
    public const TEMPLATE = 'template';

    private static ?AddonSchoolGatewayV1 $override = null;
    private static bool $overridden = false;

    /** Test seam: use this gateway (null = an older platform) instead of the runtime. */
    public static function use_gateway(?AddonSchoolGatewayV1 $gateway): void {
        self::$override = $gateway;
        self::$overridden = true;
    }

    public static function gateway(): ?AddonSchoolGatewayV1 {
        if (self::$overridden) {
            return self::$override;
        }
        try {
            return Runtime_Bridge::schools();
        } catch (Throwable) {
            return null;
        }
    }

    public static function available(): bool {
        return null !== self::gateway();
    }

    public static function item(string $type, int $id): ?AddonSharedItemV1 {
        $gateway = self::gateway();
        if (null === $gateway || $id <= 0) {
            return null;
        }
        try {
            return $gateway->sharedItem($type, $id);
        } catch (Throwable) {
            return null;
        }
    }

    /** True/false for registered items, null for legacy items or older platforms. */
    public static function can_edit(string $type, int $id, int $user_id): ?bool {
        $gateway = self::gateway();
        if (null === $gateway || $id <= 0) {
            return null;
        }
        try {
            return $gateway->canEditShared($user_id, $type, $id);
        } catch (Throwable) {
            return false;
        }
    }

    /** True/false for registered items, null for legacy items or older platforms. */
    public static function can_view(string $type, int $id, int $user_id): ?bool {
        $gateway = self::gateway();
        if (null === $gateway || $id <= 0) {
            return null;
        }
        try {
            return $gateway->canViewShared($user_id, $type, $id);
        } catch (Throwable) {
            return false;
        }
    }

    /** Registers a new item (default scope 학교 내부). Failure leaves it under the legacy rule. */
    public static function register(int $creator_user_id, string $type, int $id): void {
        $gateway = self::gateway();
        if (null === $gateway || $creator_user_id <= 0 || $id <= 0) {
            return;
        }
        try {
            $gateway->registerShared($creator_user_id, $type, $id);
        } catch (Throwable) {
            // Legacy rule (creator column) still applies.
        }
    }

    public static function forget(string $type, int $id): void {
        $gateway = self::gateway();
        if (null === $gateway || $id <= 0) {
            return;
        }
        try {
            $gateway->forgetShared($type, $id);
        } catch (Throwable) {
            // Nothing else to clean up.
        }
    }

    /**
     * Registered ids of this type the user may open (newest first).
     *
     * @return list<int>
     */
    public static function visible_ids(int $user_id, string $type, int $max = 1000): array {
        $gateway = self::gateway();
        if (null === $gateway || $user_id <= 0) {
            return array();
        }
        $ids = array();
        try {
            for ($offset = 0; $offset < $max; $offset += 500) {
                $page = $gateway->visibleSharedIds($user_id, $type, 500, $offset);
                foreach ($page as $id) {
                    $ids[] = (int) $id;
                }
                if (count($page) < 500) {
                    break;
                }
            }
        } catch (Throwable) {
            return $ids;
        }
        return $ids;
    }

    public static function panel(int $viewer_user_id, string $type, int $id, string $return_path): string {
        $gateway = self::gateway();
        if (null === $gateway || $viewer_user_id <= 0 || $id <= 0) {
            return '';
        }
        try {
            return $gateway->sharingPanelHtml($viewer_user_id, $type, $id, $return_path);
        } catch (Throwable) {
            return '';
        }
    }

    /** Site policy change record (운영 › 변경 기록); a no-op on older platforms. */
    public static function record_site_change(int $actor_user_id, string $key, string $label, mixed $before, mixed $after, bool $sensitive): void {
        $gateway = self::gateway();
        if (null === $gateway || $actor_user_id <= 0) {
            return;
        }
        try {
            $gateway->recordSiteChange($actor_user_id, $key, $label, $before, $after, $sensitive);
        } catch (Throwable) {
            // The setting is saved; the record is best effort.
        }
    }
}
