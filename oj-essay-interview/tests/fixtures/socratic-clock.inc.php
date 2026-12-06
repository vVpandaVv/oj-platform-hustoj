<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

/** Fixture-only monotonic server clock, isolated per assignment; production has no injected clock. */
function time(): int
{
    $assignment = (int) ($GLOBALS['socraticUiClockAssignment'] ?? 0);
    return \time() + (int) ($GLOBALS['socraticUiClockOffsets'][$assignment] ?? 0);
}
