<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\PublicUi\Contract;

interface LearningAssistanceWidgetProvider
{
    public function render(string $path): string;
}
