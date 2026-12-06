<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizPublicationAudit;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizRevision;

final class WordPressQuizPublicationAudit implements QuizPublicationAudit
{
    public function record(int $actorUserId, QuizRevision $revision): void
    {
        error_log('[OJ Platform audit] ' . json_encode([
            'event' => 'quizzes.bulk_published', 'actor_user_id' => $actorUserId,
            'problem_id' => $revision->problemId()->value(), 'revision_id' => $revision->id(),
            'revision_number' => $revision->revisionNumber(), 'recorded_at' => gmdate('c'),
        ], JSON_THROW_ON_ERROR));
    }
}
