<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Learning;

/** Read-only, request-scoped views of the current actor's optional learning tools. */
interface WorkspaceCatalog
{
    /** @return array<string,string> Accepted, currently accessible addon ID => display label. */
    public function providers(bool $teacher, bool $assessmentsOnly = false): array;

    /** Teachers resolving a new class link may send view=link_candidate; saved links have no such hint.
     * Teacher assessments may send view=gradebook_candidates for deployed group metadata,
     * including gradebook_default (boolean). No learner or mark is required in that view.
     * view=gradebook_selected reads the original results of explicitly selected assessments;
     * it never changes native classification, grading, approval or learner publication.
     * Both gradebook hints require the same registered source, route and group authority.
     * A teacher gradebook source may return null for an ineligible raw cursor slot;
     * that slot advances sourceCount but is never delivered as a candidate or result.
     * $sourceCount counts provider rows before route/visibility filtering, for advancing the source cursor. */
    public function query(string $provider, array $q, ?int &$sourceCount = null): array;
}
