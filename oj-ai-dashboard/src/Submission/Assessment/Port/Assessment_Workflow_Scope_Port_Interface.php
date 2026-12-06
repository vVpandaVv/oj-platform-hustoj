<?php
/**
 * Bounded distribution discovery for authorized document-only readers.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Assessment\Port;

/** Lists owned assignment identifiers without reading native private grading DTOs. */
interface Assessment_Workflow_Scope_Port_Interface {
	/**
	 * List distributions only within an already authorized current context.
	 *
	 * @param array $scope Exact context, optional worksheet and cursor.
	 * @return array
	 * @throws \Throwable Propagates unavailable owned storage.
	 */
	public function scopes( array $scope ): array;
}
