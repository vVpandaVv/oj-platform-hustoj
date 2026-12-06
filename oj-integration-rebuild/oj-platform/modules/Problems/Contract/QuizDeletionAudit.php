<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

interface QuizDeletionAudit
{
    public function record(int $actorUserId, int $problemId, bool $draftOnly): void;
}
