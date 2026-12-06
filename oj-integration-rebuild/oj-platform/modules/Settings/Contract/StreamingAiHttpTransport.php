<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Contract;

interface StreamingAiHttpTransport
{
    /** The callback receives response bytes during transfer, never an HTTP error body. */
    public function requestStream(string $method, string $url, array $headers, ?string $body,
        int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps, callable $onChunk): AiHttpResponse;
}
