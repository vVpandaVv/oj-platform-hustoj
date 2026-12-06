<?php
declare(strict_types=1);
// New native modules that may be installed after a completed legacy migration.
// Existing migration-owned/core tables must still be present and collision-free.
return ['settings','assessment_participation'];
