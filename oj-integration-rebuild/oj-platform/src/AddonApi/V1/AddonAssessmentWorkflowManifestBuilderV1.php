<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Optional manifest extension; the platform binds the source to the accepted addon ID. */
interface AddonAssessmentWorkflowManifestBuilderV1
{
    /**
     * The loader must authorize actor/context on every read and command, then return
     * teacher, sourceRevision, rubricRevision, rubric, evidence and metadata.
     * Context has source/evaluation/assignment/student. Never trust client evidence.
     * @param callable(int,array,string):array $loader
     */
    public function registerAssessmentWorkflowSource(callable $loader): void;
}
