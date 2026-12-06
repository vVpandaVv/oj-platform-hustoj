<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Contract;

interface PluginBackups
{
    public const MAX_BYTES = 8388608;
    public function available(): bool;
    public function allowed(): bool;
    public function choices(): array;
    public function download(array $plugins): string;
    public function recover(string $file, int $actor, ?string $confirmation): array;
}
