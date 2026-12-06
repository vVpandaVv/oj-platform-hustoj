<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision;

interface QuizPublicationAudit
{
    public function record(int $actorUserId, QuizRevision $revision): void;
}
