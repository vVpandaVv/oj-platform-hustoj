<?php
declare(strict_types=1);
namespace OjConceptLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\{AddonRuntimeContextV1,AddonSchoolGatewayV1,AddonSchoolRuntimeContextV1};

/**
 * D-013 (Addon API 1.14): holds the school gateway handed to onReady for this
 * request. Null on older platforms; callers keep the site-wide rules.
 */
final class Schools {
    private static ?AddonRuntimeContextV1 $runtime=null;
    public static function connect(AddonRuntimeContextV1 $runtime): void {
        if('accepted'===$runtime->snapshot()->status()) self::$runtime=$runtime;
    }
    public static function ready(): bool { return self::$runtime!==null; }
    public static function gateway(): ?AddonSchoolGatewayV1 {
        return self::$runtime instanceof AddonSchoolRuntimeContextV1?self::$runtime->schools():null;
    }
    /** Tests only. */
    public static function reset(?AddonRuntimeContextV1 $runtime=null): void { self::$runtime=$runtime; }
}
