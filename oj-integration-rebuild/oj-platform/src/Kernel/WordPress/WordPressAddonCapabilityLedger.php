<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\WordPress;

use CodingPanda\OjPlatform\Kernel\Addon\AddonCapabilityLedger;

/** @internal */
final class WordPressAddonCapabilityLedger implements AddonCapabilityLedger
{
    private const OPTION = 'oj_platform_addon_capability_ledger';

    public function all(): array
    {
        $value = function_exists('get_option') ? get_option(self::OPTION, []) : [];
        if (! is_array($value)) {
            return [];
        }
        $rows = [];
        foreach ($value as $file => $row) {
            if (! is_array($row) || ! is_string($row['addon'] ?? null)) {
                continue;
            }
            $levels = [];
            foreach ((array) ($row['levels'] ?? []) as $level => $capabilities) {
                $levels[(string) $level] = array_values(array_map('strval', (array) $capabilities));
            }
            $rows[(string) $file] = ['addon' => $row['addon'], 'label' => (string) ($row['label'] ?? $row['addon']), 'levels' => $levels];
        }

        return $rows;
    }

    public function remember(string $pluginFile, string $addon, string $label, array $levels): void
    {
        $rows = $this->all();
        $row = ['addon' => $addon, 'label' => $label, 'levels' => $levels];
        if (($rows[$pluginFile] ?? null) === $row) {
            return;
        }
        $rows[$pluginFile] = $row;
        $this->write($rows);
    }

    public function forget(string $pluginFile): void
    {
        $rows = $this->all();
        if (! isset($rows[$pluginFile])) {
            return;
        }
        unset($rows[$pluginFile]);
        $this->write($rows);
    }

    /** @param array<string, mixed> $rows */
    private function write(array $rows): void
    {
        if (function_exists('update_option')) {
            // Read on every boot (remember()), so keep it autoloaded.
            update_option(self::OPTION, $rows, true);
        }
    }
}
