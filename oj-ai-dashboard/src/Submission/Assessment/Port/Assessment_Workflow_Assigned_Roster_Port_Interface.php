<?php
/**
 * Owned distribution roster for authorized document readers.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Submission\Assessment\Port;

/** Reads only stored assignment target identities, never private grading details. */
interface Assessment_Workflow_Assigned_Roster_Port_Interface {

	/**
	 * Page active targets after the caller has authorized the current assignment.
	 *
	 * @param array $assignment Authorized owned assignment.
	 * @param array $context Validated cursor and expected roster revision.
	 * @return array
	 * @throws \Throwable Rejects unavailable, changed or malformed target snapshots.
	 */
	public function assigned_roster( array $assignment, array $context ): array;
}
