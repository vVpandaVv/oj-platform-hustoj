<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Settings\Contract;

interface AiManagerCatalogReceiptStore
{
    public function has(string $key, string $catalogHash): bool;
    public function remember(string $key, string $catalogHash): void;
}
