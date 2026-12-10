<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Settings\Contract\AiManagerCatalogReceiptStore;

final class WordPressAiManagerCatalogReceiptStore implements AiManagerCatalogReceiptStore
{
    public function has(string $key, string $catalogHash): bool
    {
        return get_transient('ojp_ai_catalog_' . $key) === $catalogHash;
    }

    public function remember(string $key, string $catalogHash): void
    {
        set_transient('ojp_ai_catalog_' . $key, $catalogHash, 300);
    }
}
