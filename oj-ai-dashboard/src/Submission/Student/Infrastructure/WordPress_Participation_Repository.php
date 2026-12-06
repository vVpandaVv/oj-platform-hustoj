<?php
/**
 * Native assessment participation integration.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Submission\Student\Infrastructure;

use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Canonical_Json;
use OJAI\Dashboard\Worksheet\Authoring\Domain\Public_Id_Generator;

/** Reads only add-on-owned records; never reads or writes the platform policy ledger. */
final class WordPress_Participation_Repository {
	/**
	 * Connect the owned repositories and public platform dependencies.
	 *
	 * @param object|null $database Owned database connection.
	 */
	public function __construct( private ?object $database = null ) {}

	/**
	 * Read the original active worksheet owned record.
	 *
	 * @param string $id Native public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function worksheet( string $id ): ?array {
		new Public_Id( $id );
		return $this->row( 'SELECT * FROM oj_ai_worksheets WHERE public_id=%s AND state=%s LIMIT 1', array( $id, 'active' ) );
	}

	/**
	 * Read the exact native distribution and its immutable publication reference.
	 *
	 * @param string $id Native public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function assignment( string $id ): ?array {
		new Public_Id( $id );
		return $this->row( 'SELECT a.*,w.public_id AS worksheet_public_id FROM oj_ai_assignments a JOIN oj_ai_worksheet_publications p ON p.public_id=a.worksheet_publication_public_id AND p.publication_hash=a.publication_hash JOIN oj_ai_worksheets w ON w.id=p.worksheet_id WHERE a.public_id=%s LIMIT 1', array( $id ) );
	}

	/**
	 * Read the active native learner target and current answer generation.
	 *
	 * @param string $assignment Distribution public identifier.
	 * @param int    $student Native learner identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function native( string $assignment, int $student ): ?array {
		return $this->row( "SELECT t.learner_user_id,t.state AS target_state,s.id AS submission_pk,s.public_id AS submission_id,s.state AS submission_state,s.started_at_utc,(SELECT r.public_id FROM oj_ai_submission_receipts r WHERE r.submission_id=s.id AND r.action='reopen' ORDER BY r.receipt_no DESC LIMIT 1) AS reopen_id FROM oj_ai_assignment_targets t JOIN oj_ai_assignments a ON a.id=t.assignment_id LEFT JOIN oj_ai_submissions s ON s.assignment_id=a.id AND s.learner_user_id=t.learner_user_id WHERE a.public_id=%s AND t.learner_user_id=%d AND t.state='active' AND t.target_type=a.context_type AND t.target_context_id=a.context_id AND t.target_context_revision=a.context_revision LIMIT 1", array( $assignment, $student ) );
	}

	/**
	 * Read the exact generation's server-only preparation proof without changing native projections.
	 *
	 * @param string $assignment Native distribution identifier.
	 * @param int    $student Authenticated native learner.
	 * @param array  $native Current owned generation snapshot.
	 * @return string|null
	 * @throws \DomainException When stored native preparation evidence is corrupt.
	 */
	public function preparation( string $assignment, int $student, array $native ): ?string {
		if ( empty( $native['submission_id'] ) ) {
			return null;
		}
		$generation = $native['submission_id'] . ':' . ( ! empty( $native['reopen_id'] ) ? $native['reopen_id'] : 'initial' );
		$initial    = false;
		$row        = $this->row( "SELECT metadata_json,metadata_hash FROM oj_ai_audit_events WHERE object_type='submission' AND object_public_id=%s AND actor_user_id=%d AND action_key='submission.participation.prepared' AND after_digest=%s ORDER BY id LIMIT 1", array( $native['submission_id'], $student, $this->generation_digest( $assignment, $student, $generation ) ) );
		if ( ! $row && empty( $native['reopen_id'] ) ) {
			$initial = true;
			$row     = $this->row( "SELECT metadata_json,metadata_hash FROM oj_ai_audit_events WHERE object_type='submission' AND object_public_id=%s AND actor_user_id=%d AND action_key='submission.started' ORDER BY id LIMIT 1", array( $native['submission_id'], $student ) );
		}
		if ( ! $row ) {
			return null;
		}
		$json = (string) $row['metadata_json'];
		if ( ! hash_equals( (string) $row['metadata_hash'], hash( 'sha256', $json ) ) ) {
			throw new \DomainException( '원래 작성 회차의 준비 기록을 확인하세요.', 503 );
		}
		$metadata = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
		$proof    = $initial ? ( $metadata['participation'] ?? null ) : $metadata;
		if ( null === $proof ) {
			return null;
		}
		if ( ! is_array( $proof ) || 1 !== ( $proof['version'] ?? null ) || ( $proof['assignment'] ?? null ) !== $assignment
			|| ( $proof['generation'] ?? null ) !== $generation || ! is_string( $proof['reservationId'] ?? null )
			|| ! preg_match( '/^[A-Za-z0-9_-]{8,64}$/D', $proof['reservationId'] ) ) {
			throw new \DomainException( '원래 작성 회차와 준비 기록이 다릅니다.', 503 );
		}
		return $proof['reservationId'];
	}

