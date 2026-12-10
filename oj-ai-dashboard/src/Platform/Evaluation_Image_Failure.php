<?php
/**
 * Stable private-image transport failures.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Platform;

use RuntimeException;

/** Never includes paths, filenames or student content. */
final class Evaluation_Image_Failure extends RuntimeException {

	/**
	 * Create a content-free diagnostic.
	 *
	 * @param string $reason Stable diagnostic code.
	 */
	public function __construct( private string $reason ) {
		parent::__construct( 'Evaluation image unavailable.' );
	}

	/** Return the stable transport error code. */
	public function reason(): string {
		return $this->reason;
	}
}
