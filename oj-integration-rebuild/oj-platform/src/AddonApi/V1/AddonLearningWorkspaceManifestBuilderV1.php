<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1;

/** Optional extension; existing add-ons and older manifest builders remain compatible. */
interface AddonLearningWorkspaceManifestBuilderV1
{
    /** @param callable(array<string,mixed>):list<array<string,mixed>> $provider */
    public function registerLearningWorkspace(string $label, callable $provider, bool $assessments = true): void;
}
