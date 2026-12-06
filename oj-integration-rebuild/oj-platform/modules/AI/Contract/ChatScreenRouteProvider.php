<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AI\Contract;
interface ChatScreenRouteProvider
{
    public function matchesScreen(string $pageKey, string $path): bool;
}
