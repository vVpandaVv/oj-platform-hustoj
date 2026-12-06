<?php
/**
 * Native assessment participation integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Assignment\Port;

/** Publication hook called within the owned assignment transaction. */
interface Participation_Publication_Port_Interface {
	/**
	 * Pin the reviewed policy inside the native publication transaction.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function pin( int $actor, string $assignment ): ?array;
}
