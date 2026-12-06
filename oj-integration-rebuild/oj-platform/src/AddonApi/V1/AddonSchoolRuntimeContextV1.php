<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

/**
 * Optional school extension since API 1.14 (D-013 phase 6a). Addons check
 * `$context instanceof AddonSchoolRuntimeContextV1` before calling it. The
 * gateway is bound to the calling addon: every school default, change record
 * and shared item it touches belongs to that addon only.
 */
interface AddonSchoolRuntimeContextV1 extends AddonRuntimeContextV1
{
    public function schools(): AddonSchoolGatewayV1;
}
