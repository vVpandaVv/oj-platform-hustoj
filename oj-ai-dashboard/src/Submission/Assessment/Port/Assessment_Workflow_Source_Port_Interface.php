<?php
/**
 * Native, revision-pinned activity evidence for the shared workflow.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Assessment\Port;

/** Owns the native source boundary without writing platform data. */
interface Assessment_Workflow_Source_Port_Interface {
	/**
	 * Read an active hash-pinned worksheet distribution.
	 *
	 * @param string $id id.
	 * @return array|null
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function assignment( string $id ): ?array;
	/**
	 * Read the active learner target and official native pointers.
	 *
	 * @param string $id id.
	 * @param int    $student student.
	 * @return array|null
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function target( string $id, int $student ): ?array;
	/**
	 * Keep only the learners assigned in this distribution revision.
	 *
	 * @param string $id id.
	 * @param array  $students students.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function active_students( string $id, array $students ): array;
	/**
	 * Verify and project the native confirmed grade, preserving zero and absence totals.
	 *
	 * @param array $assignment assignment.
	 * @param array $target target.
	 * @return array|null
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function official( array $assignment, array $target ): ?array;
	/**
	 * Read self-owned active distribution scopes in one bounded query.
	 *
	 * @param array $ids ids.
	 * @param int   $student student.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function public_assignments( array $ids, int $student ): array;
}
