<?php
declare(strict_types=1);

namespace EduGames\Addon\AiModelLab;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1;

/**
 * Holds the AddonRuntimeContextV1 handed to this addon's onReady() callback
 * for the lifetime of the current request. Every WordPress request reboots
 * the platform (and re-runs onReady) from scratch, so a static property is
 * enough — no cross-request persistence is needed or attempted here.
 *
 * Mirrors teaching-tools' Addon\Seating\Runtime_Bridge pattern exactly.
 */
final class Runtime_Bridge {
    private static ?AddonRuntimeContextV1 $runtime = null;

    public static function connect(AddonRuntimeContextV1 $runtime): void {
        if ('accepted' === $runtime->snapshot()->status()) {
            self::$runtime = $runtime;
        }
    }

    public static function assessment_workflow(): ?object {
        return self::$runtime && method_exists(self::$runtime, 'assessmentWorkflow') ? self::$runtime->assessmentWorkflow() : null;
    }
    public static function participation(): ?object {
        return self::$runtime && method_exists(self::$runtime, 'participation') ? self::$runtime->participation() : null;
    }

    public static function contexts(): ?AddonContextGatewayV1 {
        return self::$runtime?->contexts();
    }

    /**
     * D-013 (Addon API 1.14): school defaults, teacher versions and the
     * change log. Null on older platforms; callers keep the global rules.
     */
    public static function schools(): ?AddonSchoolGatewayV1 {
        return self::$runtime instanceof AddonSchoolRuntimeContextV1 ? self::$runtime->schools() : null;
    }

    /** Tests only: replaces the connected runtime for one scenario. */
    public static function reset(?AddonRuntimeContextV1 $runtime = null): void {
        self::$runtime = $runtime;
    }

    public static function roster_gateway(): ?AddonAssignmentRosterGatewayV1 {
        $contexts = self::contexts();

        return $contexts instanceof AddonAssignmentRosterGatewayV1 ? $contexts : null;
    }
}
