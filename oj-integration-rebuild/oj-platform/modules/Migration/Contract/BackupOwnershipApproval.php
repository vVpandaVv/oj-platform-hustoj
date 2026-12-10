<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Contract;

/** Site-local approval does not grant a person access to any data scope. */
interface BackupOwnershipApproval
{
    public function ownershipReview(): array;
    public function approveOwnership(int $actor, string $candidate, int $revision): void;
}
