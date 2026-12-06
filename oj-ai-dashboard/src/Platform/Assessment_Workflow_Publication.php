<?php
/**
 * Keep legacy native releases behind the explicit shared publication decision.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

/** Owns the native source boundary without writing platform data. */
final class Assessment_Workflow_Publication {
	/**
	 * Bind the owned source and public runtime dependencies.
	 *
	 * @param Addon_Runtime_Bridge $runtime runtime.
	 * @param object|null          $database database.
	 */
	public function __construct( private Addon_Runtime_Bridge $runtime, private ?object $database = null ) {}

	/**
	 * Read the explicit shared publication decision through the accepted public gateway.
	 *
	 * @param int    $actor actor.
	 * @param string $assignment assignment.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function result( int $actor, string $assignment ): array {
		if ( ! $this->runtime->is_ready() ) {
			throw new \RuntimeException( '공개 결과의 권한을 확인하지 못했습니다.' ); }
		$gateway = $this->runtime->assessment_workflow();
		if ( ! $gateway || ! method_exists( $gateway, 'publishedResult' ) ) {
			throw new \RuntimeException( '호환되는 플랫폼 공개 결과 API가 필요합니다.' );
		}

		return self::validated( $gateway->publishedResult( $actor, self::context( $actor, $assignment ) ) );
	}

	/**
	 * Keep a native public release only while the shared workflow has no explicit decision.
	 *
	 * @param string $assignment assignment.
	 * @param int    $actor actor.
	 * @return bool
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function legacy_allowed( string $assignment, int $actor ): bool {
		return ! ( $this->result( $actor, $assignment )['publicationManaged'] ?? false );
	}

	/**
	 * Read publication decisions in one bounded public gateway call.
	 *
	 * @param int   $actor actor.
	 * @param array $assignments assignments.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function results( int $actor, array $assignments ): array {
		if ( ! $assignments ) {
			return array(); }
		if ( count( $assignments ) > 100 || ! $this->runtime->is_ready() ) {
			throw new \RuntimeException( '공개 결과 조회 범위를 확인하세요.' ); }
		$gateway = $this->runtime->assessment_workflow();
		if ( ! $gateway || ! method_exists( $gateway, 'publishedResult' ) ) {
			throw new \RuntimeException( '호환되는 플랫폼 공개 결과 API가 필요합니다.' ); }
		if ( ! method_exists( $gateway, 'publishedResults' ) ) {
			throw new \RuntimeException( '공개 결과 일괄 조회 계약이 필요합니다.' ); }
		$contexts = array_map( static fn ( string $id ): array => self::context( $actor, $id ), $assignments );
		$rows     = $gateway->publishedResults( $actor, $contexts );
		if ( count( $rows ) !== count( $contexts ) ) {
			throw new \RuntimeException( '공개 결과 조회 범위가 다릅니다.' ); }
		$out = array();
		foreach ( $rows as $index => $row ) {
			if ( ( $row['context'] ?? null ) !== $contexts[ $index ] ) {
				throw new \RuntimeException( '공개 결과 학생·과제 연결이 다릅니다.' ); }
			$out[ $assignments[ $index ] ] = self::validated( $row ) + array( 'url' => self::url( '/oj-addons/oj-ai-dashboard/assignment-results/' . rawurlencode( $assignments[ $index ] ) ) );
		}
		return $out;
	}

	/**
	 * Reject unavailable or malformed publication projections rather than reviving legacy data.
	 *
	 * @param array $value Official public projection.
	 * @return array
	 * @throws \RuntimeException Rejects incomplete or contradictory gateway data.
	 */
	private static function validated( array $value ): array {
		if ( ! is_bool( $value['publicationManaged'] ?? null ) || ! is_bool( $value['published'] ?? null )
			|| ! array_key_exists( 'publication', $value ) || ( null !== $value['publication'] && ! is_array( $value['publication'] ) )
			|| $value['published'] !== is_array( $value['publication'] ) || ( $value['published'] && ! $value['publicationManaged'] ) ) {
			throw new \RuntimeException( '공개 결과 상태를 확인하지 못했습니다.' );
		}
		return $value;
	}

	/**
	 * Resolve a self-owned release after the original native page authorization.
	 *
	 * @param string $release release.
	 * @param int    $actor actor.
	 * @return array
	 * @throws \Throwable Propagates invalid source, authorization, or dependency failures.
	 */
	public function release( string $release, int $actor ): array {
		global $wpdb;
		$db  = $this->database ?? $wpdb;
		$sql = $db->prepare(
			'SELECT a.public_id FROM oj_ai_submission_release_revisions l
			JOIN oj_ai_submission_evaluations e ON e.id=l.submission_evaluation_id
			JOIN oj_ai_submission_revisions r ON r.public_id=e.submission_revision_public_id
			JOIN oj_ai_submissions s ON s.id=r.submission_id JOIN oj_ai_assignments a ON a.id=s.assignment_id
			WHERE l.public_id=%s AND s.learner_user_id=%d LIMIT 1',
			$release,
			$actor
		);
		$this->reset_error( $db );
		$row = is_string( $sql ) ? $db->get_row( $sql, ARRAY_A ) : null;
		if ( ! $row || '' !== (string) $db->last_error ) {
			throw new \RuntimeException( '공개 결과 원본을 확인하지 못했습니다.' ); }
		return $this->result( $actor, $row['public_id'] ) + array(
			'context' => self::context( $actor, $row['public_id'] ),
			'url'     => self::url( '/oj-addons/oj-ai-dashboard/assignment-results/' . rawurlencode( $row['public_id'] ) ),
		);
	}

	/**
	 * Reset a prior storage error before the next read.
	 *
	 * @param object $db Owned connection.
	 * @return void
	 */
	private function reset_error( object $db ): void {
		$db->last_error = '';
	}

	/**
	 * Preserve a WordPress subdirectory when returning a native destination.
	 *
	 * @param string $path Owned route.
	 * @return string
	 */
	private static function url( string $path ): string {
		return function_exists( 'home_url' ) ? home_url( $path ) : $path; }

	/**
	 * Build the source-limited four-axis self context.
	 *
	 * @param int    $actor actor.
	 * @param string $assignment assignment.
	 * @return array
	 */
	private static function context( int $actor, string $assignment ): array {
		return array(
			'source'     => 'oj-ai-dashboard',
			'evaluation' => 'worksheet:' . $assignment,
			'assignment' => 'worksheet:' . $assignment,
			'student'    => $actor,
		);
	}
}
