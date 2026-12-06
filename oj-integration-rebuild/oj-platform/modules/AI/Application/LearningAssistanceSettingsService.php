<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AI\Application;

use CodingPanda\OjPlatform\Modules\AI\Domain\LearningAssistanceSettings;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSnapshot;

final class LearningAssistanceSettingsService
{
    public function __construct(private readonly SettingsManager $settings) {}

    public function snapshot(): SettingsSnapshot
    {
        return $this->settings->read('learning_assistance', (new LearningAssistanceSettings())->toArray());
    }

    public function current(): LearningAssistanceSettings
    {
        $value = $this->snapshot()->value();
        $value = is_array($value) ? $value : [];
        return new LearningAssistanceSettings(
            ($value['chat_enabled'] ?? false) === true,
            ($value['repeat_enabled'] ?? false) === true,
            ($value['auto_generate'] ?? false) === true,
            (int) ($value['threshold'] ?? 3), (int) ($value['repeat_every'] ?? 3),
            (int) ($value['cooldown_seconds'] ?? 300), (int) ($value['history_minutes'] ?? 60),
            ($value['restrict_problem_solutions'] ?? true) !== false,
            new \CodingPanda\OjPlatform\Modules\AI\Domain\ChatScreenPolicy($value['blocked_pages'] ?? [], $value['excluded_fields'] ?? [], $value['guide_only_pages'] ?? [])
        );
    }

    public function save(LearningAssistanceSettings $value, int $revision): void
    {
        $this->settings->save('learning_assistance', $value->toArray(), $revision);
    }
}
