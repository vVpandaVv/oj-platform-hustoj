<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AI\Contract;
interface ChatScreenTicket
{
    public function issue(): string;
    /** @return array{path:string,class_id:int,contest_id:int} */
    public function verify(string $ticket): array;
}
