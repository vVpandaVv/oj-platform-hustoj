<?php
/**
 * Savepoint handling for repositories participating in a package import.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Assessment\Project\Infrastructure;

/** Project and worksheet repositories may also be called inside a package import. */
final class Share_Transaction {
	/**
	 * Active repository savepoint depth, or null outside a package import.
	 *
	 * @var int|null
	 */
	private static ?int $depth = null;

	/**
	 * Run an import operation with its own savepoint numbering.
	 *
	 * @param callable $operation Work inside the caller's outer transaction.
	 * @return mixed The operation's result.
	 * @throws \LogicException If an import is already in progress.
	 * @throws \Throwable Propagates the operation's failure after clearing the depth.
	 */
	public static function run( callable $operation ): mixed {
		if ( null !== self::$depth ) {
			throw new \LogicException( '평가 복원이 이미 진행 중입니다.' );
		}
		self::$depth = 0;
		try {
			return $operation();
		} finally {
			self::$depth = null;
		}
	}

	/**
	 * Translate repository transaction boundaries to savepoints during an import.
	 *
	 * @param string $sql Repository SQL command.
	 * @return string Original command or its savepoint equivalent.
	 * @throws \RuntimeException If a commit or rollback has no matching savepoint.
	 */
	public static function sql( string $sql ): string {
		if ( null === self::$depth ) {
			return $sql;
		}
		if ( 'START TRANSACTION' === $sql ) {
			++self::$depth;
			return 'SAVEPOINT ojai_share_' . self::$depth;
		}
		if ( in_array( $sql, array( 'COMMIT', 'ROLLBACK' ), true ) ) {
			if ( self::$depth < 1 ) {
				throw new \RuntimeException( '평가 파일의 데이터베이스 작업 순서를 확인할 수 없습니다.' );
			}
			$savepoint = 'ojai_share_' . self::$depth;
			--self::$depth;
			return ( 'COMMIT' === $sql ? 'RELEASE SAVEPOINT ' : 'ROLLBACK TO SAVEPOINT ' ) . $savepoint;
		}
		return $sql;
	}
}
