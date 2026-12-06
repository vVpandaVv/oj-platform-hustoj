<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Domain;

use InvalidArgumentException;

final class LearningAssistanceSettings
{
    public function __construct(
        public readonly bool $chatEnabled = false,
        public readonly bool $repeatEnabled = false,
        public readonly bool $autoGenerate = false,
        public readonly int $threshold = 3,
        public readonly int $repeatEvery = 3,
        public readonly int $cooldownSeconds = 300,
        public readonly int $historyMinutes = 60,
        public readonly bool $restrictProblemSolutions = true,
        public readonly ChatScreenPolicy $screenPolicy = new ChatScreenPolicy()
    ) {
        if ($threshold < 2 || $threshold > 100 || $repeatEvery < 1 || $repeatEvery > 100
            || $cooldownSeconds < 30 || $cooldownSeconds > 86400
            || $historyMinutes < 5 || $historyMinutes > 1440) {
            throw new InvalidArgumentException('학습 도움 설정 범위가 올바르지 않습니다.');
        }
    }

    public function toArray(): array
    {
        return [
            'chat_enabled' => $this->chatEnabled, 'repeat_enabled' => $this->repeatEnabled,
            'auto_generate' => $this->autoGenerate, 'threshold' => $this->threshold,
            'repeat_every' => $this->repeatEvery, 'cooldown_seconds' => $this->cooldownSeconds,
            'history_minutes' => $this->historyMinutes,
            'restrict_problem_solutions' => $this->restrictProblemSolutions,
            'blocked_pages' => $this->screenPolicy->blocked, 'excluded_fields' => $this->screenPolicy->excluded,
            'guide_only_pages' => $this->screenPolicy->guideOnly,
        ];
    }
}
