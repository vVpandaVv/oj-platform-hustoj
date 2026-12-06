<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Jobs\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobWakeup;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobQueueReadiness;

final class LearningChatWakeup implements JobWakeup
{
    public function __construct(
        private readonly JobWakeup $background,
        private readonly JobWakeup $chat,
        private readonly JobQueueReadiness $chatQueue,
        private readonly JobQueueReadiness $backgroundQueue
    ) {}

    public function wake(): void
    {
        if ($this->chatQueue->hasReadyItems()) { $this->chat->wake(); }
        if ($this->backgroundQueue->hasReadyItems()) { $this->background->wake(); }
    }
}
