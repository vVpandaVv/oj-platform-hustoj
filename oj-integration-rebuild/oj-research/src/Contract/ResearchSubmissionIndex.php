<?php
declare(strict_types=1);
namespace CodingPanda\OjResearch\Contract;

interface ResearchSubmissionIndex
{
    /** Exact global pilot bindings survive participant anonymization; the core owns submission actor access. */
    public function boundStudiesForSubmission(int $actor,int $submission): array;
}
