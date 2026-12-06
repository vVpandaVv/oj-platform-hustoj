<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\WordPress;

use CodingPanda\OjPlatform\Kernel\Addon\AddonPermissionBaselineStore;

/** @internal */
final class WordPressAddonPermissionBaselineStore implements AddonPermissionBaselineStore
{
    private const OPTION = 'oj_platform_addon_permission_baseline';
    private const LEDGER = 'oj_platform_addon_namespace_ledger';

    /** @var list<string> */
    private readonly array $previous;

    public function __construct()
    {
        // Read before this boot's addon validation binds new namespaces, so
        // addons installed together with this upgrade are not counted.
        $ledger = function_exists('get_option') ? get_option(self::LEDGER, []) : [];
        $this->previous = is_array($ledger) ? array_values(array_map('strval', array_keys(array_filter($ledger, 'is_string')))) : [];
    }

    public function isDone(): bool
    {
        return function_exists('get_option') && get_option(self::OPTION, '') === 'done';
    }

    public function markDone(): void
    {
        if (function_exists('update_option')) {
            update_option(self::OPTION, 'done', false);
        }
    }

    public function previouslyInstalledNamespaces(): array
    {
        return $this->previous;
    }
}
