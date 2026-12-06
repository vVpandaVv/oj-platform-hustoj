<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Problems\Contract;
/** Optional projection extension; the original problem context access policy remains authoritative. */
interface ContextLearningProblemProvider extends LearningProblemProvider
{
    public function findForUserInContext(int $userId,int $problemId,?ProblemAccessContext $context=null):?LearningProblem;
}
