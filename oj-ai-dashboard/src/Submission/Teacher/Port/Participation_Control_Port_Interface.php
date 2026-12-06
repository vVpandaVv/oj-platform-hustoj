<?php
/**
 * Native assessment participation integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Teacher\Port;

/** Called only after the original teacher command has committed or replayed its receipt. */
interface Participation_Control_Port_Interface {
	/**
	 * Release the prior common participation after a committed native teacher command.
	 *
	 * @param int    $actor Current authenticated actor.
	 * @param string $submission Native submission public identifier.
	 * @param string $request Stable request identifier or current server request.
	 * @param string $reason Original teacher command reason.
	 * @param string $action Committed native teacher control action.
	 * @param string $receipt Immutable native teacher control receipt.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function after_control( int $actor, string $submission, string $request, string $reason, string $action, string $receipt ): void;
}
