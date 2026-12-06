<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Contract;

/** A provider invocation is reserved outside the short state transaction. */
interface CommandLeaseRepository
{
    /** null = acquired; array = already completed; throws for busy/uncertain/different payload. */
    public function acquire(string $key,int $actor,string $commandId,string $requestHash): ?array;
    public function fail(string $key,int $actor,string $commandId,string $requestHash,bool $uncertain): void;
}
