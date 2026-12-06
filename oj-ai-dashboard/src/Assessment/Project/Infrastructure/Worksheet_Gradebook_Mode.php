<?php
/**
 * Per-worksheet gradebook display preferences.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Assessment\Project\Infrastructure;

use OJAI\Dashboard\Assessment\Project\Domain\Project_Failure;
use OJAI\Dashboard\Assessment\Project\Domain\Project_Input_Failure;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;

/** Per-worksheet display preference, deliberately outside immutable grading snapshots. */
final class Worksheet_Gradebook_Mode {
	public const PREFIX = 'oj_ai_ws_gradebook_';
	private const MODES = array( 'auto', 'writing', 'graded' );

	/**
	 * Read the saved display mode, defaulting to automatic when unset.
	 *
	 * @param string $worksheet Worksheet public identifier.
	 * @return string Gradebook display mode.
	 * @throws Project_Input_Failure If the worksheet identifier is invalid.
	 * @throws Project_Failure If the stored mode is not recognized.
	 */
	public static function read( string $worksheet ): string {
		$mode = get_option( self::key( $worksheet ), 'auto' );
		if ( ! in_array( $mode, self::MODES, true ) ) {
			throw new Project_Failure( 503, '활동지의 성적표 구분을 읽지 못했습니다.' );
		}
		return $mode;
	}

	/**
	 * Persist a display preference without changing any grading snapshots.
	 *
	 * @param string $worksheet Worksheet public identifier.
	 * @param mixed  $mode Requested display mode.
	 * @return string Saved mode.
	 * @throws Project_Input_Failure If the worksheet identifier or requested mode is invalid.
	 * @throws Project_Failure If the setting cannot be read or saved.
	 */
	public static function save( string $worksheet, mixed $mode ): string {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			throw new Project_Input_Failure( '활동지의 성적표 구분을 선택해 주세요.' );
		}
		if ( self::read( $worksheet ) !== $mode && ! update_option( self::key( $worksheet ), $mode, false ) && self::read( $worksheet ) !== $mode ) {
			throw new Project_Failure( 503, '성적표 구분을 저장하지 못했습니다.' );
		}
		return $mode;
	}

	/**
	 * Derive an option key from the exact worksheet identifier bytes.
	 *
	 * @param string $worksheet Worksheet public identifier.
	 * @return string Option key.
	 * @throws Project_Input_Failure If the worksheet identifier is invalid.
	 */
	private static function key( string $worksheet ): string {
		if ( ! Public_Id::is_valid( $worksheet ) ) {
			throw new Project_Input_Failure( '활동지 번호가 올바르지 않습니다.' );
		}
		// HEX() also keeps the indexed options lookup independent of the worksheet ID column's collation.
		return self::PREFIX . strtoupper( bin2hex( $worksheet ) );
	}
}
