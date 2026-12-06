<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Application;

use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobAccessRule;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobAccessContext;

final class LearningChatJobAccessRule implements JobAccessRule
{
    public function policyKeys(): array { return ['ai_feedback.learning_chat']; }
    public function policyVersion(): string { return '1'; }
    public function canView(int $userId, JobAccessContext $job): bool { return $userId === $job->createdByUserId(); }
    public function canControl(int $userId, JobAccessContext $job): bool { return $this->canView($userId, $job); }
}
