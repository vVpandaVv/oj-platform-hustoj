<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Contract;

use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;

/** Internal chat transport; structured feedback and addon contracts stay separate. */
interface TextAiProviderClient
{
    /** @return array{text:string} */
    public function generateText(AiProviderProfile $profile, array $messages, int $maxOutputTokens, array $options = [], ?callable $onDelta = null): array;
}
