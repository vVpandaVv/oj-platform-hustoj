<?php
/**
 * Native assessment participation integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Student\Port;

/** Optional policy adapter; native answer and submission transactions remain authoritative. */
interface Participation_Lifecycle_Port_Interface {
	/**
	 * Reserve common participation before the original native start.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function prepare( int $actor, string $assignment, string $request ): ?array;
	/**
	 * Bind the committed native answer generation to its reserved participation.
	 *
	 * @param int        $actor Current authenticated actor.
	 * @param string     $assignment Distribution public identifier.
	 * @param array|null $reservation Prepared common participation receipt.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function begun( int $actor, string $assignment, ?array $reservation ): void;
	/**
	 * Recheck the terminal native state and release its common participation.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function finished( int $actor, string $assignment ): void;
	/**
	 * Recover a committed start or acknowledge a completed native generation.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function synchronize( int $actor, string $assignment ): void;
	/**
	 * Explicitly continue the actual native generation without altering answers or timing.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @param string $request Stable request identifier or current server request.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function resume_current( int $actor, string $assignment, string $request ): void;
	/**
	 * Require the exact prepared or bound generation while respecting an expired or released policy.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function assert_editing( int $actor, string $assignment ): void;
}
