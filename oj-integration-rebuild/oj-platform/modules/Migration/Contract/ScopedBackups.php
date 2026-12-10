<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Contract;

interface ScopedBackups
{
    public function choices(int $actor): array;
    /** @return array{path:string,filename:string,bytes:int,cleanup:\Closure} */
    /** $encrypted=false returns a plain ZIP (manifest.json, data/*.jsonl, attachments) for moving data to another server. */
    public function download(int $actor,string $mode,?int $school,array $plugins,bool $encrypted=true): array;
}
