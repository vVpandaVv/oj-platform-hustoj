<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Contract;

use CodingPanda\OjPlatform\Modules\Problems\Domain\{ProblemId, QuizAttempt, QuizDefinition, QuizRevision};

/** Optional common policy adapter; all native authorization remains in QuizService. */
interface QuizParticipationLifecycle
{
    /** Called within the original publication transaction, before commit. */
    public function published(int $actor, ProblemId $problem, int $revision, QuizDefinition $definition): void;
    public function prepare(int $actor, QuizRevision $revision, string $attemptKey, ?ProblemAccessContext $context, array $options = []): ?array;
    /** Called only for a newly inserted native attempt, in its original transaction. */
    public function created(QuizAttempt $attempt): void;
    public function begun(int $actor, QuizAttempt $attempt, ?array $reservation, ?ProblemAccessContext $context): void;
    public function resume(int $actor, QuizAttempt $attempt, ?ProblemAccessContext $context): void;
    public function finished(int $actor, QuizAttempt $attempt, ?ProblemAccessContext $context): void;
    public function failed(int $actor, ?array $reservation): void;
    public function configuration(int $actor, ProblemId $problem, string $view, ?ProblemAccessContext $context = null): ?array;
}
