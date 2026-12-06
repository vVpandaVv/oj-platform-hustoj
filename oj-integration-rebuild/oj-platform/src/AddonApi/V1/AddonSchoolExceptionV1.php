<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

use RuntimeException;
use Throwable;

/**
 * Thrown by AddonSchoolGatewayV1 (API 1.14). `problem()->code()` is
 * `addon_access_denied` when the platform refused the request (its message is
 * safe to show to the user) or `addon_runtime_unavailable` when the school
 * runtime is missing or failed (retryable).
 */
final class AddonSchoolExceptionV1 extends RuntimeException
{
    public function __construct(private readonly AddonApiProblemV1 $problem, ?Throwable $previous = null)
    {
        parent::__construct($problem->message(), 0, $previous);
    }

    public function problem(): AddonApiProblemV1
    {
        return $this->problem;
    }
}
