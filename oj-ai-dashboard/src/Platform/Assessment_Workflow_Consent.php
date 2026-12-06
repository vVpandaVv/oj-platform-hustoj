<?php
/**
 * Explicit task-scoped consent using the existing native consent ledger.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);
namespace OJAI\Dashboard\Platform;

use DomainException;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_External_Ai_Consent_Record as Record;
use OJAI\Dashboard\Submission\Assessment\Domain\Submission_Evaluation_Routing_Snapshot as Routing;
use OJAI\Dashboard\Submission\Assessment\Infrastructure\WordPress_Submission_External_Ai_Consent_Repository as Repository;
use OJAI\Dashboard\Worksheet\Authoring\Domain\{Canonical_Json, Public_Id_Generator};

/** Each common task has a separate audited native consent stream. */
final class Assessment_Workflow_Consent {

	/**
	 * Bind the original canonical encoder.
	 *
	 * @param Canonical_Json $canonical Encoder.
	 */
	public function __construct( private Canonical_Json $canonical ) {}

	/**
	 * Re-read current consent, never a captured previous approval.
	 *
	 * @param array $destination Actual routing selected by the platform.
	 * @return bool
	 */
	public function allows( array $destination ): bool {
		try {
			$task   = $destination['task_key'] ?? '';
			$record = $this->repository( $task, $destination )->current_record();
			return null !== $record && Record::from_array( $record, $this->canonical )->matches_routing( self::routing( $destination ) );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Describe the exact task and primary destination before an explicit approval.
	 *
	 * @param array $destination Current server routing.
	 * @return array
	 */
	public function status( array $destination ): array {
		$record = $this->repository( $destination['task_key'] ?? '', $destination )->current_record();
		return array(
			'destination' => $destination,
			'approved'    => $this->allows( $destination ),
			'consent'     => null === $record ? null : Record::from_array( $record, $this->canonical )->projection(),
		);
	}

	/**
	 * Save an explicit task/destination approval or revocation with native CAS/audit.
	 *
	 * @param int    $actor Authorized teacher.
	 * @param array  $destination Fresh server routing.
	 * @param array  $command Authenticated command.
	 * @param string $correlation Request correlation.
	 * @return array
	 * @throws \Throwable Rejects stale, unacknowledged, or unavailable consent.
	 */
	public function change( int $actor, array $destination, array $command, string $correlation ): array {
		$task     = $destination['task_key'] ?? '';
		$repo     = $this->repository( $task, $destination );
		$expected = $command['expectedConsentHash'] ?? null;
		if ( null !== $expected && ( ! is_string( $expected ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected ) ) ) {
			throw new DomainException( '동의 판을 다시 확인하세요.', 409 );
		}
		$revoke = 'ai.consent.revoke' === ( $command['action'] ?? '' );
		if ( ! $revoke && ( true !== ( $command['acknowledged'] ?? false ) || ( $command['destination'] ?? null ) !== $destination ) ) {
			throw new DomainException( '현재 AI 작업·제공자·모델을 확인한 후 동의하세요.', 409 );
		}
		$id = $command['commandId'] ?? '';
		if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.:-]{7,127}$/D', $id ) ) {
			throw new DomainException( '동의 요청 식별자를 확인하세요.' );
		}
		$operation = $revoke ? 'revoke' : 'approve';
		$at        = gmdate( 'Y-m-d H:i:s' );
		$record    = $revoke ? null : Record::approve( self::routing( $destination ), $actor, $at, $this->canonical )->to_array();
		$digest    = hash( 'sha256', $this->canonical->encode( array( $actor, $task, $command ) ) );
		$key       = 'submission-consent:' . hash( 'sha256', $actor . ':' . $task . ':' . $id );
		$repo->commit( $operation, $actor, $id, $key, $digest, $expected, $record, $at, $correlation );
		return $this->status( $destination );
	}

	/**
	 * Bind an explicitly named common task without replacing native score consent.
	 *
	 * @param string $task Task key.
	 * @param array  $destination Exact destination descriptor.
	 * @return Repository
	 * @throws DomainException Rejects unregistered tasks.
	 */
	private function repository( string $task, array $destination ): Repository {
		if ( ! in_array( $task, Record::WORKFLOW_TASKS, true ) ) {
			throw new DomainException( '활동지 AI 작업을 확인하세요.' );
		}
		return new Repository( $this->canonical, new Public_Id_Generator(), null, $task, hash( 'sha256', $this->canonical->encode( $destination ) ) );
	}

	/**
	 * Convert the official actual destination into the unchanged matching contract.
	 *
	 * @param array $destination Actual routing.
	 * @return Routing
	 */
	private static function routing( array $destination ): Routing {
		return new Routing( $destination['task_key'], $destination['provider_key'], $destination['model_key'], $destination['profile_fingerprint'], (string) $destination['routing_revision'] );
	}
}
