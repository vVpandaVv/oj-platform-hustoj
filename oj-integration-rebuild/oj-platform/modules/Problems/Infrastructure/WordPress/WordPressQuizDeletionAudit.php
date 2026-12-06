<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizDeletionAudit;

final class WordPressQuizDeletionAudit implements QuizDeletionAudit
{
    public function record(int $actorUserId, int $problemId, bool $draftOnly): void
    {
        error_log('[OJ Platform audit] ' . json_encode([
            'event' => 'quizzes.deleted', 'actor_user_id' => $actorUserId,
            'problem_id' => $problemId, 'scope' => $draftOnly ? 'draft' : 'unused',
            'recorded_at' => gmdate('c'),
        ], JSON_THROW_ON_ERROR));
    }
}
