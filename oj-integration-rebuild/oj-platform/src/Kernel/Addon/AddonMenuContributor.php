<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\MenuDefinition;
use CodingPanda\OjPlatform\Modules\PublicUi\Domain\PublicMenuEntry;

/** @internal */
final class AddonMenuContributor
{
    private const PUBLIC_MENU_LEVEL = 2;

    /**
     * @param DefinitionRegistry<MenuDefinition> $menus
     */
    public function __construct(
        private readonly DefinitionRegistry $menus,
        private readonly AddonPublicMenuContributions $publicMenus
    ) {
    }

    /**
     * D-010: sidebar heading for addon items under core groups that also hold
     * core items, so addon tools read as their own group.
     */
    private const SECTIONS = [
        'classes' => '수업 도구',
        'operations' => '애드온',
    ];

    public function contribute(AddonManifest $manifest): void
    {
        foreach ($manifest->consoleMenus() as $menu) {
            // The sidebar shows the menu exactly where the addon declares it.
            // The platform never moves it (D-011): what the code says is what
            // the console shows.
            $anchor = $menu->anchor();
            $this->menus->register(new MenuDefinition(
                $menu->key(),
                $menu->label(),
                $anchor,
                $menu->route(),
                null,
                [
                    'oj_access_console',
                    AddonCapabilityKeys::capabilityKey($menu->capability()),
                ],
                $menu->order(),
                'all_capabilities',
                [],
                self::SECTIONS[$anchor] ?? null,
                $menu->icon(),
                $menu->fallbackForNativeMenu()
            ));
        }

        foreach ($manifest->publicMenus() as $menu) {
            $parent = $menu->parent();
            // Before D-011 every activity addon sat under learning_support, and
            // saved public-menu settings may still put it there. Settings
            // migration may move such a saved copy to the declared parent once.
            $legacyParent = $parent !== 'learning_support' ? 'learning_support' : null;
            $this->publicMenus->add(new PublicMenuEntry(
                $menu->key(),
                $menu->label(),
                self::PUBLIC_MENU_LEVEL,
                $parent,
                $menu->route(),
                null,
                $menu->scope(),
                $menu->order(),
                $menu->mobile() ? 'primary' : 'more',
                $menu->defaultEnabled()
            ), AddonCapabilityKeys::capabilityKey($menu->capability()), $legacyParent);
        }
    }
}