	/**
	 * Append one immutable preparation fact for an explicit continuation of a reopened generation.
	 *
	 * @param string $assignment Native distribution identifier.
	 * @param int    $student Authenticated native learner.
	 * @param string $generation Exact generation observed before preparation.
	 * @param string $reservation Trusted public gateway preparation identifier.
	 * @return void
	 * @throws \DomainException When the native generation changed or metadata cannot be committed.
	 */
	public function record_preparation( string $assignment, int $student, string $generation, string $reservation ): void {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,64}$/D', $reservation ) ) {
			throw new \DomainException( '활동지 준비 영수증을 확인하세요.', 503 );
		}
		$db = $this->db();
		if ( false === $db->query( 'START TRANSACTION' ) ) {
			throw new \DomainException( '활동지 준비 기록을 저장하지 못했습니다.', 503 );
		}
		try {
			$locked = $this->row( 'SELECT s.public_id,a.context_type,a.context_id,a.context_revision FROM oj_ai_submissions s JOIN oj_ai_assignments a ON a.id=s.assignment_id WHERE a.public_id=%s AND s.learner_user_id=%d LIMIT 1 FOR UPDATE', array( $assignment, $student ) );
			$native = $this->native( $assignment, $student );
			if ( ! $locked || ! $native || empty( $native['submission_id'] )
				|| $generation !== $native['submission_id'] . ':' . ( ! empty( $native['reopen_id'] ) ? $native['reopen_id'] : 'initial' )
				|| ! in_array( $native['submission_state'], array( 'draft', 'conflict', 'reopened' ), true ) ) {
				throw new \DomainException( '준비 중 작성 회차가 변경되었습니다. 현재 회차에서 다시 계속하세요.', 409 );
			}
			$existing = $this->preparation( $assignment, $student, $native );
			if ( null !== $existing && $existing !== $reservation ) {
				throw new \DomainException( '이미 다른 준비 영수증이 연결된 회차입니다.', 409 );
			}
			if ( null === $existing ) {
				$canonical = new Canonical_Json();
				$metadata  = $canonical->encode(
					array(
						'version'       => 1,
						'assignment'    => $assignment,
						'generation'    => $generation,
						'reservationId' => $reservation,
					)
				);
				$hash      = hash( 'sha256', $metadata );
				$previous  = $this->row( 'SELECT event_hash FROM oj_ai_audit_events ORDER BY id DESC LIMIT 1 FOR UPDATE', array() );
				$previous  = $previous['event_hash'] ?? null;
				$after     = $this->generation_digest( $assignment, $student, $generation );
				$stamp     = gmdate( 'Y-m-d H:i:s' );
				$event     = array(
					'action_key'          => 'submission.participation.prepared',
					'actor_user_id'       => $student,
					'after_digest'        => $after,
					'before_digest'       => null,
					'correlation_id'      => hash( 'sha256', $reservation ),
					'metadata_hash'       => $hash,
					'object_public_id'    => $native['submission_id'],
					'object_type'         => 'submission',
					'occurred_at_utc'     => $stamp,
					'previous_event_hash' => $previous,
				);
				if ( false === $db->insert(
					'oj_ai_audit_events',
					$event + array(
						'public_id'        => ( new Public_Id_Generator() )->create()->value(),
						'context_type'     => $locked['context_type'],
						'context_id'       => $locked['context_id'],
						'context_revision' => $locked['context_revision'],
						'metadata_schema'  => 'oj_ai.participation_preparation',
						'metadata_version' => 1,
						'metadata_json'    => $metadata,
						'event_hash'       => hash(
							'sha256',
							$canonical->encode( $event )
						),
					)
				) ) {
					throw new \DomainException( '활동지 준비 기록을 저장하지 못했습니다.', 503 );
				}
			}
			if ( false === $db->query( 'COMMIT' ) ) {
				throw new \DomainException( '활동지 준비 저장 결과를 다시 확인하세요.', 503 );
			}
		} catch ( \Throwable $error ) {
			$db->query( 'ROLLBACK' );
			throw $error;
		}
	}

	/**
	 * Bind metadata to a complete native generation without storing answers.
	 *
	 * @param string $assignment Native distribution identifier.
	 * @param int    $student Native learner identifier.
	 * @param string $generation Exact native generation.
	 * @return string
	 */
	private function generation_digest( string $assignment, int $student, string $generation ): string {
		return hash(
			'sha256',
			( new Canonical_Json() )->encode(
				array(
					'assignment' => $assignment,
					'student'    => $student,
					'generation' => $generation,
				)
			)
		);
	}

	/**
	 * Resolve an actual submission without trusting a caller-supplied learner identifier.
	 *
	 * @param string $id Native public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function submission( string $id ): ?array {
		new Public_Id( $id );
		return $this->row( "SELECT s.learner_user_id,a.public_id AS assignment_id,(SELECT r.public_id FROM oj_ai_submission_receipts r WHERE r.submission_id=s.id AND r.action IN ('reopen','lock') ORDER BY r.receipt_no DESC LIMIT 1) AS latest_control_id FROM oj_ai_submissions s JOIN oj_ai_assignments a ON a.id=s.assignment_id WHERE s.public_id=%s", array( $id ) );
	}

	/**
	 * Validate the immutable native publication audit evidence for the participation pin.
	 *
	 * @param string $assignment Distribution public identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function marker( string $assignment ): ?array {
		$row = $this->row( "SELECT metadata_json,metadata_hash FROM oj_ai_audit_events WHERE action_key='assignment.created' AND object_type='assignment' AND object_public_id=%s ORDER BY id LIMIT 1", array( $assignment ) );
		if ( ! $row ) {
			return null; }
		$json = (string) $row['metadata_json'];
		if ( ! hash_equals( (string) $row['metadata_hash'], hash( 'sha256', $json ) ) ) {
			throw new \DomainException( '활동지 배포의 감사 기록을 확인하세요.', 503 ); }
		$metadata = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
		$marker   = $metadata['participation'] ?? null;
		if ( null !== $marker && ( ! is_array( $marker ) || ( $marker['assignment'] ?? '' ) !== $assignment || ! is_scalar( $marker['revision'] ?? null ) ) ) {
			throw new \DomainException( '활동지 응시 설정의 고정값을 확인하세요.', 503 );
		}
		return $marker;
	}

	/**
	 * Verify the actual historic run for an exact teacher release or acknowledgement.
	 *
	 * @param string $assignment Distribution public identifier.
	 * @param int    $student Native learner identifier.
	 * @param string $attempt Immutable native generation identifier.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function has_generation( string $assignment, int $student, string $attempt ): bool {
		$parts = explode( ':', $attempt, 2 );
		if ( 2 !== count( $parts ) || ! Public_Id::is_valid( $parts[0] ) ) {
			return false; }
		$row = $this->row( 'SELECT s.id FROM oj_ai_submissions s JOIN oj_ai_assignments a ON a.id=s.assignment_id WHERE a.public_id=%s AND s.learner_user_id=%d AND s.public_id=%s', array( $assignment, $student, $parts[0] ) );
		if ( ! $row ) {
			return false; }
		return 'initial' === $parts[1] || ( Public_Id::is_valid( $parts[1] ) && null !== $this->row( "SELECT id FROM oj_ai_submission_receipts WHERE submission_id=%d AND public_id=%s AND action='reopen'", array( (int) $row['id'], $parts[1] ) ) );
	}

	/**
	 * Read the authorized distribution targets within the native bounded roster.
	 *
	 * @param string $assignment Distribution public identifier.
	 * @param int    $after Native roster pagination position.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	public function roster( string $assignment, int $after = 0 ): array {
		$db   = $this->db();
		$rows = $db->get_results( $db->prepare( "SELECT t.learner_user_id,s.public_id AS submission_id,s.state AS submission_state,(SELECT r.public_id FROM oj_ai_submission_receipts r WHERE r.submission_id=s.id AND r.action='reopen' ORDER BY r.receipt_no DESC LIMIT 1) AS reopen_id FROM oj_ai_assignment_targets t JOIN oj_ai_assignments a ON a.id=t.assignment_id LEFT JOIN oj_ai_submissions s ON s.assignment_id=a.id AND s.learner_user_id=t.learner_user_id WHERE a.public_id=%s AND t.state='active' AND t.target_type=a.context_type AND t.target_context_id=a.context_id AND t.target_context_revision=a.context_revision AND t.learner_user_id>%d ORDER BY t.learner_user_id LIMIT 101", $assignment, $after ), ARRAY_A );
		if ( ! is_array( $rows ) || $db->last_error ) {
			throw new \DomainException( '활동지 참여 명단을 확인하지 못했습니다.', 503 ); }
		return $rows;
	}

	/**
	 * Read one owned record and fail closed on a storage error.
	 *
	 * @param string $sql Owned prepared SQL statement.
	 * @param array  $values SQL placeholder values.
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	private function row( string $sql, array $values ): ?array {
		$db  = $this->db();
		$row = $db->get_row( $db->prepare( $sql, ...$values ), ARRAY_A );
		if ( $db->last_error ) {
			throw new \DomainException( '활동지 응시 기록을 확인하지 못했습니다.', 503 ); }
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Resolve the owned database connection.
	 *
	 * @throws \Throwable Propagates validation or dependency failures.
	 */
	private function db(): object {
		if ( $this->database ) {
			return $this->database; }
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			throw new \DomainException( '활동지 저장소 연결을 확인하세요.', 503 ); }
		return $wpdb;
	}
}
