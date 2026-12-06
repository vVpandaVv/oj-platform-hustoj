<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AI\Contract;

interface LearningChatSnapshotContextProvider extends LearningChatPageContextProvider
{
    public function resolveSnapshot(int $userId, array $selection, array $fields): ?array;
}
