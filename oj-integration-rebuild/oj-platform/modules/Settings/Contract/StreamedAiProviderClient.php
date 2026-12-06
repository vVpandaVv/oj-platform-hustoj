<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Contract;

use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;

interface StreamedAiProviderClient
{
    /** Native streamed transport; return only a complete response for domain validation. */
    public function generateStreamed(AiProviderProfile $profile, array $messages, int $maxOutputTokens, ?array $schema, array $options): array;
}
