<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Contract;

/** D-013 phase 3: told after a setting was saved, so changes can be recorded. */
interface SettingsSaveObserver
{
    public function saved(string $key, mixed $before, mixed $after): void;
}
