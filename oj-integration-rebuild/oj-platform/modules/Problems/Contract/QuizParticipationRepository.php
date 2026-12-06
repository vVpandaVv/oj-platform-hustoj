<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

/** Native transactional callbacks for publication pins and start provenance. */
interface QuizParticipationRepository
{
    public function attachParticipation(QuizParticipationLifecycle $participation): void;
}
