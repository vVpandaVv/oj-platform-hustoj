<?php
/**
 * Bound reads for assignment reporting.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Reporting\Report\Infrastructure;

/** Reads live authorized evidence, including rows locked by the caller's transaction. */
final class Assignment_Report_Rows {
	/**
	 * Execute a report-owned SQL template without caching private rows.
	 *
	 * @param object $connection WordPress-compatible database connection.
	 * @param string $sql Internal query template, never supplied by the request.
	 * @param array  $values Bound placeholder values in query order.
	 * @return array|null Rows, or null on preparation or storage failure.
	 */
	public static function read( object $connection, string $sql, array $values ): ?array {
		$prepared = $connection->prepare( $sql, ...$values );
		if ( ! is_string( $prepared ) || '' === $prepared ) {
			return null;
		}
		$rows = $connection->get_results( $prepared, ARRAY_A );
		return is_array( $rows ) && '' === (string) $connection->last_error ? $rows : null;
	}
}
