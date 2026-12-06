<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AI\Contract;

interface LearningChatPageContextProvider
{
    /** Authorized, bounded page evidence; null means unavailable. Never accept a browser-supplied body. */
    public function resolve(int $userId, array $selection): ?array;
}
