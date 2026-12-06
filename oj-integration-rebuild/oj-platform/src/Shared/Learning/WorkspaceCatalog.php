<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Learning;

/** Read-only, request-scoped views of the current actor's optional learning tools. */
interface WorkspaceCatalog
{
    /** @return array<string,string> Accepted, currently accessible addon ID => display label. */
    public function providers(bool $teacher, bool $assessmentsOnly = false): array;

    /** Teachers resolving a new class link may send view=link_candidate; saved links have no such hint.
     * $sourceCount counts provider rows before route/visibility filtering, for advancing the source cursor. */
    public function query(string $provider, array $q, ?int &$sourceCount = null): array;
}
